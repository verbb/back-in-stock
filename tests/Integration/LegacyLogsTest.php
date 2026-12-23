<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\Json;
use craft\helpers\StringHelper;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('returns subscriptions as legacy Log models from the deprecated Logs service', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'legacy-logs@example.test');

    $logs = array_values(array_filter(
        BackInStock::$plugin->getLogs()->getAllLogs(),
        fn(Log $log) => (int)$log->id === (int)$subscription->id,
    ));

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->getEmail())->toBe('legacy-logs@example.test')
        ->and($logs[0]->variantId)->toBe((int)$variant->id)
        ->and($logs[0]->siteId)->toBe((int)$variant->siteId)
        ->and($logs[0]->isNotified)->toBeFalse();
});

/**
 * Loads the requests as a 4.x integration would, through the deprecated Logs service.
 */
function legacyLogsById(array $ids): array
{
    // getAllLogs() keeps its list for the process, and earlier tests may have filled it.
    (new ReflectionProperty(BackInStock::$plugin->getLogs(), '_logs'))->setValue(BackInStock::$plugin->getLogs(), null);
    $ids = array_map('intval', $ids);

    return array_values(array_filter(BackInStock::$plugin->getLogs()->getAllLogs(), fn(Log $log) => in_array((int)$log->id, $ids, true)));
}

it('keeps a request’s state, owner and store when a legacy integration saves it again', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $userId = (int)User::find()->status(null)->one()->id;
    $subscriptions = BackInStock::$plugin->getSubscriptions();

    // A customer who was signed in when they subscribed, then cancelled.
    $cancelled = $this->createSubscription($variant, 'legacy-resave-cancelled@example.test');
    Subscription::updateAll(['userId' => $userId], ['id' => $cancelled->id]);
    $cancelled->refresh();
    $subscriptions->cancel($cancelled);

    $expired = $this->createSubscription($variant, 'legacy-resave-expired@example.test');
    Subscription::updateAll(['dateUpdated' => Db::prepareDateForDb((new DateTime())->modify('-' . ($settings->activeExpiry + 1) . ' days'))], ['id' => $expired->id]);
    expect($subscriptions->expireStale())->toBe(1);

    $settings->requireVerification = true;
    $pending = $this->createSubscription($variant, 'legacy-resave-pending@example.test');
    $settings->requireVerification = false;

    // A request made while its site belonged to another store.
    $db = Craft::$app->getDb();
    $db->createCommand()->insert('{{%commerce_stores}}', [
        'name' => 'Previous store',
        'handle' => 'previousStore' . StringHelper::randomString(6),
        'primary' => false,
        'dateCreated' => Db::prepareDateForDb(new DateTime()),
        'dateUpdated' => Db::prepareDateForDb(new DateTime()),
        'uid' => StringHelper::UUID(),
    ])->execute();
    $previousStoreId = (int)$db->getLastInsertID('{{%commerce_stores}}');
    $moved = $this->createSubscription($variant, 'legacy-resave-moved@example.test');
    Subscription::updateAll([
        'userId' => $userId,
        'storeId' => $previousStoreId,
        'activeKey' => SubscriptionModel::createActiveKey('legacy-resave-moved@example.test', (int)$variant->id, (int)$variant->siteId, $previousStoreId, Craft::$app->language),
    ], ['id' => $moved->id]);

    $rows = [$cancelled, $expired, $pending, $moved];
    $before = [];

    foreach ($rows as $row) {
        $row->refresh();
        $before[$row->id] = $row->getAttributes(['state', 'activeKey', 'pendingKey', 'userId', 'storeId']);
    }

    // The 4.1 pattern of adding details to every request that hasn't been notified.
    foreach (legacyLogsById(array_keys($before)) as $log) {
        expect($log->isNotified)->toBeFalse();
        $log->options = ['note' => 'imported'];

        expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeTrue();
    }

    $after = [];

    foreach ($rows as $row) {
        $row->refresh();
        $after[$row->id] = $row->getAttributes(['state', 'activeKey', 'pendingKey', 'userId', 'storeId']);

        expect(Json::decodeIfJson($row->options))->toBe(['note' => 'imported']);
    }

    expect($after)->toBe($before);

    expect($cancelled->state)->toBe(SubscriptionModel::STATE_CANCELLED)
        ->and($expired->state)->toBe(SubscriptionModel::STATE_EXPIRED)
        ->and($pending->state)->toBe(SubscriptionModel::STATE_PENDING_VERIFICATION)
        ->and((int)$moved->storeId)->toBe($previousStoreId)
        ->and((int)$cancelled->userId)->toBe($userId);
});

it('still marks a request notified, or waiting again, when a legacy integration changes isNotified', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $userId = (int)User::find()->status(null)->one()->id;
    $subscription = $this->createSubscription($variant, 'legacy-resave-notified@example.test');
    Subscription::updateAll(['userId' => $userId], ['id' => $subscription->id]);
    $activeKey = $subscription->refresh() ? $subscription->activeKey : null;
    $pendingKey = $subscription->pendingKey;

    [$log] = legacyLogsById([$subscription->id]);
    $log->isNotified = true;

    expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeTrue()
        ->and($subscription->refresh() ? $subscription->getAttributes(['state', 'activeKey', 'pendingKey', 'userId']) : null)->toBe([
            'state' => SubscriptionModel::STATE_NOTIFIED,
            'activeKey' => null,
            'pendingKey' => null,
            'userId' => $userId,
        ]);

    $log->isNotified = false;

    expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeTrue()
        ->and($subscription->refresh() ? $subscription->getAttributes(['state', 'activeKey', 'pendingKey', 'userId']) : null)->toBe([
            'state' => SubscriptionModel::STATE_ACTIVE,
            'activeKey' => $activeKey,
            'pendingKey' => $pendingKey,
            'userId' => $userId,
        ]);
});
