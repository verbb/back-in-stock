<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Log;
use verbb\backinstock\records\Subscription;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('accepts the empty options a template gets from json_encode', function(string $options) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $log = new Log([
        'variantId' => $variant->id,
        'siteId' => $variant->siteId,
        'locale' => Craft::$app->language,
    ]);
    $log->setEmail('empty-options@example.test');
    $log->setOptionsFromRequest($options);

    expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeTrue()
        ->and($log->getErrors())->toBe([])
        ->and($log->options)->toBe([])
        ->and(Subscription::find()->where(['variantId' => $variant->id, 'email' => 'empty-options@example.test'])->exists())->toBeTrue();
})->with([
    'an empty hash' => '[]',
    'an empty hash with surrounding whitespace' => " [] \n",
    'a null value' => 'null',
]);

it('still rejects options that aren’t a JSON object', function(mixed $options) {
    $log = new Log();
    $log->setOptionsFromRequest($options);

    expect($log->validate(['options']))->toBeFalse()
        ->and($log->getErrors('options'))->toBe(['Options must be a valid JSON object no larger than 8 KB.']);
})->with([
    'a non-empty list' => '["list"]',
    'a scalar' => '"text"',
    'a number' => '42',
    'an empty string literal' => '""',
    'invalid JSON' => 'not-json',
    'a structured request value' => [['structured' => 'request']],
]);
