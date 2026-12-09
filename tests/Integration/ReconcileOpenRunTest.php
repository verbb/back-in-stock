<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('closes a run nobody is waiting on when reconcile finds the variant sold out', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'reconcile-first@example.test');
    $this->createSubscription($variant, 'reconcile-second@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    $inventory->updatePurchasableInventoryLevel($variant, 2);
    $firstRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    foreach (DeliveryAttempt::find()->where(['runId' => $firstRun->id])->all() as $attempt) {
        BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id);
    }

    // The sell-out's queued evaluation never runs here, as if the job was lost, so only reconcile sees it.
    $inventory->updatePurchasableInventoryLevel($variant, 0);
    $availability->reconcile();
    $firstRun->refresh();

    expect($firstRun->availabilityKey)->toBeNull();

    $waiting = $this->createSubscription($variant, 'reconcile-waiting@example.test');
    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $secondRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($secondRun->id)->not->toBe($firstRun->id)
        ->and(DeliveryAttempt::find()->where(['runId' => $secondRun->id, 'subscriptionId' => $waiting->id])->exists())->toBeTrue();
});
