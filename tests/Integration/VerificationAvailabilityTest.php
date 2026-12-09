<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\commerce\Plugin as Commerce;

use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function evaluationsQueuedByVerification(callable $callback): array
{
    $jobs = [];
    $handler = function(PushEvent $event) use (&$jobs): void {
        if ($event->job instanceof EvaluateAvailability) {
            $jobs[] = $event->job;
        }
    };
    $queue = Craft::$app->getQueue();
    $queue->on(Queue::EVENT_AFTER_PUSH, $handler);

    try {
        $callback();
    } finally {
        $queue->off(Queue::EVENT_AFTER_PUSH, $handler);
    }

    return $jobs;
}

it('checks availability when a request is verified after the variant is back in stock', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'late-verify@example.test');
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $token = $subscriptions->prepareVerification($subscription);

    // Nobody is eligible yet, so the restock itself has nothing to evaluate.
    $restockJobs = evaluationsQueuedByVerification(fn() => Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5));
    $verified = null;
    $verifyJobs = evaluationsQueuedByVerification(function() use ($subscriptions, $subscription, $token, &$verified): void {
        $verified = $subscriptions->verify((int)$subscription->id, $token);
    });

    expect($restockJobs)->toBe([])
        ->and($verified)->toBeTrue()
        ->and(array_map(fn(EvaluateAvailability $job) => [$job->variantId, $job->siteId], $verifyJobs))->toBe([[(int)$variant->id, (int)$variant->siteId]]);

    // Running the queued evaluation selects the newly confirmed subscriber.
    $verifyJobs[0]->execute(Craft::$app->getQueue());
    $run = RestockRun::find()->where(['variantId' => $variant->id])->one();
    $subscription->refresh();

    expect($run)->not->toBeNull()
        ->and($subscription->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and(DeliveryAttempt::find()->where(['runId' => $run?->id, 'subscriptionId' => $subscription->id])->exists())->toBeTrue();
});

it('queues no evaluation when an already active request is activated again', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'repeat-verify@example.test');
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $token = $subscriptions->prepareVerification($subscription);

    expect($subscriptions->verify((int)$subscription->id, $token))->toBeTrue();

    $subscription->refresh();

    expect(evaluationsQueuedByVerification(fn() => expect($subscriptions->activate($subscription))->toBeTrue()))->toBe([]);
});
