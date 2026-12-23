<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;

use craft\commerce\elements\Variant;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Loads every page of the Products table, as an admin control panel request, and returns the titles it shows.
 */
function productTitles(string $sortField, string $direction, int $pageSize = 100): array
{
    $user = Craft::$app->getUser();
    $identity = $user->getIdentity();
    $titles = [];

    try {
        $user->setIdentity(User::find()->admin()->status(null)->one());

        for ($page = 1, $pageCount = 1; $page <= $pageCount; $page++) {
            $request = Craft::createObject(['class' => Request::class, 'isCpRequest' => true]);
            $request->setQueryParams([
                'page' => (string)$page,
                'per_page' => (string)$pageSize,
                'sort' => [['sortField' => $sortField, 'direction' => $direction]],
            ]);
            $request->getHeaders()->set('Accept', 'application/json');
            $data = (new DashboardController('dashboard', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]))->actionProductTable()->data;
            $pageCount = $data['pagination']['last_page'];
            array_push($titles, ...array_column($data['data'], 'title'));
        }
    } finally {
        $user->setIdentity($identity);
    }

    return $titles;
}

/**
 * Puts a variant and its product on the given sites only, with their titles there. Craft shows the first of them when a
 * variant isn't on the current or primary site.
 */
function moveToSites(Variant $variant, array $titles): void
{
    // The product's rows go in the opposite order, so its own first site isn't the one the table shows.
    foreach ([[$variant->id, $titles], [$variant->getPrimaryOwnerId(), array_reverse($titles, true)]] as $index => [$elementId, $siteTitles]) {
        $row = (new Query())->from('{{%elements_sites}}')->where(['elementId' => $elementId])->one();
        unset($row['id'], $row['uid'], $row['content']);
        Db::delete('{{%elements_sites}}', ['elementId' => $elementId]);

        foreach ($siteTitles as $siteId => $elementTitles) {
            Db::insert('{{%elements_sites}}', ['siteId' => $siteId, 'title' => $elementTitles[$index ? 0 : 1]] + $row);
        }
    }
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $sites = Craft::$app->getSites();
    $this->primarySiteId = $sites->getPrimarySite()->id;
    $this->sites = [];

    foreach (['US', 'EU'] as $name) {
        $site = new Site([
            'groupId' => $sites->getPrimarySite()->groupId,
            'name' => $name,
            'handle' => "titleSort$name" . bin2hex(random_bytes(4)),
            'language' => $sites->getPrimarySite()->language,
            'hasUrls' => false,
            'primary' => false,
            'enabled' => true,
        ]);
        expect($sites->saveSite($site))->toBeTrue();
        $this->sites[] = $site;
    }

    // Craft remembers whether there's more than one site, and an earlier test may have asked before these existed.
    Craft::$app->getIsMultiSite(true, true);
});

afterEach(function() {
    // Keeps the in-memory site list in step with the database once the test transaction rolls back.
    foreach ($this->sites as $site) {
        Craft::$app->getSites()->deleteSite($site);
    }
});

it('sorts products that aren’t on the primary site by the titles the table shows, across pages', function() {
    [$us, $eu] = array_column($this->sites, 'id');
    $typeId = null;

    // Each has its product and variant titles by site.
    foreach ([
        [$this->primarySiteId => ['Zip Boot', 'Zip Boot'], $us => ['Zip Boot', 'Zip Boot']],
        [$eu => ['Mule', 'Wide']],
        [$us => ['Brogue', 'Brogue']],
        // Its first row is another site's, and it still shows and sorts by the primary site's titles.
        [$us => ['Aardvark', 'Aardvark'], $this->primarySiteId => ['Loafer', 'Loafer']],
        [$this->primarySiteId => ['Apron', 'Apron']],
        [$eu => ['Derby', 'Derby'], $us => ['Aardvark', 'Aardvark']],
        [$eu => ['Mule', 'Narrow']],
    ] as $index => $titles) {
        $variant = $this->createVariant();
        $this->createSubscription($variant, "title-sort-$index@example.test");
        moveToSites($variant, $titles);
        $typeId ??= $variant->getOwner()->typeId;
        Db::update('{{%commerce_products}}', ['typeId' => $typeId], ['id' => $variant->getPrimaryOwnerId()]);
    }

    $sorted = ['Apron', 'Brogue', 'Derby', 'Loafer', 'Mule → Narrow', 'Mule → Wide', 'Zip Boot'];

    expect(productTitles('title', 'asc'))->toBe($sorted)
        ->and(productTitles('title', 'desc'))->toBe(array_reverse($sorted))
        ->and(productTitles('title', 'asc', 3))->toBe($sorted)
        ->and(productTitles('title', 'desc', 3))->toBe(array_reverse($sorted))
        // They all have the same type, which leaves the order to the titles in both directions.
        ->and(productTitles('productType', 'asc', 3))->toBe($sorted)
        ->and(productTitles('productType', 'desc', 3))->toBe($sorted);
});

it('doesn’t sort by a deleted site’s titles', function() {
    [$us, $eu] = array_column($this->sites, 'id');

    foreach ([
        [$us => ['Aardvark', 'Aardvark'], $eu => ['Sandal', 'Sandal']],
        [$eu => ['Clog', 'Clog']],
    ] as $index => $titles) {
        $variant = $this->createVariant();
        $this->createSubscription($variant, "title-sort-deleted-$index@example.test");
        moveToSites($variant, $titles);
    }

    // Craft keeps a deleted site's titles until garbage collection, but doesn't show them.
    expect(Craft::$app->getSites()->deleteSite(array_shift($this->sites)))->toBeTrue()
        ->and(productTitles('title', 'asc'))->toBe(['Clog', 'Sandal'])
        ->and(productTitles('title', 'desc'))->toBe(['Sandal', 'Clog']);
});
