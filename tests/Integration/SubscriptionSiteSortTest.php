<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;

use craft\commerce\elements\Variant;
use craft\elements\User;
use craft\models\Site;
use craft\web\Request;
use craft\web\Response;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Loads one page of a variant's Subscriptions table, sorted by site, as an admin control panel request.
 */
function subscriptionsBySite(int $variantId, string $direction, int $page, int $pageSize): array
{
    $user = Craft::$app->getUser();
    $identity = $user->getIdentity();
    // Only the controller gets the web request, because Craft's site list needs a real session once the app has one.
    $request = Craft::createObject(['class' => Request::class, 'isCpRequest' => true]);
    $request->setQueryParams([
        'page' => (string)$page,
        'per_page' => (string)$pageSize,
        'sort' => [['sortField' => 'site', 'direction' => $direction]],
    ]);
    $request->getHeaders()->set('Accept', 'application/json');

    try {
        $user->setIdentity(User::find()->admin()->status(null)->one());
        $controller = new DashboardController('dashboard', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]);

        return $controller->actionSubscriptionTable($variantId)->data;
    } finally {
        $user->setIdentity($identity);
    }
}

it('sorts a variant’s subscriptions by the site names shown, across pages', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();
    $newSites = [];
    $_SERVER['BIS_TEST_SITE_NAME'] = 'mango';

    try {
        // In ID order these are Zebra, mango, Éire. By the stored names they're mango, Éire, Zebra, because `$` sorts
        // before letters. By the names shown they're Éire, mango, Zebra.
        foreach (['Zebra', '$BIS_TEST_SITE_NAME', 'Éire'] as $name) {
            $site = new Site([
                'groupId' => $primarySite->groupId,
                'name' => $name,
                'handle' => 'sortSite' . bin2hex(random_bytes(4)),
                'language' => $primarySite->language,
                'hasUrls' => false,
                'primary' => false,
                'enabled' => true,
            ]);
            expect($sites->saveSite($site))->toBeTrue();
            $newSites[] = $site;
        }

        // Craft checks once per process whether there's more than one site, and element queries ignore their site if there
        // isn't. An earlier test may have made that check before these sites existed.
        Craft::$app->getIsMultiSite(true, true);

        $variant = $this->createVariant(0, null, array_map(fn(Site $site) => $site->id, $newSites));
        $rowsBySite = [];

        // Two requests on each site, taking turns, so no site's requests have consecutive IDs.
        foreach (['first', 'second'] as $customer) {
            foreach ($newSites as $site) {
                $siteVariant = Variant::find()->id($variant->id)->siteId($site->id)->status(null)->one();
                $subscription = $this->createSubscription($siteVariant, "$customer-{$site->id}@example.test");
                expect((int)$subscription->siteId)->toBe($site->id);
                $rowsBySite[$site->getName()][] = [$site->getName(), (int)$subscription->id];
            }
        }

        ['Zebra' => $zebra, 'mango' => $mango, 'Éire' => $eire] = $rowsBySite;
        $rows = fn(string $direction, int $page): array => array_map(
            fn(array $row) => [$row['site'], (int)$row['id']],
            subscriptionsBySite((int)$variant->id, $direction, $page, 3)['data'],
        );

        // Requests on the same site stay in ID order in both directions.
        expect($rows('asc', 1))->toBe([...$eire, $mango[0]])
            ->and($rows('asc', 2))->toBe([$mango[1], ...$zebra])
            ->and($rows('desc', 1))->toBe([...$zebra, $mango[0]])
            ->and($rows('desc', 2))->toBe([$mango[1], ...$eire]);
    } finally {
        // Keeps the in-memory site list in step with the database once the test transaction rolls back.
        foreach ($newSites as $site) {
            $sites->deleteSite($site);
        }

        unset($_SERVER['BIS_TEST_SITE_NAME']);
    }
});
