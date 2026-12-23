<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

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

it('returns a notification to review only when a send fails after the review in the same second', function(bool $accepted) {
    $delivery = BackInStock::$plugin->getDelivery();
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'review-same-second-1@example.test');
    $second = $this->createSubscription($variant, 'review-same-second-2@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attemptFor = fn(Subscription $subscription) => DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $subscription->id]);

    // Stored dates have one-second precision. Starting at the top of a second puts the first failure, the review and
    // the second send in the same one.
    usleep(1_000_000 - (int)(fmod(microtime(true), 1) * 1_000_000));
    deliverWithMailResult((int)$attemptFor($first)->id, false);
    $delivery->markReviewed($run);
    $reviewedAt = $run->reviewedAt;
    deliverWithMailResult((int)$attemptFor($second)->id, $accepted);
    $run->refresh();

    expect($attemptFor($first)->completedAt)->toBe($reviewedAt)
        ->and($attemptFor($second)->completedAt)->toBe($reviewedAt)
        ->and($run->failedCount)->toBe($accepted ? 1 : 2)
        // The earlier failure was reviewed, so only a failure after the review brings it back.
        ->and($delivery->needsReview($run))->toBe(!$accepted)
        ->and(reviewCountsFor($variant))->toBe($accepted ? null : ['failed' => 2, 'unknown' => 0]);
})->with([
    'a later failure' => [false],
    'a later send' => [true],
]);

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
    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_PROCESSING, 'claimedAt' => '2026-01-01 00:00:00'], ['id' => $attemptFor('unconfirmed')]);
    BackInStock::$plugin->getDelivery()->recoverStalled();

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

it('preserves retained totals through a retry of a closed notification', function(bool $restocked) {
    BackInStock::$plugin->getSettings()->historyRetention = 7;
    $delivery = BackInStock::$plugin->getDelivery();
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();
    $variant = $this->createVariant();
    $sent = $this->createSubscription($variant, 'retained-sent@example.test');
    $failed = $this->createSubscription($variant, 'retained-failed@example.test');

    $inventory->updatePurchasableInventoryLevel($variant, 2);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attemptId = fn($subscription, $number) => (int)DeliveryAttempt::find()->select('id')
        ->where(['runId' => $run->id, 'subscriptionId' => $subscription->id, 'attemptNumber' => $number])->scalar();
    deliverWithMailResult($attemptId($sent, 1), true);
    deliverWithMailResult($attemptId($failed, 1), false);
    $inventory->updatePurchasableInventoryLevel($variant, 0);
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    Subscription::updateAll(['dateUpdated' => Db::prepareDateForDb(new DateTime('-8 days'))], ['id' => $sent->id]);
    BackInStock::$plugin->getSubscriptions()->purgeHistory();
    $run->refresh();
    expect($attemptId($sent, 1))->toBe(0)
        ->and($run->sentCount)->toBe(1)
        ->and($run->failedCount)->toBe(1);

    if ($restocked) {
        $inventory->updatePurchasableInventoryLevel($variant, 1);
    }

    expect($delivery->retryFailed($run))->toBe(1)
        ->and($run->sentCount)->toBe(1)
        ->and($run->failedCount)->toBe(0);
    deliverWithMailResult($attemptId($failed, 2), true);
    $run->refresh();

    expect($run->sentCount)->toBe($restocked ? 2 : 1)
        ->and($run->cancelledCount)->toBe($restocked ? 0 : 1)
        ->and($run->failedCount)->toBe(0);
})->with([true, false]);

it('keeps retained totals when a send finishes after its notification closes', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->historyRetention = 7;
    $settings->maximumAttempts = 2;
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();
    $variant = $this->createVariant();
    $sent = $this->createSubscription($variant, 'late-sent@example.test');
    $sending = $this->createSubscription($variant, 'late-sending@example.test');
    $this->createSubscription($variant, 'late-waiting@example.test');

    $inventory->updatePurchasableInventoryLevel($variant, 3);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attemptId = fn($subscription, $number) => (int)DeliveryAttempt::find()->select('id')
        ->where(['runId' => $run->id, 'subscriptionId' => $subscription->id, 'attemptNumber' => $number])->scalar();
    deliverWithMailResult($attemptId($sent, 1), true);
    Subscription::updateAll(['dateUpdated' => Db::prepareDateForDb(new DateTime('-8 days'))], ['id' => $sent->id]);

    // The variant sells out and retention runs while the second email is with the mailer, which then rejects it.
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $handler = function(MailEvent $event) use ($availability, $inventory, $variant): void {
        $inventory->updatePurchasableInventoryLevel($variant, 0);
        $availability->evaluate((int)$variant->id, (int)$variant->siteId);
        BackInStock::$plugin->getSubscriptions()->purgeHistory();
        $event->isValid = false;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        BackInStock::$plugin->getDelivery()->deliver($attemptId($sending, 1));
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    $run->refresh();
    expect($run->availabilityKey)->toBeNull()
        ->and($attemptId($sent, 1))->toBe(0)
        ->and($run->sentCount)->toBe(1)
        ->and($run->failedCount)->toBe(0)
        ->and($run->cancelledCount)->toBe(2);

    // The automatic retry was cancelled with the notification's other waiting sends, so its job has nothing to do.
    deliverWithMailResult($attemptId($sending, 2), true);
    $run->refresh();

    expect($run->sentCount)->toBe(1)
        ->and($run->failedCount)->toBe(0)
        ->and($run->cancelledCount)->toBe(2)
        ->and($run->unknownCount)->toBe(0);
});

it('keeps retained totals when a late worker finishes a send recovery marked unconfirmed', function() {
    BackInStock::$plugin->getSettings()->historyRetention = 7;
    $delivery = BackInStock::$plugin->getDelivery();
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();
    $variant = $this->createVariant();
    $sent = $this->createSubscription($variant, 'recovered-sent@example.test');
    $stalled = $this->createSubscription($variant, 'recovered-stalled@example.test');

    $inventory->updatePurchasableInventoryLevel($variant, 2);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempt = fn($subscription) => DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $subscription->id]);
    deliverWithMailResult((int)$attempt($sent)->id, true);
    Subscription::updateAll(['dateUpdated' => Db::prepareDateForDb(new DateTime('-8 days'))], ['id' => $sent->id]);

    // A worker claimed the second send two hours ago and hasn't reported back. The variant then sells out.
    DeliveryAttempt::updateAll([
        'status' => DeliveryAttemptModel::STATUS_PROCESSING,
        'claimedAt' => Db::prepareDateForDb(new DateTime('-2 hours')),
    ], ['id' => $attempt($stalled)->id]);
    $inventory->updatePurchasableInventoryLevel($variant, 0);
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getSubscriptions()->purgeHistory();

    expect($delivery->recoverStalled()['interrupted'])->toBe(1);
    $run->refresh();
    expect($attempt($sent))->toBeNull()
        ->and($run->sentCount)->toBe(1)
        ->and($run->unknownCount)->toBe(1);

    // The worker finishes after all. A second report of the same outcome changes nothing.
    $complete = new ReflectionMethod($delivery, '_complete');
    $complete->invoke($delivery, $attempt($stalled), DeliveryAttemptModel::STATUS_SENT, null, null);
    $complete->invoke($delivery, $attempt($stalled), DeliveryAttemptModel::STATUS_SENT, null, null);
    $run->refresh();

    expect($run->sentCount)->toBe(2)
        ->and($run->unknownCount)->toBe(0)
        ->and($run->failedCount)->toBe(0);
});

it('stops asking for review in the title of a reviewed notification with failed and unconfirmed sends', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    $variant = $this->createVariant();
    $failed = $this->createSubscription($variant, 'mixed-failed@example.test');
    $stalled = $this->createSubscription($variant, 'mixed-stalled@example.test');

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempt = fn($subscription) => DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $subscription->id]);
    deliverWithMailResult((int)$attempt($failed)->id, false);

    // A worker claimed the other send two hours ago and never reported back.
    DeliveryAttempt::updateAll([
        'status' => DeliveryAttemptModel::STATUS_PROCESSING,
        'claimedAt' => Db::prepareDateForDb(new DateTime('-2 hours')),
    ], ['id' => $attempt($stalled)->id]);
    $delivery->recoverStalled();
    $run->refresh();

    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $presentation = fn() => (new ReflectionMethod($controller, '_decorateRuns'))->invoke($controller, [RestockRun::findOne($run->id)])[0];
    $activityTitle = fn() => (new ReflectionMethod($controller, '_activityData'))->invoke($controller, 1, 50, (int)$variant->id, 'notification')['entries'][0]['title'];

    expect($run->failedCount)->toBe(1)
        ->and($run->unknownCount)->toBe(1)
        ->and($presentation()['title'])->toBe('Notifications need review')
        ->and($presentation()['state'])->toBe('attention');

    $delivery->markReviewed($run);

    expect($presentation()['title'])->toBe('Some notifications failed to send or were unconfirmed')
        ->and($presentation()['state'])->toBe('reviewed')
        ->and($activityTitle())->toBe('Some notifications failed to send or were unconfirmed');
});
