<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('closes the run when a product sells out while it is disabled, so its next restock starts a new run', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'hidden-first@example.test');
    $waiting = $this->createSubscription($variant, 'hidden-waiting@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();
    $elements = Craft::$app->getElements();
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $firstRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getDelivery()->deliver((int)DeliveryAttempt::find()->where(['runId' => $firstRun->id])->one()->id);

    $product = $variant->getOwner();
    $product->enabled = false;
    expect($elements->saveElement($product))->toBeTrue();

    $inventory->updatePurchasableInventoryLevel($variant, 0);

    expect($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $firstRun->refresh();

    expect($firstRun->availabilityKey)->toBeNull()
        ->and($firstRun->closedAt)->not->toBeNull();

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $product->enabled = true;
    expect($elements->saveElement($product))->toBeTrue();

    $secondRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($secondRun->id)->not->toBe($firstRun->id)
        ->and(DeliveryAttempt::find()->where(['runId' => $secondRun->id, 'subscriptionId' => $waiting->id])->exists())->toBeTrue();
});

it('leaves the run open while a disabled product is still in stock', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'hidden-stocked@example.test');
    $this->createSubscription($variant, 'hidden-stocked-waiting@example.test');
    $availability = BackInStock::$plugin->getAvailability();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    $product = $variant->getOwner();
    $product->enabled = false;
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

    expect($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $run->refresh();

    expect($run->availabilityKey)->not->toBeNull()
        ->and($run->closedAt)->toBeNull();
});
