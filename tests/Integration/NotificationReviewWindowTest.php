<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;

use Symfony\Component\Mailer\Transport;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function failReviewWindowDelivery(int $attemptId): void
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $handler = function(MailEvent $event): void {
        $event->isValid = false;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        BackInStock::$plugin->getDelivery()->deliver($attemptId);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }
}

function reviewListsFor(Variant $variant): array
{
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $reviewCounts = (new ReflectionMethod($controller, '_reviewCounts'))->invoke($controller);
    $products = (new ReflectionMethod($controller, '_productActivityData'))->invoke($controller, 'all', (string)$variant->getSku(), 0, 'recent', 1, 100, true);
    $activity = (new ReflectionMethod($controller, '_activityData'))->invoke($controller, 1, 50, (int)$variant->id, null, true);

    return [
        'overview' => $reviewCounts[(int)$variant->id] ?? null,
        'products' => array_column($products['products'], 'variantId'),
        'activity' => $activity['total'],
    ];
}

it('lists a recent failure on a notification opened more than 30 days ago for review', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->maximumAttempts = 1;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'review-window@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempt = DeliveryAttempt::find()->where(['runId' => $run->id])->one();

    failReviewWindowDelivery((int)$attempt->id);

    // The variant has stayed in stock for a month, so the notification opened long before this failure.
    $monthAgo = Db::prepareDateForDb((new DateTime())->modify('-31 days'));
    RestockRun::updateAll(['openedAt' => $monthAgo, 'lastEvaluatedAt' => $monthAgo], ['id' => $run->id]);

    expect(reviewListsFor($variant))->toBe([
        'overview' => ['failed' => 1, 'unknown' => 0],
        'products' => [(int)$variant->id],
        'activity' => 1,
    ]);

    // A failure recorded more than 30 days ago leaves the review lists, as before.
    DeliveryAttempt::updateAll(['completedAt' => $monthAgo], ['runId' => $run->id]);

    expect(reviewListsFor($variant))->toBe([
        'overview' => null,
        'products' => [],
        'activity' => 0,
    ]);
});

it('keeps a recent failure listed for review after retention removes the failed subscriber', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->maximumAttempts = 1;
    $settings->historyRetention = 7;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'review-window-purged@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempt = DeliveryAttempt::find()->where(['runId' => $run->id])->one();

    failReviewWindowDelivery((int)$attempt->id);

    // The variant sells out, which ends the notification, and the customer then cancels. Someone else is still waiting,
    // so the variant stays in Products.
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getSubscriptions()->cancel($subscription);
    $this->createSubscription($variant, 'review-window-waiting@example.test');

    // A week later, retention removes the cancelled request and its delivery details.
    Subscription::updateAll(['dateUpdated' => Db::prepareDateForDb((new DateTime())->modify('-8 days'))], ['id' => $subscription->id]);

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(1)
        ->and(DeliveryAttempt::find()->where(['runId' => $run->id])->exists())->toBeFalse()
        ->and($run->refresh() && BackInStock::$plugin->getDelivery()->needsReview($run))->toBeTrue()
        ->and($run->availabilityKey)->toBeNull()
        ->and(reviewListsFor($variant))->toBe([
            'overview' => ['failed' => 1, 'unknown' => 0],
            'products' => [(int)$variant->id],
            'activity' => 1,
        ]);

    // Recording a problem updates the notification, so once it hasn't changed for more than 30 days it leaves the lists.
    RestockRun::updateAll(['dateUpdated' => Db::prepareDateForDb((new DateTime())->modify('-31 days'))], ['id' => $run->id]);

    expect(reviewListsFor($variant))->toBe([
        'overview' => null,
        'products' => [],
        'activity' => 0,
    ]);
});
