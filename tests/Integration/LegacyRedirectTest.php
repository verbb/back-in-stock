<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;

use craft\commerce\Plugin as Commerce;
use craft\elements\User;
use craft\web\Request;
use craft\web\Response;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Runs a legacy CP redirect action as an admin web request whose query holds Craft's path param, as Apache's
 * `RewriteRule (.+) index.php?p=$1 [QSA,L]` passes it, with the script name omitted from URLs. Returns the
 * redirect target's path and query params.
 */
function legacyRedirectTarget(string $path, array $params, callable $action): array
{
    $app = Craft::$app;
    $generalConfig = $app->getConfig()->getGeneral();
    $omitScriptNameInUrls = $generalConfig->omitScriptNameInUrls;
    $consoleRequest = $app->getRequest();
    $user = $app->getUser();
    $identity = $user->getIdentity();
    $request = Craft::createObject(['class' => Request::class, 'isCpRequest' => true]);
    $request->setQueryParams(['p' => $path] + $params);

    try {
        $generalConfig->omitScriptNameInUrls = true;
        $app->set('request', $request);
        $user->setIdentity(User::find()->admin()->status(null)->one());
        $controller = new DashboardController('dashboard', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]);
        $location = (string)$action($controller)->getHeaders()->get('location');
    } finally {
        $generalConfig->omitScriptNameInUrls = $omitScriptNameInUrls;
        $app->set('request', $consoleRequest);
        $user->setIdentity($identity);
    }

    parse_str((string)parse_url($location, PHP_URL_QUERY), $query);

    return [parse_url($location, PHP_URL_PATH), $query];
}

it('keeps only the user’s own query params when redirecting legacy control panel URLs', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->batchDelay = 0;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'legacy-redirect@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $detailPath = "/admin/back-in-stock/products/{$variant->id}/activity/{$run->id}";

    // A target that still carries `p` routes back to the legacy action, so the browser loops.
    expect(legacyRedirectTarget('admin/back-in-stock/overview', ['attention' => '1'], fn(DashboardController $controller) => $controller->actionOverviewRedirect()))
        ->toBe(['/admin/back-in-stock', ['attention' => '1']])
        ->and(legacyRedirectTarget("admin/back-in-stock/notifications/activity/{$run->id}", ['type' => 'notification'], fn(DashboardController $controller) => $controller->actionNotificationDetail((int)$run->id)))
        ->toBe([$detailPath, ['type' => 'notification']])
        ->and(legacyRedirectTarget("admin/back-in-stock/history/{$run->id}", [], fn(DashboardController $controller) => $controller->actionHistoryDetail((int)$run->id)))
        ->toBe([$detailPath, []]);
});
