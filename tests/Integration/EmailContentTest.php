<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Settings;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('uses the default subject when a custom template’s subject is cleared', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->emailSubject = '  ';
    $settings->confirmationEmailSubject = '';

    expect($settings->getEmailSubject())->toBe(Settings::DEFAULT_EMAIL_SUBJECT)
        ->and($settings->getConfirmationEmailSubject())->toBe(Settings::DEFAULT_CONFIRMATION_EMAIL_SUBJECT);

    $settings->emailSubject = 'Custom {{ variant.title }}';
    $settings->confirmationEmailSubject = 'Joined {{ variant.title }}';

    expect($settings->getEmailSubject())->toBe('Custom {{ variant.title }}')
        ->and($settings->getConfirmationEmailSubject())->toBe('Joined {{ variant.title }}');
});

it('leaves out the View product link when the product has no URL', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'no-url@example.test');
    $message = collect(Craft::$app->getSystemMessages()->getAllMessages())->firstWhere('key', 'back_in_stock_available');
    $view = Craft::$app->getView();

    expect($variant->getUrl())->toBeNull();

    $body = $view->renderString($message->body, ['variant' => $variant, 'cancelUrl' => 'https://example.test/cancel']);

    expect($body)->not->toContain('View product')
        ->and($body)->toContain('[Cancel this notification](https://example.test/cancel)');

    foreach (['notification', 'confirmation'] as $template) {
        $html = $view->renderTemplate('craft-commerce-back-in-stock/emails/' . $template, ['variant' => $variant, 'subscription' => $subscription, 'subject' => 'Back in stock', 'cancelUrl' => 'https://example.test/cancel'], 'cp');

        expect($html)->not->toContain('View Product')
            ->and($html)->toContain((string)$variant->title);
    }

    $withUrl = $view->renderString($message->body, ['variant' => new class ($variant) {
        public function __construct(private $variant)
        {
        }
        public function __get($name)
        {
            return $name === 'url' ? 'https://example.test/product' : $this->variant->$name;
        }
        public function __isset($name)
        {
            return true;
        }
    }, 'cancelUrl' => 'https://example.test/cancel']);

    expect($withUrl)->toContain('[View product](https://example.test/product)');
});
