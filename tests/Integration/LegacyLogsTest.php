<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Log;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('returns subscriptions as legacy Log models from the deprecated Logs service', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'legacy-logs@example.test');

    $logs = array_values(array_filter(
        BackInStock::$plugin->getLogs()->getAllLogs(),
        fn(Log $log) => (int)$log->id === (int)$subscription->id,
    ));

    expect($logs)->toHaveCount(1)
        ->and($logs[0]->getEmail())->toBe('legacy-logs@example.test')
        ->and($logs[0]->variantId)->toBe((int)$variant->id)
        ->and($logs[0]->siteId)->toBe((int)$variant->siteId)
        ->and($logs[0]->isNotified)->toBeFalse();
});
