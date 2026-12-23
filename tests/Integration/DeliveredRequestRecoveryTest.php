<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\DeliveryAttemptEvent;
use verbb\backinstock\events\SubscriptionStateEvent;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Delivery;
use verbb\backinstock\services\Subscriptions;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;

use Symfony\Component\Mailer\Transport;
use yii\base\Event;
use yii\base\ModelEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->purgeRequests = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    $this->events = [];
    $this->onStateChange = function(SubscriptionStateEvent $event): void {
        $this->events[] = "$event->previousState to $event->newState by $event->source";
    };
    $this->onComplete = function(DeliveryAttemptEvent $event): void {
        $this->events[] = "attempt {$event->attempt->status}, request {$event->subscription->state}";
    };
    BackInStock::$plugin->getSubscriptions()->on(Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $this->onStateChange);
    BackInStock::$plugin->getDelivery()->on(Delivery::EVENT_AFTER_COMPLETE_DELIVERY_ATTEMPT, $this->onComplete);
});

afterEach(function() {
    BackInStock::$plugin->getSubscriptions()->off(Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $this->onStateChange);
    BackInStock::$plugin->getDelivery()->off(Delivery::EVENT_AFTER_COMPLETE_DELIVERY_ATTEMPT, $this->onComplete);
});

function restockAttempts(Variant $variant): array
{
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    return $run ? DeliveryAttempt::find()->where(['runId' => $run->id])->all() : [];
}

function sellOut(Variant $variant): void
{
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
}

/**
 * Delivers a customer's email with a worker that stops once the send is recorded and before the request is.
 */
function deliverAndStopBeforeRequest(Subscription $subscription, Variant $variant): DeliveryAttempt
{
    [$attempt] = restockAttempts($variant);
    $stop = fn() => throw new RuntimeException('The worker stopped.');
    Event::on(Subscription::class, Subscription::EVENT_BEFORE_UPDATE, $stop);

    try {
        expect(fn() => BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id))->toThrow(RuntimeException::class, 'The worker stopped.');
    } finally {
        Event::off(Subscription::class, Subscription::EVENT_BEFORE_UPDATE, $stop);
    }

    $attempt->refresh();
    $subscription->refresh();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_SENT)
        ->and($subscription->state)->toBe(SubscriptionModel::STATE_ACTIVE);

    return $attempt;
}

/**
 * Moves the request and its send back in time, as if the worker stopped twenty minutes ago.
 */
function ageDelivery(Subscription $subscription, DeliveryAttempt $attempt): void
{
    Subscription::updateAll(['dateUpdated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $subscription->id]);
    DeliveryAttempt::updateAll(['completedAt' => Db::prepareDateForDb(new DateTime('-20 minutes'))], ['id' => $attempt->id]);
    $subscription->refresh();
}

it('finishes a request whose worker stopped after its email was sent', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'stopped@example.test');
    $attempt = deliverAndStopBeforeRequest($subscription, $variant);
    $delivery = BackInStock::$plugin->getDelivery();

    // A worker that's still running can be between the two saves, so a recent send is left to it.
    Subscription::updateAll(['dateUpdated' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['id' => $subscription->id]);
    $delivery->recoverStalled();

    expect($this->events)->toBe([]);

    ageDelivery($subscription, $attempt);
    $delivery->recoverStalled();
    $delivery->recoverStalled();
    $subscription->refresh();

    expect($subscription->state)->toBe(SubscriptionModel::STATE_NOTIFIED)
        ->and($subscription->activeKey)->toBeNull()
        ->and($subscription->email)->toBe('stopped@example.test')
        ->and($this->events)->toBe(['active to notified by delivery', 'attempt sent, request notified']);

    sellOut($variant);

    expect(restockAttempts($variant))->toBe([]);
});

it('keeps a customer waiting when they asked again after the worker stopped', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'again@example.test');
    ageDelivery($subscription, deliverAndStopBeforeRequest($subscription, $variant));
    BackInStock::$plugin->getSubscriptions()->resubmit($subscription);
    BackInStock::$plugin->getDelivery()->recoverStalled();
    $subscription->refresh();

    expect($subscription->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and($this->events)->toBe([]);

    sellOut($variant);

    expect(restockAttempts($variant))->toHaveCount(1);
});

it('finishes a request that also has an email from before the customer asked again', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'twice@example.test');
    $first = deliverAndStopBeforeRequest($subscription, $variant);
    sellOut($variant);
    BackInStock::$plugin->getSubscriptions()->resubmit($subscription);
    ageDelivery($subscription, deliverAndStopBeforeRequest($subscription, $variant));

    // The request's last update is an hour ago, between its two emails.
    DeliveryAttempt::updateAll(['completedAt' => Db::prepareDateForDb(new DateTime('-2 hours'))], ['id' => $first->id]);
    BackInStock::$plugin->getDelivery()->recoverStalled();
    $subscription->refresh();

    expect($subscription->state)->toBe(SubscriptionModel::STATE_NOTIFIED)
        ->and($this->events)->toBe(['active to notified by delivery', 'attempt sent, request notified']);
});

it('keeps a customer waiting when they ask again while another request is being finished', function() {
    $variants = [$this->createVariant(), $this->createVariant()];
    $subscriptions = array_map(fn($variant) => $this->createSubscription($variant, 'during@example.test'), $variants);

    foreach ($subscriptions as $index => $subscription) {
        ageDelivery($subscription, deliverAndStopBeforeRequest($subscription, $variants[$index]));
    }

    $service = BackInStock::$plugin->getSubscriptions();
    $askAgain = function(SubscriptionStateEvent $event) use ($service, $subscriptions): void {
        [$other] = array_values(array_filter($subscriptions, fn($subscription) => $subscription->id !== $event->subscription->id));
        $service->resubmit($other);
    };
    $service->on(Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $askAgain);

    try {
        BackInStock::$plugin->getDelivery()->recoverStalled();
    } finally {
        $service->off(Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $askAgain);
    }

    $states = Subscription::find()->select('state')->where(['id' => array_column($subscriptions, 'id')])->orderBy('state')->column();

    expect($states)->toBe([SubscriptionModel::STATE_ACTIVE, SubscriptionModel::STATE_NOTIFIED])
        ->and($this->events)->toBe(['active to notified by delivery', 'attempt sent, request notified']);
});

it('doesn’t report a send as completed when its request couldn’t be saved', function() {
    BackInStock::$plugin->getSettings()->purgeRequests = true;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'unsaved@example.test');
    ageDelivery($subscription, deliverAndStopBeforeRequest($subscription, $variant));
    $refuse = function(ModelEvent $event): void {
        $event->isValid = false;
    };
    Event::on(Subscription::class, Subscription::EVENT_BEFORE_UPDATE, $refuse);

    try {
        BackInStock::$plugin->getDelivery()->recoverStalled();
    } finally {
        Event::off(Subscription::class, Subscription::EVENT_BEFORE_UPDATE, $refuse);
    }

    expect($this->events)->toBe([]);
});

it('removes the customer’s details from a recovered request when requests are purged after sending', function() {
    BackInStock::$plugin->getSettings()->purgeRequests = true;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'purged@example.test');
    ageDelivery($subscription, deliverAndStopBeforeRequest($subscription, $variant));
    BackInStock::$plugin->getDelivery()->recoverStalled();
    $subscription->refresh();

    expect($subscription->state)->toBe(SubscriptionModel::STATE_NOTIFIED)
        ->and($subscription->email)->toBe('');
});
