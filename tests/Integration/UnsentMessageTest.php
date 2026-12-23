<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\helpers\App;
use craft\mail\Mailer;
use craft\mail\Message;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;
use yii\base\Event;
use yii\mail\BaseMailer;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->fromEmail = null;
    $settings->fromName = null;
    $settings->maximumAttempts = 3;
    $this->originalMailer = Craft::$app->getMailer();

    // The mailer Craft builds from its email settings, without a real mail server.
    $this->useMailer = function(array $mailSettings = []): Mailer {
        $settings = App::mailSettings();
        $settings->setAttributes($mailSettings + ['fromEmail' => 'shop@example.test', 'fromName' => 'Shop'], false);
        $mailer = Craft::createObject(App::mailerConfig($settings));
        $mailer->setTransport(Transport::fromDsn('null://null'));
        Craft::$app->set('mailer', $mailer);

        return $mailer;
    };

    // Restocks a variant with one waiting customer, sends their email and returns its attempt.
    $this->deliver = function(): DeliveryAttempt {
        $variant = $this->createVariant();
        $this->createSubscription($variant, "unsent-$variant->id@example.test");
        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
        $attempt = DeliveryAttempt::findOne(['runId' => $run->id]);
        BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id);
        $attempt->refresh();

        return $attempt;
    };

    $this->hasRetry = fn(DeliveryAttempt $attempt): bool => DeliveryAttempt::find()->where(['runId' => $attempt->runId, 'attemptNumber' => 2])->exists();
});

afterEach(function() {
    Craft::$app->set('mailer', $this->originalMailer);
});

it('fails and retries an email Craft can’t address because its own sender has no value', function(Closure $mailSettings, ?string $fromName, ?string $template) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->fromName = $fromName;
    $settings->emailTemplate = $template;
    ($this->useMailer)($mailSettings());
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorMessage)->toContain('does not comply with addr-spec')
        ->and(($this->hasRetry)($attempt))->toBeTrue();

    // Correcting the sender lets the retry through.
    ($this->useMailer)();
    $retry = DeliveryAttempt::findOne(['runId' => $attempt->runId, 'attemptNumber' => 2]);
    BackInStock::$plugin->getDelivery()->deliver((int)$retry->id);
    $retry->refresh();

    expect($retry->status)->toBe(DeliveryAttemptModel::STATUS_SENT);
})->with([
    'System Message' => [fn() => ['fromEmail' => '$BIS_TEST_UNSET_SENDER'], null, null],
    'email template' => [fn() => ['fromEmail' => '$BIS_TEST_UNSET_SENDER'], null, 'craft-commerce-back-in-stock/emails/notification'],
    'Site Override' => [fn() => ['siteOverrides' => [Craft::$app->getSites()->getPrimarySite()->uid => ['fromEmail' => '$BIS_TEST_UNSET_SENDER']]], null, null],
    'Site Override with the plugin’s From Name set' => [fn() => ['siteOverrides' => [Craft::$app->getSites()->getPrimarySite()->uid => ['fromEmail' => '$BIS_TEST_UNSET_SENDER']]], 'Plugin Sender', null],
]);

it('offers an email that never reached the mail server for a manual retry', function() {
    BackInStock::$plugin->getSettings()->maximumAttempts = 1;
    ($this->useMailer)(['fromEmail' => '$BIS_TEST_UNSET_SENDER']);
    $attempt = ($this->deliver)();

    expect(BackInStock::$plugin->getDelivery()->getRetryableAttemptCount(RestockRun::findOne($attempt->runId)))->toBe(1);
});

it('fails and retries an email whose listener throws before the mail server is used', function(string $class) {
    $mailer = ($this->useMailer)();
    $listener = function(): void {
        throw new RuntimeException('Listener failed');
    };
    $class ? Event::on($class, BaseMailer::EVENT_BEFORE_SEND, $listener) : $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $listener);

    try {
        $attempt = ($this->deliver)();
    } finally {
        $class && Event::off($class, BaseMailer::EVENT_BEFORE_SEND, $listener);
    }

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorMessage)->toBe('Listener failed')
        ->and(($this->hasRetry)($attempt))->toBeTrue();
})->with(['on the mailer' => '', 'on the mailer class' => Mailer::class]);

it('leaves an email unconfirmed when the mail server may already have it', function(Closure $prepare) {
    $prepare($this->useMailer);
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($attempt->errorCode)->toBe('mailer-exception')
        ->and($attempt->errorMessage)->toBe('Too late to tell')
        ->and(($this->hasRetry)($attempt))->toBeFalse();
})->with([
    'a listener throws after the send' => [function(Closure $useMailer): void {
        $useMailer()->on(BaseMailer::EVENT_AFTER_SEND, fn() => throw new RuntimeException('Too late to tell'));
    }],
    'a listener’s own email throws after the send' => [function(Closure $useMailer): void {
        $mailer = $useMailer();
        $mailer->on(BaseMailer::EVENT_AFTER_SEND, function() use ($mailer): void {
            $mailer->on(BaseMailer::EVENT_BEFORE_SEND, fn() => throw new RuntimeException('Too late to tell'));
            $mailer->compose()->setTo('staff@example.test')->setSubject('Copy')->setTextBody('Copy')->send($mailer);
        });
    }],
    'the send itself throws' => [function(): void {
        $mailer = new class extends Mailer {
            public $messageClass = Message::class;

            protected function sendMessage($message): bool
            {
                throw new RuntimeException('Too late to tell');
            }
        };
        $mailer->from = ['shop@example.test' => 'Shop'];
        Craft::$app->set('mailer', $mailer);
    }],
    'the site’s own mailer throws' => [function(): void {
        Craft::$app->set('mailer', new class extends Mailer {
            public $messageClass = Message::class;

            public function send($message): bool
            {
                throw new RuntimeException('Too late to tell');
            }
        });
    }],
]);

it('fails the queue job for a confirmation email Craft can’t address', function() {
    $subscription = $this->createSubscription($this->createVariant(), 'unsent-confirmation@example.test');
    ($this->useMailer)(['fromEmail' => '$BIS_TEST_UNSET_SENDER']);
    $job = new SendSubscriptionMessage(['subscriptionId' => (int)$subscription->id, 'messageKey' => 'back_in_stock_confirmation']);

    expect(fn() => $job->execute(Craft::$app->getQueue()))->toThrow(yii\base\Exception::class, 'does not comply with addr-spec');
});
