<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\migrations\m261005_000000_subscription_lifecycle;
use verbb\backinstock\migrations\m261005_010000_canonical_active_identity;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\tests\Integration\TestCase;

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\helpers\StringHelper;

uses(TestCase::class);

/**
 * Runs the update from 4.1 on its own tables and returns the requests by email. Each round of site stores runs the main
 * migration again, as a retry after a failed update does.
 */
function upgradeRequestsWithSiteStores(array $requests, array $rounds): array
{
    // A prefixed connection keeps this DDL away from the suite's installed schema and rollback transaction.
    $db = clone Craft::$app->getDb();
    $db->tablePrefix = 'bisdu_';
    $projectConfig = Craft::$app->getProjectConfig();
    $settingsPath = 'plugins.craft-commerce-back-in-stock.settings';
    $settingNames = ['notificationPolicy', 'emailTemplate', 'confirmationEmailTemplate'];
    $addedSettings = array_filter($settingNames, fn($name) => $projectConfig->get("$settingsPath.$name") === null);
    $tables = ['backinstock_delivery_attempts', 'backinstock_runs', 'backinstock_records', 'commerce_site_stores', 'commerce_variants', 'commerce_stores', 'users'];

    $dropTables = function() use ($db, $tables): void {
        foreach ($tables as $table) {
            if ($db->tableExists("{{%$table}}")) {
                $db->createCommand()->dropTable("{{%$table}}")->execute();
            }
        }
    };
    $dropTables();

    try {
        foreach (['users', 'commerce_variants'] as $table) {
            $db->createCommand()->createTable("{{%$table}}", ['id' => 'pk'])->execute();
        }

        $db->createCommand()->createTable('{{%commerce_stores}}', ['id' => 'pk', 'primary' => 'boolean NOT NULL'])->execute();
        $db->createCommand()->createTable('{{%commerce_site_stores}}', ['siteId' => 'integer', 'storeId' => 'integer'])->execute();
        $db->createCommand()->createTable('{{%backinstock_records}}', [
            'id' => 'pk',
            'email' => "string(255) NOT NULL DEFAULT ''",
            'variantId' => 'integer',
            'siteId' => 'integer',
            'locale' => 'string(12)',
            'options' => 'text',
            'isNotified' => 'boolean',
            'pendingKey' => 'char(64)',
            'dateCreated' => 'datetime NOT NULL',
            'dateUpdated' => 'datetime NOT NULL',
            'uid' => 'char(36)',
        ])->execute();
        $db->createCommand()->createIndex('bisdu_pendingKey', '{{%backinstock_records}}', ['pendingKey'], true)->execute();
        $db->createCommand()->insert('{{%commerce_stores}}', ['id' => 1, 'primary' => true])->execute();

        foreach ($requests as [$email, $variantId, $siteId, $isNotified]) {
            $db->createCommand()->insert('{{%backinstock_records}}', [
                'email' => $email,
                'variantId' => $variantId,
                'siteId' => $siteId,
                'locale' => Craft::$app->language,
                'isNotified' => $isNotified,
                'pendingKey' => $isNotified ? null : Log::createPendingKey($email, $variantId, $siteId, Craft::$app->language),
                'dateCreated' => '2024-01-01 00:00:00',
                'dateUpdated' => '2024-01-01 00:00:00',
                'uid' => StringHelper::UUID(),
            ])->execute();
        }

        foreach ($rounds as $siteStores) {
            $db->createCommand()->delete('{{%commerce_site_stores}}')->execute();

            foreach ($siteStores as $siteId => $storeId) {
                $db->createCommand()->insert('{{%commerce_site_stores}}', ['siteId' => $siteId, 'storeId' => $storeId])->execute();
            }

            expect((new m261005_000000_subscription_lifecycle(['db' => $db]))->safeUp())->toBeTrue();
        }

        expect((new m261005_010000_canonical_active_identity(['db' => $db]))->safeUp())->toBeTrue();

        return (new Query())->from('{{%backinstock_records}}')->indexBy('email')->all($db);
    } finally {
        $dropTables();
        $db->close();

        // The update sets these when they're missing.
        foreach ($addedSettings as $name) {
            $projectConfig->remove("$settingsPath.$name");
        }
    }
}

it('frees the identity of a waiting request on a deleted site when updating from 4.1', function(int $attempts) {
    // Site 4 was deleted, which removes its store straight away. The site and its requests stay until garbage collection.
    $requests = upgradeRequestsWithSiteStores([
        ['waiting@example.test', 11, 4, false],
        ['live@example.test', 11, 3, false],
        ['deleted-notified@example.test', 11, 4, true],
        ['live-notified@example.test', 11, 3, true],
        ['', 11, 3, false],
    ], array_fill(0, $attempts, [3 => 1]));

    expect($requests['waiting@example.test']['state'])->toBe(SubscriptionModel::STATE_CANCELLED)
        ->and($requests['waiting@example.test']['cancelSource'])->toBe('upgrade')
        ->and($requests['waiting@example.test']['activeKey'])->toBeNull()
        ->and($requests['waiting@example.test']['pendingKey'])->toBeNull()
        ->and($requests['live@example.test']['state'])->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and($requests['live@example.test']['activeKey'])->toBe(SubscriptionModel::createActiveKey('live@example.test', 11, 3, 1, Craft::$app->language))
        ->and($requests['live@example.test']['pendingKey'])->toBe(Log::createPendingKey('live@example.test', 11, 3, Craft::$app->language))
        ->and($requests['']['state'])->toBe(SubscriptionModel::STATE_CANCELLED)
        ->and($requests['']['pendingKey'])->toBeNull();

    foreach (['deleted-notified@example.test', 'live-notified@example.test'] as $email) {
        expect($requests[$email]['state'])->toBe(SubscriptionModel::STATE_NOTIFIED)
            ->and($requests[$email]['activeKey'])->toBeNull()
            ->and($requests[$email]['pendingKey'])->toBeNull();
    }
})->with(['in one go' => 1, 'after a failed attempt' => 2]);

it('lets a customer ask again on a site that comes back after updating from 4.1', function() {
    $variant = $this->createVariant();
    $formerRequest = $this->createSubscription($variant, 'returning@example.test');
    $upgraded = upgradeRequestsWithSiteStores([['returning@example.test', $variant->id, $variant->siteId, false]], [[]])['returning@example.test'];

    // The site is back, and the request is as the update left it.
    Subscription::updateAll(array_intersect_key($upgraded, array_flip(['state', 'activeKey', 'pendingKey', 'cancelledAt', 'cancelSource'])), ['id' => $formerRequest->id]);

    $request = $this->createSubscription($variant, 'returning@example.test');

    expect($request->id)->not->toBe($formerRequest->id)
        ->and($request->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and(Subscription::findOne($formerRequest->id)->state)->toBe(SubscriptionModel::STATE_CANCELLED);

    // They're waiting now, so asking once more doesn't add them twice.
    $log = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $log->setEmail('returning@example.test');

    expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeFalse()
        ->and($log->getHasOnlyDuplicateError())->toBeTrue();
});

it('doesn’t add a customer twice when their site comes back before a failed update is run again', function() {
    $variant = $this->createVariant();
    $formerRequest = $this->createSubscription($variant, 'returning@example.test');
    $storeId = Commerce::getInstance()->getStores()->getStoreBySiteId($variant->siteId)->id;
    $upgraded = upgradeRequestsWithSiteStores([['returning@example.test', $variant->id, $variant->siteId, false]], [[], [$variant->siteId => 1]])['returning@example.test'];

    // The second attempt finds the site's store, so the customer is waiting again.
    expect($upgraded['state'])->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and($upgraded['cancelledAt'])->toBeNull()
        ->and($upgraded['cancelSource'])->toBeNull()
        ->and($upgraded['activeKey'])->toBe(SubscriptionModel::createActiveKey('returning@example.test', $variant->id, $variant->siteId, 1, Craft::$app->language));

    // The real store can have another ID, which is part of this key.
    Subscription::updateAll([
        'pendingKey' => $upgraded['pendingKey'],
        'activeKey' => SubscriptionModel::createActiveKey('returning@example.test', $variant->id, $variant->siteId, $storeId, Craft::$app->language),
    ], ['id' => $formerRequest->id]);

    $log = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $log->setEmail('returning@example.test');

    expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeFalse()
        ->and($log->getHasOnlyDuplicateError())->toBeTrue()
        ->and((int)Subscription::find()->where(['variantId' => $variant->id])->count())->toBe(1);
});
