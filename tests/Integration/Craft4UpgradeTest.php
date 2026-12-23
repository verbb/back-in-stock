<?php

use verbb\backinstock\migrations\m261001_000000_add_site_id;
use verbb\backinstock\migrations\m261003_000000_subscription_controls;
use verbb\backinstock\migrations\m261005_000000_subscription_lifecycle;
use verbb\backinstock\migrations\m261005_010000_canonical_active_identity;
use verbb\backinstock\models\Subscription as SubscriptionModel;

use craft\db\Query;
use craft\helpers\StringHelper;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('upgrades requests from Craft 4 before Commerce has run its own migrations', function() {
    // A prefixed connection keeps this DDL away from the suite's installed schema and rollback transaction.
    $db = clone Craft::$app->getDb();
    $db->tablePrefix = 'bisc4_';
    $primarySiteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $deletedSiteId = $primarySiteId + 1;
    $projectConfig = Craft::$app->getProjectConfig();
    $configPaths = [
        'plugins.craft-commerce-back-in-stock.settings.notificationPolicy',
        'plugins.craft-commerce-back-in-stock.settings.emailTemplate',
        'plugins.craft-commerce-back-in-stock.settings.confirmationEmailTemplate',
    ];
    $originalConfig = array_combine($configPaths, array_map(fn(string $path) => $projectConfig->get($path), $configPaths));
    $tables = ['backinstock_delivery_attempts', 'backinstock_runs', 'backinstock_records', 'commerce_variants', 'commerce_stores', 'users', 'sites'];

    $dropTables = function() use ($db, $tables): void {
        foreach ($tables as $table) {
            if ($db->tableExists("{{%$table}}")) {
                $db->createCommand()->dropTable("{{%$table}}")->execute();
            }
        }
    };
    $dropTables();

    try {
        // Commerce 4 has one store with nothing to mark it as primary, and no commerce_site_stores table.
        foreach (['users', 'commerce_stores', 'commerce_variants'] as $table) {
            $db->createCommand()->createTable("{{%$table}}", ['id' => 'pk'])->execute();
        }

        $db->createCommand()->createTable('{{%sites}}', ['id' => 'pk', 'dateDeleted' => 'datetime NULL'])->execute();
        $db->createCommand()->createTable('{{%backinstock_records}}', [
            'id' => 'pk',
            'email' => "string(255) NOT NULL DEFAULT ''",
            'variantId' => 'integer NOT NULL',
            'locale' => 'string(255)',
            'options' => 'text',
            'isNotified' => 'boolean DEFAULT FALSE',
            'dateCreated' => 'datetime NOT NULL',
            'dateUpdated' => 'datetime NOT NULL',
            'uid' => 'char(36)',
        ])->execute();
        $db->createCommand()->insert('{{%commerce_stores}}', ['id' => 7])->execute();
        $db->createCommand()->insert('{{%sites}}', ['id' => $primarySiteId])->execute();
        $db->createCommand()->insert('{{%sites}}', ['id' => $deletedSiteId, 'dateDeleted' => '2024-01-02 00:00:00'])->execute();

        $rows = [
            ['waiting@example.test', false],
            ['done@example.test', true],
            ['deleted-site@example.test', false],
        ];

        foreach ($rows as [$email, $isNotified]) {
            $db->createCommand()->insert('{{%backinstock_records}}', [
                'email' => $email,
                'variantId' => 11,
                'locale' => 'en-US',
                'options' => '[]',
                'isNotified' => $isNotified,
                'dateCreated' => '2024-01-01 00:00:00',
                'dateUpdated' => '2024-01-01 00:00:00',
                'uid' => StringHelper::UUID(),
            ])->execute();
        }

        (new m261001_000000_add_site_id(['db' => $db]))->safeUp();
        $db->createCommand()->update('{{%backinstock_records}}', ['siteId' => $deletedSiteId], ['email' => 'deleted-site@example.test'])->execute();

        (new m261003_000000_subscription_controls(['db' => $db]))->safeUp();
        (new m261005_000000_subscription_lifecycle(['db' => $db]))->safeUp();
        (new m261005_010000_canonical_active_identity(['db' => $db]))->safeUp();

        $migrated = (new Query())->from('{{%backinstock_records}}')->orderBy(['id' => SORT_ASC])->all($db);

        expect($migrated[0]['state'])->toBe(SubscriptionModel::STATE_ACTIVE)
            ->and((int)$migrated[0]['siteId'])->toBe($primarySiteId)
            ->and((int)$migrated[0]['storeId'])->toBe(7)
            ->and($migrated[0]['activeKey'])->toBe(SubscriptionModel::createActiveKey('waiting@example.test', 11, $primarySiteId, 7, 'en-US'))
            ->and($migrated[1]['state'])->toBe(SubscriptionModel::STATE_NOTIFIED)
            ->and((int)$migrated[1]['storeId'])->toBe(7)
            ->and($migrated[1]['activeKey'])->toBeNull()
            ->and(substr($migrated[1]['notifiedAt'], 0, 10))->toBe('2024-01-01')
            // Commerce won't give a deleted site a store, so its request is cancelled, as it is on Craft 5.
            ->and($migrated[2]['state'])->toBe(SubscriptionModel::STATE_CANCELLED)
            ->and($migrated[2]['cancelSource'])->toBe('upgrade')
            ->and((int)$migrated[2]['storeId'])->toBe(7)
            ->and($migrated[2]['activeKey'])->toBeNull();
    } finally {
        $dropTables();
        $db->close();

        foreach ($originalConfig as $path => $value) {
            if ($value === null) {
                $projectConfig->remove($path);
            } else {
                $projectConfig->set($path, $value);
            }
        }
    }
});
