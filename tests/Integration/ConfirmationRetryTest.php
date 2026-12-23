<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\BaseController;
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\services\Service;

use craft\console\Application as ConsoleApplication;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\queue\Queue;
use craft\web\Request;
use craft\web\Response;

use craft\commerce\elements\Variant;

use Symfony\Component\Mailer\Transport;
use yii\queue\PushEvent;
use yii\web\Session;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * The console app the tests run in has no session, which the form action asks for but doesn't use for a JSON request.
 */
class SessionlessConsoleApplication extends ConsoleApplication
{
    public static function copyOf(ConsoleApplication $app): self
    {
        $copy = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();

        for ($class = new ReflectionClass($app); $class; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (!$property->isStatic() && $property->isInitialized($app)) {
                    $property->setValue($copy, $property->getValue($app));
                }
            }
        }

        return $copy;
    }

    public function getSession(): ?Session
    {
        return null;
    }
}

function signUpForConfirmation(Variant $variant, string $email): void
{
    $request = new class() extends Request {
        public function getIsPost(): bool
        {
            return true;
        }

        public function getAcceptsJson(): bool
        {
            return true;
        }
    };
    $request->setBodyParams(['variantId' => $variant->id, 'email' => $email]);
    $controller = new BaseController('base', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]);
    $app = Craft::$app;

    try {
        Craft::$app = SessionlessConsoleApplication::copyOf($app);
        expect($controller->actionRegisterInterest()->data['success'])->toBeTrue();
    } finally {
        Craft::$app = $app;
    }
}

/**
 * Runs the queue and returns the subject and HTML of each email it sent, and the number of failed jobs left.
 */
function runConfirmationJobs(): array
{
    $sent = [];
    $handler = function(SubscriptionMessageEvent $event) use (&$sent): void {
        $sent[] = [$event->message->getSubject(), (string)$event->message->getSymfonyEmail()->getHtmlBody()];
    };
    $service = BackInStock::$plugin->getService();
    $service->on(Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);

    try {
        Craft::$app->getQueue()->run();
    } finally {
        $service->off(Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);
    }

    return [$sent, (int)(new Query())->from(Table::QUEUE)->where(['fail' => true])->count()];
}

beforeEach(function() {
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));
    $this->folder = 'bis-confirmation-' . StringHelper::randomString(6);
    $this->templatesPath = Craft::$app->getPath()->getSiteTemplatesPath() . "/$this->folder";
    FileHelper::writeToFile("$this->templatesPath/confirm.twig", 'Configured for {{ variant.title }}');
    FileHelper::writeToFile("$this->templatesPath/own.twig", 'Own for {{ variant.title }}');

    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = true;
    $settings->confirmationEmailTemplate = "$this->folder/confirm";
    $settings->confirmationEmailSubject = 'We have your request for {{ variant.title }}';
});

afterEach(function() {
    FileHelper::removeDirectory($this->templatesPath);
});

it('sends a failed confirmation when it’s retried after the setting is corrected', function(string $setting, string $mistake) {
    $settings = BackInStock::$plugin->getSettings();
    $corrected = $settings->$setting;
    $settings->$setting = $mistake;
    $variant = $this->createVariant();
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();
    signUpForConfirmation($variant, 'retry-confirmation@example.test');

    expect(runConfirmationJobs())->toBe([[], 1]);

    // The Queue Manager's Retry button does this.
    $settings->$setting = $corrected;
    $queue->retryAll();

    expect(runConfirmationJobs())->toBe([[["We have your request for $variant->title", "Configured for $variant->title"]], 0]);
})->with([
    'a mistyped template' => ['confirmationEmailTemplate', 'bis-confirmation/confrim'],
    'a mistake in the subject’s Twig' => ['confirmationEmailSubject', 'We have your request for {{ variant.title }'],
]);

it('keeps the template and subject a confirmation was queued with', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'own-confirmation@example.test');
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();

    // 4.3.1 and earlier queued every confirmation like this.
    $queue->push(new SendSubscriptionMessage([
        'subscriptionId' => $subscription->id,
        'messageKey' => 'back_in_stock_confirmation',
        'template' => "$this->folder/own",
        'subject' => 'Own subject for {{ variant.title }}',
    ]));

    expect(runConfirmationJobs())->toBe([[["Own subject for $variant->title", "Own for $variant->title"]], 0]);
});

it('keeps using the System Message for a confirmation queued without a template', function() {
    $subscription = $this->createSubscription($this->createVariant(), 'system-confirmation@example.test');
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();

    // 4.3.1 and earlier queued a subject even when no template was set. A template chosen since then isn't used.
    $queue->push(new SendSubscriptionMessage([
        'subscriptionId' => $subscription->id,
        'messageKey' => 'back_in_stock_confirmation',
        'subject' => 'Not used without a template',
    ]));
    [$sent, $failed] = runConfirmationJobs();

    expect($failed)->toBe(0)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0][0])->not->toContain('Not used')
        ->and($sent[0][1])->not->toContain('Configured for');
});

it('uses the configured subject for a confirmation that only has its own template', function() {
    $variant = $this->createVariant();
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();
    $handler = function(PushEvent $event): void {
        $event->job->template = "$this->folder/own";
    };
    $queue->on(Queue::EVENT_BEFORE_PUSH, $handler);

    try {
        signUpForConfirmation($variant, 'listener-confirmation@example.test');
    } finally {
        $queue->off(Queue::EVENT_BEFORE_PUSH, $handler);
    }

    expect(runConfirmationJobs())->toBe([[["We have your request for $variant->title", "Own for $variant->title"]], 0]);
});

it('uses the settings for a confirmation that other code queued without a template or subject', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'other-confirmation@example.test');
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();

    // The configured template applies here since the settings are read when it's sent. 4.3.1 used the System Message.
    $queue->push(new SendSubscriptionMessage([
        'subscriptionId' => $subscription->id,
        'messageKey' => 'back_in_stock_confirmation',
    ]));

    expect(runConfirmationJobs())->toBe([[["We have your request for $variant->title", "Configured for $variant->title"]], 0]);
});
