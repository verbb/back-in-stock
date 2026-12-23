<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use craft\helpers\Db;


uses(verbb\backinstock\tests\Integration\TestCase::class);

dataset('very large day counts', [
    'six nines' => 999999,
    'PHP_INT_MAX' => PHP_INT_MAX,
]);

it('expires nothing when the expiry periods are very large', function(int $days) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->activeExpiry = $days;
    $settings->pendingExpiry = $days;
    $variant = $this->createVariant();
    $active = $this->createSubscription($variant, 'expiry-limit-active@example.test');
    $pending = $this->createSubscription($variant, 'expiry-limit-pending@example.test');
    $tenYearsAgo = Db::prepareDateForDb((new DateTime())->modify('-10 years'));

    Subscription::updateAll(['dateUpdated' => $tenYearsAgo], ['id' => $active->id]);
    Subscription::updateAll(['state' => SubscriptionModel::STATE_PENDING_VERIFICATION, 'activeKey' => null, 'dateUpdated' => $tenYearsAgo], ['id' => $pending->id]);

    expect(BackInStock::$plugin->getSubscriptions()->expireStale())->toBe(0)
        ->and(Subscription::findOne($active->id)->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and(Subscription::findOne($pending->id)->state)->toBe(SubscriptionModel::STATE_PENDING_VERIFICATION);

    // The usual periods still apply to the same requests.
    $settings->activeExpiry = 365;
    $settings->pendingExpiry = 7;

    expect(BackInStock::$plugin->getSubscriptions()->expireStale())->toBe(2);
})->with('very large day counts');

it('purges nothing when the history retention period is very large', function(int $days) {
    BackInStock::$plugin->getSettings()->historyRetention = $days;
    $variant = $this->createVariant();
    $notified = $this->createSubscription($variant, 'retention-limit@example.test');

    Subscription::updateAll([
        'state' => SubscriptionModel::STATE_NOTIFIED,
        'activeKey' => null,
        'dateUpdated' => Db::prepareDateForDb((new DateTime())->modify('-10 years')),
    ], ['id' => $notified->id]);

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(0)
        ->and(Subscription::findOne($notified->id))->not->toBeNull();

    BackInStock::$plugin->getSettings()->historyRetention = 90;

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(1);
})->with('very large day counts');
