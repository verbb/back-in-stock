<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\helpers\TransportRecorder;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\helpers\App;
use craft\helpers\Db;
use craft\mail\Mailer;
use craft\mail\Message;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\HttpClient\Exception\TransportException as HttpClientException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\AbstractStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Twig\Error\RuntimeError;
use yii\mail\BaseMailer;

uses(verbb\backinstock\tests\Integration\TestCase::class);

const MAIL_ACCEPTED = "250 ok\r\n";
const MAIL_READY = "220 stub ESMTP\r\n" . MAIL_ACCEPTED . MAIL_ACCEPTED . MAIL_ACCEPTED . "354 go ahead\r\n";

/**
 * Plays back a mail server's replies to Symfony's own SMTP transport, one string for each connection. The connection
 * closes once its replies run out, and null refuses it.
 */
class ScriptedMailStream extends AbstractStream
{
    public function __construct(private array $connections)
    {
    }

    public function initialize(): void
    {
        $replies = array_shift($this->connections);

        if ($replies === null) {
            throw new TransportException('Connection could not be established with host "mail.example.test:25".');
        }

        $this->in = fopen('php://memory', 'w+');
        $this->out = fopen('php://memory', 'w+');
        fwrite($this->out, $replies);
        rewind($this->out);
    }

    protected function getReadConnectionDescription(): string
    {
        return 'mail.example.test:25';
    }
}

/**
 * Fails as Symfony's API transports do, with the response's status. A status of 0 times out instead.
 */
class FailingApiTransport implements TransportInterface
{
    public function __construct(private int $statusCode)
    {
    }

    public function __toString(): string
    {
        return 'failing-api';
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $response = $this->statusCode
            ? new MockResponse('', ['http_code' => $this->statusCode])
            : new MockResponse([new HttpClientException('Idle timeout reached')]);
        $response = (new MockHttpClient($response))->request('POST', 'https://api.example.test/send');

        try {
            $response->getContent(false);
        } catch (HttpClientException $e) {
            throw new HttpTransportException('Could not reach the remote server.', $response, 0, $e);
        }

        throw new HttpTransportException("Unable to send an email (code $this->statusCode).", $response);
    }
}

function scriptedTransport(?string ...$connections): SmtpTransport
{
    return new SmtpTransport(new ScriptedMailStream($connections));
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->maximumAttempts = 3;
    $this->originalMailer = Craft::$app->getMailer();

    $this->useTransport = function(TransportInterface $transport): Mailer {
        $mailer = Craft::createObject(array_merge(App::mailerConfig(), ['from' => ['shop@example.test' => 'Shop']]));
        $mailer->setTransport($transport);
        Craft::$app->set('mailer', $mailer);

        return $mailer;
    };

    // Delivers one restock email and returns its attempt.
    $this->deliver = function(): DeliveryAttempt {
        $variant = $this->createVariant();
        $subscription = $this->createSubscription($variant, "send-outcome-$variant->id@example.test");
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
        BackInStock::$plugin->getDelivery()->deliver($attempt->id);
        $attempt->refresh();

        return $attempt;
    };
});

afterEach(function() {
    Craft::$app->set('mailer', $this->originalMailer);
});

function hasRetry(DeliveryAttempt $attempt): bool
{
    return DeliveryAttempt::find()->where(['runId' => $attempt->runId, 'attemptNumber' => 2])->exists();
}

it('fails and retries a send the mail server definitely didn’t accept', function(Closure $transport, string $error) {
    ($this->useTransport)($transport());
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorCode)->toBe('mailer-rejected')
        ->and($attempt->errorMessage)->toContain($error)
        ->and(hasRetry($attempt))->toBeTrue();
})->with([
    'server down' => [fn() => scriptedTransport(null), 'Connection could not be established'],
    'recipient refused' => [fn() => scriptedTransport("220 stub ESMTP\r\n" . MAIL_ACCEPTED . MAIL_ACCEPTED . "550 No such user\r\n"), '550 No such user'],
    'connection lost before the message' => [fn() => scriptedTransport("220 stub ESMTP\r\n" . MAIL_ACCEPTED), 'closed unexpectedly'],
    'refused after the message' => [fn() => scriptedTransport(MAIL_READY . "451 Try again later\r\n"), '451 Try again later'],
    'API refuses the message' => [fn() => new FailingApiTransport(422), 'code 422'],
]);

it('doesn’t retry a send the mail server may have accepted', function(Closure $transport, string $error) {
    ($this->useTransport)($transport());
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($attempt->errorCode)->toBe('mailer-exception')
        ->and($attempt->errorMessage)->toContain($error)
        ->and(hasRetry($attempt))->toBeFalse()
        ->and(BackInStock::$plugin->getDelivery()->getRetryableAttempts(RestockRun::findOne($attempt->runId)))->toBe([]);
})->with([
    'final reply lost' => [fn() => scriptedTransport(MAIL_READY), 'closed unexpectedly'],
    'reconnecting fails once the message is accepted' => [fn() => scriptedTransport(MAIL_READY . MAIL_ACCEPTED . "221 bye\r\n", null)->setRestartThreshold(1), 'Connection could not be established'],
    'server refuses to reconnect once the message is accepted' => [fn() => scriptedTransport(MAIL_READY . MAIL_ACCEPTED . "221 bye\r\n", "421 Too busy\r\n")->setRestartThreshold(1), '421 Too busy'],
    'API has an error of its own' => [fn() => new FailingApiTransport(502), 'code 502'],
    'API times out' => [fn() => new FailingApiTransport(0), 'Could not reach'],
    'all of several transports fail' => [fn() => new FailoverTransport([scriptedTransport(MAIL_READY), scriptedTransport(null)]), 'All transports failed'],
]);

it('fails and retries a send an event listener cancelled', function() {
    $mailer = ($this->useTransport)(Transport::fromDsn('null://null'));
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, function($event): void {
        $event->isValid = false;
    });
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorMessage)->toBe('The mailer did not accept the message.')
        ->and(hasRetry($attempt))->toBeTrue();
});

it('doesn’t retry when the mailer’s transport can’t be read', function() {
    Craft::$app->set('mailer', new class extends Mailer {
        public $messageClass = Message::class;

        public function send($message): bool
        {
            return false;
        }
    });
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($attempt->errorMessage)->toBe('The mailer did not confirm that the message was sent.')
        ->and(hasRetry($attempt))->toBeFalse();
});

it('doesn’t retry a failure its own transport recorder can’t see', function(Closure $prepare) {
    $prepare($this->useTransport);
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($attempt->errorCode)->toBe('mailer-exception')
        ->and(hasRetry($attempt))->toBeFalse();
})->with([
    'a listener sets another transport' => [function(Closure $useTransport): void {
        $mailer = $useTransport(Transport::fromDsn('null://null'));
        $mailer->on(BaseMailer::EVENT_BEFORE_SEND, fn() => $mailer->setTransport(scriptedTransport(MAIL_READY)));
    }],
    'the site’s mailer sends without a transport' => [function(): void {
        $mailer = new class extends Mailer {
            public $messageClass = Message::class;

            protected function sendMessage($message): bool
            {
                return false;
            }
        };
        $mailer->from = ['shop@example.test' => 'Shop'];
        $mailer->setTransport(Transport::fromDsn('null://null'));
        Craft::$app->set('mailer', $mailer);
    }],
    'the site’s mailer tries a backup transport when the first is refused' => [function(): void {
        $mailer = new class extends Mailer {
            public $messageClass = Message::class;

            protected function sendMessage($message): bool
            {
                try {
                    return parent::sendMessage($message);
                } catch (TransportException) {
                    $this->setTransport(scriptedTransport(MAIL_READY));

                    return parent::sendMessage($message);
                }
            }
        };
        $mailer->from = ['shop@example.test' => 'Shop'];
        $mailer->setTransport(scriptedTransport(null));
        Craft::$app->set('mailer', $mailer);
    }],
    'a listener’s own email is refused before it sets another transport' => [function(Closure $useTransport): void {
        $mailer = $useTransport(scriptedTransport(null));
        $hasSentOwn = false;
        $mailer->on(BaseMailer::EVENT_BEFORE_SEND, function() use ($mailer, &$hasSentOwn): void {
            if ($hasSentOwn) {
                return;
            }

            $hasSentOwn = true;
            expect($mailer->compose()->setTo('staff@example.test')->setSubject('Copy')->setTextBody('Copy')->send($mailer))->toBeFalse();
            $mailer->setTransport(scriptedTransport(MAIL_READY));
        });
    }],
]);

it('doesn’t retry when another email fails after the mail server may have accepted this one', function() {
    // The first connection loses its final reply and the second is refused, as when a log target emails the first error.
    $transport = scriptedTransport(MAIL_READY, null);
    Craft::$app->set('mailer', $mailer = new class extends Mailer {
        public $messageClass = Message::class;

        protected function sendMessage($message): bool
        {
            try {
                return parent::sendMessage($message);
            } catch (TransportException $e) {
                try {
                    parent::sendMessage((new Message())->setFrom('shop@example.test')->setTo('admin@example.test')->setSubject('Error')->setTextBody('Error'));
                } catch (TransportException) {
                }

                throw $e;
            }
        }
    });
    $mailer->from = ['shop@example.test' => 'Shop'];
    $mailer->setTransport($transport);
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($attempt->errorMessage)->toContain('closed unexpectedly')
        ->and(hasRetry($attempt))->toBeFalse();
});

it('doesn’t retry when a listener’s template fails after the email was accepted', function(Closure $prepare) {
    $mailer = $prepare($this->useTransport);
    $mailer->on(BaseMailer::EVENT_AFTER_SEND, function(): void {
        throw new RuntimeError('Broken listener template');
    });
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($attempt->errorMessage)->toContain('Broken listener template')
        ->and(hasRetry($attempt))->toBeFalse();
})->with([
    'through the mailer’s own transport' => [fn(Closure $useTransport) => $useTransport(scriptedTransport(MAIL_READY . MAIL_ACCEPTED))],
    'through another transport set by a listener' => [function(Closure $useTransport): Mailer {
        $mailer = $useTransport(Transport::fromDsn('null://null'));
        $mailer->on(BaseMailer::EVENT_BEFORE_SEND, fn() => $mailer->setTransport(scriptedTransport(MAIL_READY . MAIL_ACCEPTED)));

        return $mailer;
    }],
    'by a site mailer without a transport' => [function(): Mailer {
        $mailer = new class extends Mailer {
            public $messageClass = Message::class;

            protected function sendMessage($message): bool
            {
                return true;
            }
        };
        $mailer->from = ['shop@example.test' => 'Shop'];
        Craft::$app->set('mailer', $mailer);

        return $mailer;
    }],
]);

it('fails and retries a send when the mailer can’t be created', function() {
    // System Messages use the mailer earlier, to compose the message.
    BackInStock::$plugin->getSettings()->emailTemplate = 'craft-commerce-back-in-stock/emails/notification';
    Craft::$app->set('mailer', fn() => throw new TypeError('The API key has no value.'));
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorMessage)->toBe('The API key has no value.')
        ->and(hasRetry($attempt))->toBeTrue();
});

it('fails and retries a cancelled send when the mailer’s transport can’t be read', function() {
    // Its transport was never set.
    $mailer = new class extends Mailer {
        public $messageClass = Message::class;
    };
    $mailer->from = ['shop@example.test' => 'Shop'];
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, function($event): void {
        $event->isValid = false;
    });
    Craft::$app->set('mailer', $mailer);
    $attempt = ($this->deliver)();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorCode)->toBe('mailer-rejected')
        ->and(hasRetry($attempt))->toBeTrue();
});

it('puts the mailer’s own transport back after each send', function() {
    $getTransport = fn(Mailer $mailer) => (new ReflectionMethod(yii\symfonymailer\Mailer::class, 'getTransport'))->invoke($mailer);
    $transport = scriptedTransport(MAIL_READY . MAIL_ACCEPTED, null);
    $mailer = ($this->useTransport)($transport);

    expect(($this->deliver)()->status)->toBe(DeliveryAttemptModel::STATUS_SENT)
        ->and($getTransport($mailer))->toBe($transport);

    ($this->deliver)();
    expect($getTransport($mailer))->toBe($transport);

    // A transport set by something else during the send stays.
    $recorder = TransportRecorder::start($mailer);
    $replacement = Transport::fromDsn('null://null');
    $mailer->setTransport($replacement);
    $recorder->stop();
    expect($getTransport($mailer))->toBe($replacement);
});

it('fails a confirmation job only when the email definitely wasn’t sent', function() {
    $subscription = $this->createSubscription($this->createVariant(), 'send-outcome-confirmation@example.test');
    $job = new SendSubscriptionMessage(['subscriptionId' => $subscription->id, 'messageKey' => 'back_in_stock_confirmation']);

    ($this->useTransport)(scriptedTransport(null));
    expect(fn() => $job->execute(Craft::$app->getQueue()))->toThrow('Connection could not be established');

    ($this->useTransport)(scriptedTransport(MAIL_READY));
    $job->execute(Craft::$app->getQueue());
});
