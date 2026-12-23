<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\migrations\Install;
use verbb\backinstock\migrations\m261221_000000_commerce_foreign_keys;

use craft\base\PluginInterface;
use craft\commerce\Plugin as Commerce;
use craft\db\Connection;
use craft\db\Query;
use craft\events\PluginEvent;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\services\Plugins;

uses(verbb\backinstock\tests\Integration\TestCase::class);

// Every Back in Stock column that should cascade with a Commerce variant or store.
const COMMERCE_FOREIGN_KEYS = [
    ['backinstock_records', 'variantId', 'commerce_variants'],
    ['backinstock_records', 'storeId', 'commerce_stores'],
    ['backinstock_inventory', 'variantId', 'commerce_variants'],
    ['backinstock_runs', 'variantId', 'commerce_variants'],
    ['backinstock_runs', 'storeId', 'commerce_stores'],
];

// Installs only Back in Stock's schema, as when Commerce isn't installed. A prefixed connection keeps this DDL away from
// the suite's installed schema and rollback transaction.
function installWithoutCommerce(string $prefix): Connection
{
    $db = clone Craft::$app->getDb();
    $db->tablePrefix = $prefix;
    dropCommerceForeignKeySchema($db);

    foreach (['sites', 'users'] as $table) {
        $db->createCommand()->createTable("{{%$table}}", ['id' => 'pk'])->execute();
    }

    $install = new Install(['db' => $db, 'compact' => true]);
    expect($install->safeUp())->toBeTrue();

    return $db;
}

function installBeforeCommerce(string $prefix): Connection
{
    $db = installWithoutCommerce($prefix);

    // Commerce's tables only arrive when Commerce is installed afterwards.
    foreach (['commerce_variants', 'commerce_stores'] as $table) {
        $db->createCommand()->createTable("{{%$table}}", ['id' => 'pk'])->execute();
    }

    return $db;
}

// Fires what Craft fires once a plugin is installed, with the prefixed connection standing in for the app's.
function triggerAfterInstall(PluginInterface $plugin, Connection $db): void
{
    // The migrator keeps the connection it's created with, and the migration history is in the app's.
    BackInStock::$plugin->getMigrator();
    $appDb = Craft::$app->getDb();
    Craft::$app->set('db', $db);

    try {
        Craft::$app->getPlugins()->trigger(Plugins::EVENT_AFTER_INSTALL_PLUGIN, new PluginEvent(['plugin' => $plugin]));
    } finally {
        Craft::$app->set('db', $appDb);
    }
}

function dropCommerceForeignKeySchema(Connection $db): void
{
    $tables = ['backinstock_delivery_attempts', 'backinstock_runs', 'backinstock_inventory', 'backinstock_records', 'commerce_variants', 'commerce_stores', 'sites', 'users'];

    foreach ($tables as $table) {
        if ($db->tableExists("{{%$table}}")) {
            $db->createCommand()->dropTable("{{%$table}}")->execute();
        }
    }
}

function missingCommerceForeignKeys(Connection $db): array
{
    $db->getSchema()->refresh();
    $missing = [];

    foreach (COMMERCE_FOREIGN_KEYS as [$table, $column, $refTable]) {
        $name = Db::findForeignKey("{{%$table}}", [$column], $db);
        $reference = $name ? $db->getSchema()->getTableSchema("{{%$table}}")->foreignKeys[$name][0] : null;

        if ($reference !== $db->getSchema()->getRawTableName("{{%$refTable}}")) {
            $missing[] = "$table.$column";
        }
    }

    return $missing;
}

it('adds the Commerce foreign keys when Commerce is installed after Back in Stock', function() {
    $db = installBeforeCommerce('bisfka_');

    try {
        expect(missingCommerceForeignKeys($db))->toHaveCount(count(COMMERCE_FOREIGN_KEYS));

        // Any other plugin's install leaves the schema alone.
        triggerAfterInstall(BackInStock::$plugin, $db);
        expect(missingCommerceForeignKeys($db))->toHaveCount(count(COMMERCE_FOREIGN_KEYS));

        triggerAfterInstall(Commerce::getInstance(), $db);
        expect(missingCommerceForeignKeys($db))->toBe([]);
    } finally {
        dropCommerceForeignKeySchema($db);
        $db->close();
    }
});

it('leaves the Commerce foreign keys to the migration while an update still has it to run', function() {
    $db = installBeforeCommerce('bisfkc_');
    $name = 'm261221_000000_commerce_foreign_keys';
    $plugins = Craft::$app->getPlugins();
    $schemaVersion = BackInStock::$plugin->schemaVersion;

    try {
        // The updated files are in place, but the site hasn't run their migrations yet.
        BackInStock::$plugin->getMigrator()->removeMigrationHistory($name);
        triggerAfterInstall(Commerce::getInstance(), $db);
        expect(missingCommerceForeignKeys($db))->toHaveCount(count(COMMERCE_FOREIGN_KEYS));

        // Once it has run, a later pending update won't add the keys, so the install still has to.
        BackInStock::$plugin->getMigrator()->addMigrationHistory($name);
        BackInStock::$plugin->schemaVersion = '99.0.0';
        expect($plugins->isPluginUpdatePending(BackInStock::$plugin))->toBeTrue();
        triggerAfterInstall(Commerce::getInstance(), $db);
        expect(missingCommerceForeignKeys($db))->toBe([]);
    } finally {
        BackInStock::$plugin->schemaVersion = $schemaVersion;
        dropCommerceForeignKeySchema($db);
        $db->close();
    }
});

it('changes nothing when the migration runs without Commerce installed', function() {
    $db = installWithoutCommerce('bisfkd_');

    try {
        $migration = new m261221_000000_commerce_foreign_keys(['db' => $db, 'compact' => true]);

        expect($migration->safeUp())->toBeTrue()
            ->and(missingCommerceForeignKeys($db))->toHaveCount(count(COMMERCE_FOREIGN_KEYS))
            ->and(Db::findForeignKey('{{%backinstock_records}}', ['siteId'], $db))->not->toBeNull();
    } finally {
        dropCommerceForeignKeySchema($db);
        $db->close();
    }
});

it('repairs an install that is missing its Commerce foreign keys, and can run again', function() {
    $db = installBeforeCommerce('bisfkb_');
    $now = Db::prepareDateForDb(new DateTime());
    $insert = function(string $table, array $columns) use ($db, $now): int {
        $db->createCommand()->insert("{{%$table}}", $columns + [
            'dateCreated' => $now,
            'dateUpdated' => $now,
            'uid' => StringHelper::UUID(),
        ])->execute();

        return (int)$db->getLastInsertID();
    };
    $subscription = fn(int $variantId, int $storeId, string $email) => $insert('backinstock_records', [
        'email' => $email,
        'variantId' => $variantId,
        'siteId' => 1,
        'recipientKey' => str_repeat('a', 64),
        'storeId' => $storeId,
    ]);
    $run = fn(int $variantId, int $storeId) => $insert('backinstock_runs', [
        'variantId' => $variantId,
        'storeId' => $storeId,
        'notificationPolicy' => 'all',
        'openedAt' => $now,
        'lastEvaluatedAt' => $now,
    ]);
    $attempt = fn(int $runId, int $subscriptionId) => $insert('backinstock_delivery_attempts', [
        'runId' => $runId,
        'subscriptionId' => $subscriptionId,
        'dueAt' => $now,
    ]);
    $ids = fn(string $table) => array_map('intval', (new Query())->select('id')->from("{{%$table}}")->orderBy(['id' => SORT_ASC])->column($db));

    try {
        $db->createCommand()->insert('{{%sites}}', ['id' => 1])->execute();
        $db->createCommand()->insert('{{%commerce_variants}}', ['id' => 10])->execute();
        $db->createCommand()->insert('{{%commerce_stores}}', ['id' => 1])->execute();

        // Variant 20 and store 2 were deleted while the keys were missing, which left their rows behind.
        $live = $subscription(10, 1, 'live@example.test');
        $purgedVariant = $subscription(20, 1, 'purged-variant@example.test');
        $deletedStore = $subscription(10, 2, 'deleted-store@example.test');
        $liveInventory = $insert('backinstock_inventory', ['variantId' => 10]);
        $insert('backinstock_inventory', ['variantId' => 20]);
        $liveRun = $run(10, 1);
        $purgedRun = $run(20, 1);
        $deletedStoreRun = $run(10, 2);
        $liveAttempt = $attempt($liveRun, $live);
        $attempt($purgedRun, $live);
        $attempt($liveRun, $purgedVariant);
        $attempt($deletedStoreRun, $deletedStore);

        expect(missingCommerceForeignKeys($db))->toHaveCount(count(COMMERCE_FOREIGN_KEYS));

        $migration = new m261221_000000_commerce_foreign_keys(['db' => $db, 'compact' => true]);
        expect($migration->safeUp())->toBeTrue()
            ->and(missingCommerceForeignKeys($db))->toBe([])
            ->and($ids('backinstock_records'))->toBe([$live])
            ->and($ids('backinstock_inventory'))->toBe([$liveInventory])
            ->and($ids('backinstock_runs'))->toBe([$liveRun])
            ->and($ids('backinstock_delivery_attempts'))->toBe([$liveAttempt]);

        expect($migration->safeUp())->toBeTrue()
            ->and(missingCommerceForeignKeys($db))->toBe([])
            ->and($ids('backinstock_records'))->toBe([$live]);

        // The keys now remove a purged variant's requests and history, as on an install made after Commerce.
        $db->createCommand()->delete('{{%commerce_variants}}', ['id' => 10])->execute();

        expect($ids('backinstock_records'))->toBe([])
            ->and($ids('backinstock_inventory'))->toBe([])
            ->and($ids('backinstock_runs'))->toBe([])
            ->and($ids('backinstock_delivery_attempts'))->toBe([]);
    } finally {
        dropCommerceForeignKeySchema($db);
        $db->close();
    }
});
