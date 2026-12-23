<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionEvent;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;

use Symfony\Component\Mailer\Transport;

use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

/**
 * Returns the address each email sent by the callback went to, as the mail server sees it.
 */
function recipientsOf(callable $callback): array
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $recipients = [];
    $handler = function(MailEvent $event) use (&$recipients): void {
        $recipients[] = $event->message->getSymfonyEmail()->getTo()[0]->getEncodedAddress();
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        $callback();
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    return $recipients;
}

it('saves an address without the invisible characters in its domain', function(string $email) {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, $email);
    $repeat = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $repeat->setEmail('invisible@example.test');

    expect($subscription->email)->toBe('invisible@example.test')
        ->and(BackInStock::$plugin->getLogs()->saveLog($repeat))->toBeFalse()
        ->and($repeat->getHasOnlyDuplicateError())->toBeTrue()
        ->and(recipientsOf(fn() => BackInStock::$plugin->getService()->sendSubscriptionMessage($subscription, 'back_in_stock_available')))->toBe(['invisible@example.test']);
})->with([
    'a zero-width space at the end' => "invisible@example.test\u{200B}",
    'a zero-width space before other whitespace' => "invisible@example.test\u{200B} \n",
    'a zero-width space in the middle' => "invisible@exam\u{200B}ple.test",
    'a byte order mark after the @' => "invisible@\u{FEFF}example.test",
    'a word joiner' => "invisible@example.test\u{2060}",
    'a soft hyphen' => "invisible@exam\u{AD}ple.test",
    'a zero-width non-joiner' => "invisible@example.test\u{200C}",
    'a zero-width joiner' => "invisible@exam\u{200D}ple.test",
]);

it('leaves every other address as it was entered', function(string $email) {
    $log = new Log();
    $log->setEmail($email);

    expect($log->getEmail())->toBe($email);
})->with([
    'a plain address' => 'person@example.test',
    'an international domain' => 'person@bücher.example',
    'its punycode' => 'person@xn--bcher-kva.example',
    'a combining accent' => "person@bu\u{308}cher.example",
    'a full-width dot' => 'person@bücher。example',
    'a sharp s' => 'person@straße.example',
    'a Persian domain with a zero-width non-joiner' => "person@\u{646}\u{627}\u{645}\u{647}\u{200C}\u{627}\u{6CC}.example",
    'a Hindi domain with a zero-width joiner' => "person@\u{915}\u{94D}\u{200D}\u{937}.example",
    'an invisible character before the @' => "per\u{200B}son@example.test",
    'text direction characters' => "person@\u{202E}example.test",
    'invalid UTF-8' => "person@example\xFF.test",
    'no @' => "person\u{200B}",
    'nothing' => '',
]);

it('still refuses an invisible character before the @', function() {
    $log = new Log();
    $log->setEmail("invis\u{200B}ible@example.test");

    expect($log->validate(['email']))->toBeFalse();
});

it('cleans an address set by a listener', function() {
    $handler = function(SubscriptionEvent $event): void {
        $event->subscription->email = "listener@example.test\u{200B}";
    };
    Event::on(Subscriptions::class, Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);

    try {
        $subscription = $this->createSubscription($this->createVariant(), 'original@example.test');
    } finally {
        Event::off(Subscriptions::class, Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);
    }

    expect($subscription->email)->toBe('listener@example.test')
        ->and($subscription->recipientKey)->toBe(SubscriptionModel::createRecipientKey('listener@example.test'));
});

it('emails a request that was saved with an invisible character', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'stored@example.test');
    Db::update(Subscription::tableName(), ['email' => "stored@example.test\u{200B}"], ['id' => $subscription->id]);

    // The customer tries again with the right address, which still counts as the same request.
    $repeat = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $repeat->setEmail('stored@example.test');

    expect(BackInStock::$plugin->getLogs()->saveLog($repeat))->toBeFalse()
        ->and($repeat->getHasOnlyDuplicateError())->toBeTrue();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempt = DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $subscription->id]);
    $recipients = recipientsOf(function() use ($attempt, $subscription): void {
        BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id);
        // The deprecated method sends from the same record.
        BackInStock::$plugin->getService()->sendMail(LogRecord::findOne($subscription->id), 'Back in stock');
    });
    $attempt->refresh();

    expect($recipients)->toBe(['stored@example.test', 'stored@example.test'])
        ->and($attempt->status)->toBe('sent')
        ->and(Subscription::findOne($subscription->id)->state)->toBe(SubscriptionModel::STATE_NOTIFIED);
});
