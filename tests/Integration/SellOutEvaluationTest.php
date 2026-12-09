<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\DeliveryAttempt;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('cancels a notification’s later batches when an availability check finds the variant sold out', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchSize = 1;
    $settings->batchDelay = 600;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));
    $inventory = Commerce::getInstance()->getInventory();
    $availability = BackInStock::$plugin->getAvailability();
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'sell-out-first@example.test');
    $second = $this->createSubscription($variant, 'sell-out-second@example.test');
    $third = $this->createSubscription($variant, 'sell-out-third@example.test');

    $inventory->updatePurchasableInventoryLevel($variant, 3);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();
    BackInStock::$plugin->getDelivery()->deliver((int)$attempts[$first->id]->id);

    // The variant sells out before the later batches are due, and the check after the sale closes the notification.
    $inventory->updatePurchasableInventoryLevel($variant, 0);
    expect($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $run->refresh();
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();

    expect($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($run->availabilityKey)->toBeNull()
        ->and($attempts[$second->id]->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
        ->and($attempts[$second->id]->errorCode)->toBe('stock-unavailable')
        ->and($attempts[$third->id]->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
        ->and($attempts[$third->id]->errorCode)->toBe('stock-unavailable')
        ->and($run->nextBatchAt)->toBeNull()
        ->and($run->sentCount)->toBe(1)
        ->and($run->cancelledCount)->toBe(2);

    // One unit comes back. Only the next waiting customer is selected, and the old notification's queued job sends nothing.
    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $restock = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getDelivery()->deliver((int)$attempts[$third->id]->id);
    $third->refresh();

    expect($restock->id)->not->toBe($run->id)
        ->and(array_map('intval', DeliveryAttempt::find()->where(['runId' => $restock->id])->select('subscriptionId')->column()))->toBe([(int)$second->id])
        ->and($third->state)->toBe(SubscriptionModel::STATE_ACTIVE);
});
