<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\BaseController;
use verbb\backinstock\events\SubscriptionEvent;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use craft\console\Application as ConsoleApplication;
use craft\helpers\Db;
use craft\queue\Queue;
use craft\web\Request;
use craft\web\Response;

use craft\commerce\elements\Variant;

use yii\base\Event;
use yii\queue\PushEvent;
use yii\web\Session;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * The console app the tests run in has no session, which the action asks for but doesn't use for a JSON request.
 */
class ConsoleApplicationWithSession extends ConsoleApplication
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

/**
 * Submits the notification form as a JSON request, through the real action.
 */
function submitNotificationForm(Variant $variant, string $email): array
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
        Craft::$app = ConsoleApplicationWithSession::copyOf($app);

        return $controller->actionRegisterInterest()->data;
    } finally {
        Craft::$app = $app;
    }
}

/**
 * Returns the number of verification emails queued while $callback runs.
 */
function countVerificationEmails(callable $callback): int
{
    $count = 0;
    $handler = function(PushEvent $event) use (&$count): void {
        $count += (int)($event->job instanceof SendSubscriptionMessage && $event->job->messageKey === 'back_in_stock_verification');
    };
    Craft::$app->getQueue()->on(Queue::EVENT_BEFORE_PUSH, $handler);

    try {
        $callback();
    } finally {
        Craft::$app->getQueue()->off(Queue::EVENT_BEFORE_PUSH, $handler);
    }

    return $count;
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
});

it('queues one verification email when the form is submitted again before the first submission finishes', function() {
    $variant = $this->createVariant();
    $responses = [];
    $repeat = function(SubscriptionEvent $event) use ($variant, &$responses): void {
        $responses[] = submitNotificationForm($variant, 'repeat@example.test');
    };
    Event::on(Subscriptions::class, Subscriptions::EVENT_AFTER_CREATE_SUBSCRIPTION, $repeat);

    try {
        $count = countVerificationEmails(function() use ($variant, &$responses): void {
            $responses[] = submitNotificationForm($variant, 'repeat@example.test');
        });
    } finally {
        Event::off(Subscriptions::class, Subscriptions::EVENT_AFTER_CREATE_SUBSCRIPTION, $repeat);
    }

    expect($count)->toBe(1)
        ->and($responses)->toHaveCount(2)
        ->and($responses[0])->toBe($responses[1])
        ->and($responses[0]['success'])->toBeTrue()
        ->and(Subscription::find()->where(['variantId' => $variant->id])->count())->toEqual(1);
});

it('queues one verification email when two submissions have both loaded the request', function(?string $expiry) {
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription = $this->createSubscription($this->createVariant(), 'together@example.test');
    $subscription->verificationExpiresAt = $expiry ? Db::prepareDateForDb(new DateTime($expiry)) : null;
    $subscription->save(false);
    $first = $subscriptions->getById($subscription->id);
    $second = $subscriptions->getById($subscription->id);
    $results = [];

    $count = countVerificationEmails(function() use ($subscriptions, $first, $second, &$results): void {
        $results = [$subscriptions->resendStaleVerification($first), $subscriptions->resendStaleVerification($second)];
    });

    expect($count)->toBe(1)
        ->and($results)->toBe([true, false]);

    // A failed email can be asked for again straight away.
    $subscriptions->markVerificationUndelivered($subscriptions->getById($subscription->id));

    expect(countVerificationEmails(fn() => $subscriptions->resubmit($subscriptions->getById($subscription->id))))->toBe(1);
})->with([
    'never sent' => null,
    'expired' => '-1 minute',
]);

it('queues one verification email when the stored expiry is already the one a new link would get', function() {
    $settings = BackInStock::$plugin->getSettings();
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription = $this->createSubscription($this->createVariant(), 'same-expiry@example.test');

    // Start at the beginning of a second, so the stored expiry and the new one are the same.
    usleep(1000000 - (int)(microtime(true) * 1000000) % 1000000);
    $stored = Db::prepareDateForDb((new DateTime())->modify("+$settings->verificationWindow hours"));
    $subscription->verificationExpiresAt = $stored;
    $subscription->save(false);
    $submissions = [$subscriptions->getById($subscription->id), $subscriptions->getById($subscription->id)];
    $results = [];

    $count = countVerificationEmails(function() use ($subscriptions, $submissions, &$results): void {
        foreach ($submissions as $submission) {
            // Changed without saving, so the link counts as expired.
            $submission->verificationExpiresAt = Db::prepareDateForDb(new DateTime('-1 hour'));
            $results[] = $subscriptions->resendStaleVerification($submission);
        }
    });

    // MySQL counts the rows an update changes and PostgreSQL the ones it matches, so the stored value has to change.
    expect($count)->toBe(1)
        ->and($results)->toBe([true, false])
        ->and($subscriptions->getById($subscription->id)->verificationExpiresAt)->not->toBe($stored);
});

it('sends a new link to the request a listener changed when its last link has expired', function() {
    $variant = $this->createVariant();
    $handler = function(SubscriptionEvent $event): void {
        $event->subscription->email = 'name@example.test';
    };
    Event::on(Subscriptions::class, Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);

    try {
        $first = countVerificationEmails(fn() => submitNotificationForm($variant, 'name+shoes@example.test'));
        Subscription::updateAll(['verificationExpiresAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['variantId' => $variant->id]);
        $second = countVerificationEmails(fn() => submitNotificationForm($variant, 'name+shoes@example.test'));
    } finally {
        Event::off(Subscriptions::class, Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);
    }

    expect([$first, $second])->toBe([1, 1])
        ->and(Subscription::find()->where(['variantId' => $variant->id])->count())->toEqual(1);
});
