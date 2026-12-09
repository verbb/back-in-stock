<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\records\Subscription;

use craft\helpers\App;

use Symfony\Component\Mailer\Transport;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Sends with a Site Override on the subscriber's site and returns the From header each message left with.
 */
function sendersWithSiteOverride(callable $callback): array
{
    $mailer = Craft::$app->getMailer();
    $site = Craft::$app->getSites()->getPrimarySite();
    $originalOverrides = $mailer->siteOverrides;
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $mailer->siteOverrides = [$site->uid => ['fromEmail' => 'site@example.test', 'fromName' => 'Site Sender']];
    $senders = [];
    $handler = function(MailEvent $event) use (&$senders): void {
        $senders[] = $event->message->getFrom();
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        $callback();
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
        $mailer->siteOverrides = $originalOverrides;
    }

    return $senders;
}

function sendEveryMessageType(Subscription $subscription): void
{
    $service = BackInStock::$plugin->getService();

    expect($service->sendSubscriptionMessage($subscription, 'back_in_stock_available')['status'])->toBe('sent')
        ->and($service->sendSubscriptionMessage($subscription, 'back_in_stock_available', 'craft-commerce-back-in-stock/emails/notification', 'Back in stock')['status'])->toBe('sent')
        ->and($service->sendMail(LogRecord::findOne($subscription->id), 'Back in stock', 'craft-commerce-back-in-stock/emails/notification'))->toBeTrue();
}

it('uses Craft’s Site Override sender when the plugin has no sender of its own', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->fromEmail = null;
    $settings->fromName = null;
    $subscription = $this->createSubscription($this->createVariant(), 'site-sender@example.test');

    $senders = sendersWithSiteOverride(fn() => sendEveryMessageType($subscription));

    expect($senders)->toBe(array_fill(0, 3, ['site@example.test' => 'Site Sender']));
});

it('keeps a configured plugin sender ahead of Craft’s Site Override', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->fromEmail = 'plugin@example.test';
    $settings->fromName = 'Plugin Sender';
    $subscription = $this->createSubscription($this->createVariant(), 'plugin-sender@example.test');

    $senders = sendersWithSiteOverride(fn() => sendEveryMessageType($subscription));

    expect($senders)->toBe(array_fill(0, 3, ['plugin@example.test' => 'Plugin Sender']));
});

it('fills in a partial plugin sender from the subscriber’s site', function(?string $fromEmail, ?string $fromName, array $expected) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->fromEmail = $fromEmail;
    $settings->fromName = $fromName;
    $subscription = $this->createSubscription($this->createVariant(), 'partial-sender@example.test');

    $senders = sendersWithSiteOverride(fn() => sendEveryMessageType($subscription));

    expect($senders)->toBe(array_fill(0, 3, $expected));
})->with([
    'address only' => ['plugin@example.test', null, ['plugin@example.test' => 'Site Sender']],
    'name only' => [null, 'Plugin Sender', ['site@example.test' => 'Plugin Sender']],
]);

it('keeps Craft’s global sender when the subscriber’s site has no override', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->fromEmail = null;
    $settings->fromName = null;
    $subscription = $this->createSubscription($this->createVariant(), 'global-sender@example.test');
    $mailSettings = App::mailSettings();
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $senders = [];
    $handler = function(MailEvent $event) use (&$senders): void {
        $senders[] = $event->message->getFrom();
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        sendEveryMessageType($subscription);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    expect($senders)->toBe(array_fill(0, 3, [App::parseEnv($mailSettings->fromEmail) => App::parseEnv($mailSettings->fromName)]));
});
