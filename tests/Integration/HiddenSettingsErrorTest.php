<?php

use verbb\backinstock\models\Settings;

use craft\web\View;

use Symfony\Component\DomCrawler\Crawler;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function settingsPane(string $pane, array $values): Crawler
{
    $settings = new Settings($values);
    $settings->validate();

    return new Crawler(Craft::$app->getView()->renderTemplate("craft-commerce-back-in-stock/settings/_panes/$pane", ['settings' => $settings], View::TEMPLATE_MODE_CP));
}

it('shows verification fields that stop the page saving while verification is off', function(array $values, string $message) {
    $pane = settingsPane('subscriptions', ['requireVerification' => false] + $values);
    $group = $pane->filter('.verification-settings');

    expect($group->attr('class'))->not->toContain('hidden')
        ->and($group->filter('ul.errors')->text())->toContain($message)
        // Craft's switch hides its target as soon as the page loads, so it can't have one here.
        ->and($pane->filter('#requireVerification')->attr('data-target'))->toBeNull();
})->with([
    'Verification Link Expiry' => [['verificationWindow' => 0], 'Verification Window must be no less than 1.'],
    'Unverified Request Expiry' => [['pendingExpiry' => 0], 'Pending Expiry must be no less than 1.'],
]);

it('shows Subscribers per Available Unit when it stops the page saving under another policy', function() {
    $group = settingsPane('delivery', ['notificationPolicy' => Settings::NOTIFICATION_POLICY_ALL, 'subscribersPerUnit' => 0])->filter('#notification-policy-stockMatched');

    expect($group->attr('class'))->not->toContain('hidden')
        ->and($group->filter('ul.errors')->text())->toContain('Subscribers Per Unit must be no less than 1.');
});

it('still hides settings that don’t apply when they’re valid', function() {
    $pane = settingsPane('subscriptions', ['requireVerification' => false]);

    expect($pane->filter('.verification-settings')->attr('class'))->toContain('hidden')
        ->and($pane->filter('#requireVerification')->attr('data-target'))->toBe('.verification-settings')
        ->and(settingsPane('delivery', ['notificationPolicy' => Settings::NOTIFICATION_POLICY_ALL])->filter('#notification-policy-stockMatched')->attr('class'))->toContain('hidden');
});
