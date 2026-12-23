<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;

use craft\elements\User;
use craft\helpers\Db;
use craft\web\Request;
use craft\web\Response;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Returns the only row of each control panel table that shows a date, for an admin with the given formatting locale and a
 * site in Perth, which is UTC+8 all year.
 */
function datedTableRows(int $variantId, string $sku, string $localeId): array
{
    $app = Craft::$app;
    $user = $app->getUser();
    $identity = $user->getIdentity();
    $timeZone = $app->getTimeZone();
    $originals = [];

    foreach (['formattingLocale', 'formatter'] as $id) {
        $originals[$id] = $app->has($id, true) ? $app->get($id) : $app->getComponents()[$id];
    }

    // Only the controller gets the web request, because the console app has no session to read a user's preference from.
    $rows = function(string $action, array $params, array $arguments): array {
        $request = Craft::createObject(['class' => Request::class, 'isCpRequest' => true]);
        $request->setQueryParams($params);
        $request->getHeaders()->set('Accept', 'application/json');
        $controller = new DashboardController('dashboard', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]);

        return $controller->$action(...$arguments)->data['data'];
    };

    try {
        $user->setIdentity(User::find()->admin()->status(null)->one());
        $app->setTimeZone('Australia/Perth');
        $app->setComponents([
            'formattingLocale' => fn() => Craft::$app->getI18n()->getLocaleById($localeId),
            'formatter' => fn() => Craft::$app->getFormattingLocale()->getFormatter(),
        ]);

        return [
            'products' => $rows('actionProductTable', ['search' => $sku], []),
            'subscriptions' => $rows('actionSubscriptionTable', [], [$variantId]),
            'activity' => $rows('actionActivityTable', [], [$variantId]),
        ];
    } finally {
        $app->setComponents($originals);
        $app->setTimeZone($timeZone);
        $user->setIdentity($identity);
    }
}

it('formats the dates in control panel tables for the user’s locale and the system time zone', function(string $localeId, string $expected) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'table-dates@example.test');
    Db::update('{{%backinstock_records}}', ['dateCreated' => '2026-12-21 08:04:00'], ['id' => $subscription->id], updateTimestamp: false);

    $rows = datedTableRows((int)$variant->id, $variant->getSku(), $localeId);
    // Some versions of ICU put a narrow no-break space before AM and PM, or a thin space between the date and time.
    $dates = fn(string $table, string $column): array => str_replace(["\u{202F}", "\u{2009}"], ' ', array_column($rows[$table], $column));

    expect($dates('products', 'latestRequest'))->toBe([$expected])
        ->and($dates('subscriptions', 'subscribed'))->toBe([$expected])
        ->and($dates('activity', 'when'))->toBe([$expected]);
})->with([
    'Traditional Chinese, with a period of the day' => ['zh-Hant-TW', '2026/12/21 下午4:04'],
    'Korean, 12-hour' => ['ko', '2026. 12. 21. 오후 4:04'],
    'German, 24-hour' => ['de', '21.12.2026, 16:04'],
    'US English, 12-hour' => ['en-US', '12/21/2026, 4:04 PM'],
]);
