<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;

use Symfony\Component\Mailer\Transport;

use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function deliverWithMailResult(int $attemptId, bool $accepted): void
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $handler = function(MailEvent $event) use ($accepted): void {
        $event->isValid = $accepted;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        BackInStock::$plugin->getDelivery()->deliver($attemptId);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }
}

function latestAttempt(RestockRun $run): DeliveryAttempt
{
    return DeliveryAttempt::find()->where(['runId' => $run->id])->orderBy(['attemptNumber' => SORT_DESC])->one();
}

function reviewCountsFor(Variant $variant): ?array
{
    $controller = new DashboardController('dashboard', BackInStock::$plugin);

    return (new ReflectionMethod($controller, '_reviewCounts'))->invoke($controller)[(int)$variant->id] ?? null;
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    // No automatic retry, so every failure stays until someone acts on it.
    $settings->maximumAttempts = 1;
});

it('retries failed sends on request and keeps a reviewed notification off the review list until it fails again', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'review-retry@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    deliverWithMailResult((int)latestAttempt($run)->id, false);
    $run->refresh();

    expect($run->failedCount)->toBe(1)
        ->and($delivery->needsReview($run))->toBeTrue()
        ->and(reviewCountsFor($variant))->toBe(['failed' => 1, 'unknown' => 0]);

    $delivery->markReviewed($run);
    $run->refresh();

    expect($delivery->needsReview($run))->toBeFalse()
        ->and(reviewCountsFor($variant))->toBeNull()
        ->and($delivery->retryFailed($run))->toBe(1)
        // A second request before the queued attempt runs finds nothing new to retry.
        ->and($delivery->retryFailed($run))->toBe(0);

    $retry = latestAttempt($run);
    expect($retry->attemptNumber)->toBe(2)
        ->and($retry->status)->toBe(DeliveryAttemptModel::STATUS_PENDING);

    // Stored dates have one-second precision, so let this failure land after the review.
    sleep(1);
    deliverWithMailResult((int)$retry->id, false);
    $run->refresh();

    expect($run->reviewedAt)->toBeNull()
        ->and(reviewCountsFor($variant))->toBe(['failed' => 1, 'unknown' => 0]);

    $delivery->retryFailed($run);
    deliverWithMailResult((int)latestAttempt($run)->id, true);
    $run->refresh();

    expect($run->failedCount)->toBe(0)
        ->and($run->sentCount)->toBe(1)
        ->and($delivery->needsReview($run))->toBeFalse();
});

it('never retries unconfirmed sends or subscribers who are no longer waiting', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    $variant = $this->createVariant();
    $unconfirmed = $this->createSubscription($variant, 'review-unconfirmed@example.test');
    $cancelled = $this->createSubscription($variant, 'review-cancelled@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_UNKNOWN], ['runId' => $run->id, 'subscriptionId' => $unconfirmed->id]);
    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_FAILED], ['runId' => $run->id, 'subscriptionId' => $cancelled->id]);
    BackInStock::$plugin->getSubscriptions()->cancel($cancelled);

    expect($delivery->getRetryableAttempts($run))->toBe([])
        ->and($delivery->retryFailed($run))->toBe(0);
});

it('offers only each waiting subscriber’s latest failed send for retry without loading the rest of the run', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    $variant = $this->createVariant();
    $subscriptions = [];

    foreach (['failed', 'failed-twice', 'failed-then-sent', 'failed-then-cancelled', 'sent'] as $name) {
        $subscriptions[$name] = $this->createSubscription($variant, "retryable-$name@example.test");
    }

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attemptFor = fn(string $name) => DeliveryAttempt::find()
        ->where(['runId' => $run->id, 'subscriptionId' => $subscriptions[$name]->id])
        ->orderBy(['attemptNumber' => SORT_DESC])
        ->one();
    $secondAttempt = function(string $name) use ($run, $subscriptions): int {
        $attempt = new DeliveryAttempt([
            'runId' => $run->id,
            'subscriptionId' => $subscriptions[$name]->id,
            'attemptNumber' => 2,
            'status' => DeliveryAttemptModel::STATUS_PENDING,
            'dueAt' => Db::prepareDateForDb(new DateTime()),
        ]);
        $attempt->save(false);

        return (int)$attempt->id;
    };

    foreach (['failed', 'failed-twice', 'failed-then-sent', 'failed-then-cancelled'] as $name) {
        deliverWithMailResult((int)$attemptFor($name)->id, false);
    }

    deliverWithMailResult((int)$attemptFor('sent')->id, true);
    deliverWithMailResult($secondAttempt('failed-twice'), false);
    deliverWithMailResult($secondAttempt('failed-then-sent'), true);
    BackInStock::$plugin->getSubscriptions()->cancel($subscriptions['failed-then-cancelled']);

    // Returns the callback's result and how many attempt records it loaded.
    $withLoadCount = function(callable $callback): array {
        $loaded = 0;
        $countLoaded = function() use (&$loaded): void {
            $loaded++;
        };
        Event::on(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_FIND, $countLoaded);

        try {
            return [$callback(), $loaded];
        } finally {
            Event::off(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_FIND, $countLoaded);
        }
    };
    [$retryable, $retryableLoaded] = $withLoadCount(fn() => array_map(fn(DeliveryAttempt $attempt) => [$attempt->subscriptionId, $attempt->attemptNumber], $delivery->getRetryableAttempts($run)));

    expect($retryable)->toBe([
        [$subscriptions['failed']->id, 1],
        [$subscriptions['failed-twice']->id, 2],
    ])
        // The run has seven attempts, but only the two retryable ones are loaded.
        ->and($retryableLoaded)->toBe(2);

    // The notification page only needs the number, so counting loads none.
    [$retryableCount, $countLoaded] = $withLoadCount(fn() => $delivery->getRetryableAttemptCount($run));

    expect($retryableCount)->toBe(2)
        ->and($countLoaded)->toBe(0);
});

it('counts each subscriber’s latest outcome without loading every attempt in the run on each send', function() {
    BackInStock::$plugin->getSettings()->maximumAttempts = 2;
    $variant = $this->createVariant();
    $subscriptions = [];

    foreach (['retry-pending', 'sent', 'retry-sent', 'retry-failed', 'cancelled', 'waiting', 'unconfirmed'] as $name) {
        $subscriptions[$name] = $this->createSubscription($variant, "counts-$name@example.test");
    }

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attemptFor = fn(string $name, int $number = 1) => (int)DeliveryAttempt::find()
        ->select('id')
        ->where(['runId' => $run->id, 'subscriptionId' => $subscriptions[$name]->id, 'attemptNumber' => $number])
        ->scalar();

    deliverWithMailResult($attemptFor('retry-pending'), false);
    deliverWithMailResult($attemptFor('sent'), true);
    deliverWithMailResult($attemptFor('retry-sent'), false);
    deliverWithMailResult($attemptFor('retry-sent', 2), true);
    deliverWithMailResult($attemptFor('retry-failed'), false);
    deliverWithMailResult($attemptFor('retry-failed', 2), false);
    BackInStock::$plugin->getSubscriptions()->cancel($subscriptions['cancelled']);
    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_UNKNOWN], ['id' => $attemptFor('unconfirmed')]);

    // The counters must not need every attempt of the run in PHP, as a large run sends once per subscriber.
    $loaded = 0;
    $countLoaded = function() use (&$loaded): void {
        $loaded++;
    };
    Event::on(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_FIND, $countLoaded);

    try {
        deliverWithMailResult($attemptFor('cancelled'), true);
    } finally {
        Event::off(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_FIND, $countLoaded);
    }

    $run->refresh();

    // Earlier attempts of a retried subscriber don't count, and pending attempts aren't an outcome yet.
    expect((int)DeliveryAttempt::find()->where(['runId' => $run->id])->count())->toBe(10)
        ->and($run->sentCount)->toBe(2)
        ->and($run->failedCount)->toBe(1)
        ->and($run->cancelledCount)->toBe(1)
        ->and($run->unknownCount)->toBe(1)
        ->and($run->nextBatchAt)->not->toBeNull()
        // Only the attempt being delivered is loaded.
        ->and($loaded)->toBe(1);
});

it('keeps the finish time of a closed notification when a retry finds the variant sold out', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    $availability = BackInStock::$plugin->getAvailability();
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'review-closed@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    deliverWithMailResult((int)latestAttempt($run)->id, false);

    // The restock ends, then someone retries the failed send later.
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $closedAt = Db::prepareDateForDb((new DateTime())->modify('-1 hour'));
    RestockRun::updateAll(['closedAt' => $closedAt], ['id' => $run->id]);
    $run->refresh();

    expect($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($delivery->retryFailed($run))->toBe(1);

    deliverWithMailResult((int)latestAttempt($run)->id, true);
    $run->refresh();
    $retry = latestAttempt($run);

    expect($retry->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
        ->and($retry->errorCode)->toBe('stock-unavailable')
        ->and($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($run->availabilityKey)->toBeNull()
        ->and($run->closedAt)->toBe($closedAt)
        ->and($run->cancelledCount)->toBe(1)
        ->and($run->failedCount)->toBe(0);
});
