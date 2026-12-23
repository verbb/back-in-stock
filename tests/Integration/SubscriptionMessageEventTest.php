<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\services\Service;

use craft\mail\Mailer;
use craft\mail\Message;

use Symfony\Component\Mailer\Transport;

use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function captureSubscriptionMessage(callable $listener, callable $send): Message
{
    $captured = null;
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $capture = function(MailEvent $event) use (&$captured): void {
        $captured = $event->message;
        $event->isValid = false;
    };
    Event::on(Service::class, Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $listener);
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $capture);

    try {
        $send();
    } finally {
        Event::off(Service::class, Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $listener);
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $capture);
    }

    expect($captured)->toBeInstanceOf(Message::class);

    return $captured;
}

it('renders System Messages after the before-send event, using its variables but not its subject or body', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'system-message@example.test');

    $message = captureSubscriptionMessage(function(SubscriptionMessageEvent $event): void {
        $event->message->setSubject('Listener subject');
        $event->message->setReplyTo('support@example.test');
        $event->message->variables = ['variant' => ['title' => 'Listener title']] + $event->message->variables;
    }, fn() => BackInStock::$plugin->getService()->sendSubscriptionMessage($subscription, 'back_in_stock_confirmation'));

    expect($message->getSubject())->toBe('You’re on the list for Listener title')
        ->and($message->getSymfonyEmail()->getTextBody())->toStartWith('Thanks for your interest in Listener title.')
        ->and($message->getSymfonyEmail()->getHtmlBody())->toContain('Thanks for your interest in Listener title.')
        ->and(json_encode($message->getReplyTo()))->toContain('support@example.test');
});

it('uses the variant a listener puts in a System Message’s variables, however it does it', function(string $event, callable $listener) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $subscription = $this->createSubscription($this->createVariant(), 'listener-variant@example.test');
    $mailer = Craft::$app->getMailer();
    $isBeforePrep = $event === Mailer::EVENT_BEFORE_PREP;

    if ($isBeforePrep) {
        $mailer->on($event, $listener);
    }

    try {
        $message = captureSubscriptionMessage(
            $isBeforePrep ? fn() => null : $listener,
            fn() => BackInStock::$plugin->getService()->sendSubscriptionMessage($subscription, 'back_in_stock_confirmation'),
        );
    } finally {
        $mailer->off($event, $listener);
    }

    $email = $message->getSymfonyEmail();
    preg_match('/<p>.*?<\/p>/s', $email->getHtmlBody(), $paragraph);

    expect($email->getSubject())->toBe('You’re on the list for Poster 50*70*2')
        ->and($email->getTextBody())->toStartWith('Thanks for your interest in Poster 50*70*2.')
        ->and(html_entity_decode($paragraph[0]))->toStartWith('<p>Thanks for your interest in Poster 50*70*2.');
})->with([
    'a changed copy' => [Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, function(SubscriptionMessageEvent $event): void {
        $variant = clone $event->variant;
        $variant->title = 'Poster 50*70*2';
        $event->message->variables['variant'] = $variant;
    }],
    'all variables replaced' => [Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, function(SubscriptionMessageEvent $event): void {
        $event->message->variables = ['variant' => ['title' => 'Poster 50*70*2'], 'cancelUrl' => 'https://example.test/cancel'];
    }],
    'Craft’s own mailer event' => [Mailer::EVENT_BEFORE_PREP, function(MailEvent $event): void {
        $event->message->variables['variant'] = ['title' => 'Poster 50*70*2'];
    }],
]);

it('keeps a subject set by the before-send event for custom email templates', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'custom-template@example.test');

    $message = captureSubscriptionMessage(function(SubscriptionMessageEvent $event): void {
        $event->message->setSubject('Listener subject');
    }, fn() => BackInStock::$plugin->getService()->sendSubscriptionMessage(
        $subscription,
        'back_in_stock_confirmation',
        'craft-commerce-back-in-stock/emails/confirmation',
        'Template subject',
    ));

    expect($message->getSubject())->toBe('Listener subject');
});
