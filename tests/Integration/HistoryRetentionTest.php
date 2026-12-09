<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\Subscription;

use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;

use Symfony\Component\Mailer\Transport;


uses(verbb\backinstock\tests\Integration\TestCase::class);

it('keeps completed history an open restock run still counts until the run closes', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->historyRetention = 1;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'history-first@example.test');
    $second = $this->createSubscription($variant, 'history-second@example.test');
    $waiting = $this->createSubscription($variant, 'history-waiting@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    foreach (DeliveryAttempt::find()->where(['runId' => $run->id])->all() as $attempt) {
        BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id);
    }

    $twoDaysAgo = Db::prepareDateForDb((new DateTime())->modify('-2 days'));
    Subscription::updateAll(['dateUpdated' => $twoDaysAgo], ['id' => [$first->id, $second->id]]);

    // The variant is still in stock, so the run is still the same restock.
    expect($subscriptions->purgeHistory())->toBe(0);

    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $run->refresh();

    expect($run->selectedCount)->toBe(2)
        ->and($run->sentCount)->toBe(2)
        ->and(DeliveryAttempt::find()->where(['subscriptionId' => $waiting->id])->exists())->toBeFalse();

    // Once the run closes, its history follows the normal retention period.
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    // Closing the run leaves subscriptions alone, but backdate again so the purge below doesn't depend on that.
    Subscription::updateAll(['dateUpdated' => $twoDaysAgo], ['id' => [$first->id, $second->id]]);

    expect($subscriptions->purgeHistory())->toBe(2)
        ->and(Subscription::findOne($first->id))->toBeNull()
        ->and(Subscription::findOne($second->id))->toBeNull()
        ->and(Subscription::findOne($waiting->id))->not->toBeNull();
});
