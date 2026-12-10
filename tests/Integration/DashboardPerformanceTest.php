<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\migrations\m261210_000000_record_uid_index;

use craft\helpers\Db;
use craft\models\Site;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('indexes request UIDs for cancellation links, and the migration can run again', function() {
    $db = Craft::$app->getDb();
    $indexedColumns = fn(): array => array_map(fn($index) => $index->columnNames, $db->getSchema()->getTableIndexes('{{%backinstock_records}}', true));

    expect($indexedColumns())->toContain(['uid']);

    $migration = new m261210_000000_record_uid_index();
    $runMigration = function() use ($migration): void {
        ob_start();

        try {
            expect($migration->safeUp())->toBeTrue();
        } finally {
            ob_end_clean();
        }
    };

    // An upgraded store has no index yet. PostgreSQL rolls schema changes back with the test, so only it drops one.
    if ($db->getIsPgsql()) {
        foreach ($db->getSchema()->getTableIndexes('{{%backinstock_records}}', true) as $index) {
            if ($index->columnNames === ['uid']) {
                $db->createCommand()->dropIndex($index->name, '{{%backinstock_records}}')->execute();
            }
        }

        expect($indexedColumns())->not->toContain(['uid']);
        $runMigration();
        expect($indexedColumns())->toContain(['uid']);
    }

    $runMigration();

    expect(array_filter($indexedColumns(), fn(array $columns) => $columns === ['uid']))->toHaveCount(1);
});

it('shows the Overview’s newest activity without counting every entry', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();

    foreach (range(1, 10) as $number) {
        $this->createSubscription($variant, "overview-$number@example.test");
    }

    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $activity = new ReflectionMethod($controller, '_activityData');
    // Craft profiles every query in dev mode, so the logger's count shows which queries ran.
    $queriesFor = function(callable $callback): array {
        $before = Yii::getLogger()->getDbProfiling()[0];
        $result = $callback();

        return [$result, Yii::getLogger()->getDbProfiling()[0] - $before];
    };
    [$paged, $pagedQueries] = $queriesFor(fn() => $activity->invoke($controller, 1, 8));
    [$overview, $overviewQueries] = $queriesFor(fn() => $activity->invoke($controller, 1, 8, 0, null, false, false));

    expect($overview['entries'])->toEqual($paged['entries'])
        ->and($overview['entries'])->toHaveCount(8)
        ->and($overview['total'])->toBeNull()
        ->and($paged['total'])->toBeGreaterThanOrEqual(10)
        ->and($overviewQueries)->toBeLessThan($pagedQueries);
});
