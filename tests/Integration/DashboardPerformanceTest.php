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
        // The logger empties itself once it's full, so start each count with it empty.
        Yii::getLogger()->flush();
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

it('finds products by variant title, product title and SKU', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'search-customer@example.test');
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $found = fn(string $search): array => array_column((new ReflectionMethod($controller, '_productActivityData'))->invoke($controller, 'all', $search, 0, 'waiting', 1)['products'], 'variantId');
    $productTitle = $variant->getOwner()->title;

    expect($found('Test variant'))->toContain((int)$variant->id)
        ->and($found($productTitle))->toBe([(int)$variant->id])
        ->and($found($variant->getSku()))->toBe([(int)$variant->id])
        ->and($found('search-customer'))->toBe([(int)$variant->id])
        ->and($found('nothing matches this'))->toBe([]);
});

it('finds a product once by a title from any site', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();
    $otherSite = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Search Site',
        'handle' => 'searchSite' . bin2hex(random_bytes(4)),
        'language' => $primarySite->language,
        'hasUrls' => false,
        'primary' => false,
        'enabled' => true,
    ]);
    expect($sites->saveSite($otherSite))->toBeTrue();

    try {
        $variant = $this->createVariant(0, null, [$otherSite->id]);
        $this->createSubscription($variant, 'search-sites@example.test');
        Db::update('{{%elements_sites}}', ['title' => 'Zebra Abroad'], ['elementId' => $variant->id, 'siteId' => $otherSite->id], updateTimestamp: false);
        $controller = new DashboardController('dashboard', BackInStock::$plugin);
        $found = fn(string $search): array => array_column((new ReflectionMethod($controller, '_productActivityData'))->invoke($controller, 'all', $search, 0, 'waiting', 1)['products'], 'variantId');

        // The product title is the same on both sites, so each site's row matches it.
        expect($found('Zebra Abroad'))->toBe([(int)$variant->id])
            ->and($found($variant->getOwner()->title))->toBe([(int)$variant->id]);
    } finally {
        // Keeps the in-memory site list in step with the database once the test transaction rolls back.
        $sites->deleteSite($otherSite);
    }
});
