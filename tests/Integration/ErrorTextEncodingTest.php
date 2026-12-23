<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Service;

use craft\helpers\Db;
use craft\mail\Mailer;
use craft\mail\Message;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Exception\TransportException;
use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

// "refusée" in Latin-1, which isn't valid UTF-8.
const LATIN1_ERROR = "Adresse refus\xe9e par le serveur";

function createDueAttempt(Variant $variant, Subscription $subscription): DeliveryAttempt
{
    BackInStock::$plugin->getSettings()->maximumAttempts = 3;
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $now = Db::prepareDateForDb(new DateTime());
    $run = new RestockRun([
        'variantId' => $variant->id,
        'storeId' => $variant->storeId,
        'status' => RestockRunModel::STATUS_COMPLETED,
        'availabilityKey' => RestockRunModel::createAvailabilityKey($variant->id, $variant->storeId),
        'notificationPolicy' => Settings::NOTIFICATION_POLICY_ALL,
        'openedAt' => $now,
        'lastEvaluatedAt' => $now,
    ]);
    $run->save(false);
    $attempt = new DeliveryAttempt([
        'runId' => $run->id,
        'subscriptionId' => $subscription->id,
        'attemptNumber' => 1,
        'status' => DeliveryAttemptModel::STATUS_PENDING,
        'dueAt' => $now,
    ]);
    $attempt->save(false);

    return $attempt;
}

function withMailer(Mailer $mailer, callable $callback): void
{
    $originalMailer = Craft::$app->getMailer();
    Craft::$app->set('mailer', $mailer);

    try {
        $callback();
    } finally {
        Craft::$app->set('mailer', $originalMailer);
    }
}

// PHP 8.3 and later clean the text in mb_substr(), so the first three only fail without the fix on PHP 8.2.
it('records a listener’s error that isn’t valid UTF-8 and still retries the send', function() {
    $variant = $this->createVariant();
    $attempt = createDueAttempt($variant, $this->createSubscription($variant, 'latin1-listener@example.test'));
    $listener = function(SubscriptionMessageEvent $event): void {
        throw new RuntimeException(LATIN1_ERROR);
    };
    Event::on(Service::class, Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $listener);

    try {
        BackInStock::$plugin->getDelivery()->deliver($attempt->id);
    } finally {
        Event::off(Service::class, Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $listener);
    }

    $attempt->refresh();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorCode)->toBe('render-failed')
        ->and($attempt->errorMessage)->toBe('Adresse refus?e par le serveur')
        ->and(DeliveryAttempt::find()->where(['runId' => $attempt->runId, 'attemptNumber' => 2])->exists())->toBeTrue();
});

it('records a mailer exception that isn’t valid UTF-8 as unconfirmed', function() {
    $variant = $this->createVariant();
    $attempt = createDueAttempt($variant, $this->createSubscription($variant, 'latin1-mailer@example.test'));

    withMailer(new class extends Mailer {
        public $messageClass = Message::class;

        public function send($message): bool
        {
            throw new RuntimeException(str_repeat(LATIN1_ERROR, 50));
        }
    }, fn() => BackInStock::$plugin->getDelivery()->deliver($attempt->id));

    $attempt->refresh();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($attempt->errorCode)->toBe('mailer-exception')
        ->and($attempt->errorMessage)->toStartWith('Adresse refus?e par le serveur')
        ->and(mb_strlen($attempt->errorMessage))->toBe(1024);
});

it('records the error a mailer leaves on the message when it isn’t valid UTF-8', function() {
    $variant = $this->createVariant();
    $attempt = createDueAttempt($variant, $this->createSubscription($variant, 'latin1-message@example.test'));

    withMailer(new class extends Mailer {
        public $messageClass = Message::class;

        public function send($message): bool
        {
            $message->error = new TransportException(LATIN1_ERROR);

            return false;
        }
    }, fn() => BackInStock::$plugin->getDelivery()->deliver($attempt->id));

    expect($attempt->refresh())->toBeTrue()
        ->and($attempt->errorMessage)->toBe('Adresse refus?e par le serveur');
});

// Craft saves this exception's message on the failed job. Nothing shortened it here, so this fails without the fix on
// every PHP version.
it('fails a confirmation job with an error the queue can save', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'latin1-confirmation@example.test');
    $job = new SendSubscriptionMessage(['subscriptionId' => $subscription->id, 'messageKey' => 'back_in_stock_confirmation']);
    $error = null;
    $mailer = new class extends Mailer {
        public $messageClass = Message::class;
    };
    $mailer->from = ['shop@example.test' => 'Shop'];
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, function(MailEvent $event): void {
        $event->message->error = new TransportException(LATIN1_ERROR);
        $event->isValid = false;
    });

    withMailer($mailer, function() use ($job, &$error) {
        try {
            $job->execute(Craft::$app->getQueue());
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    });

    expect($error)->toContain('Adresse refus?e par le serveur')
        ->and(mb_check_encoding($error, 'UTF-8'))->toBeTrue();
});
