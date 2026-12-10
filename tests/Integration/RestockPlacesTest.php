<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\console\controllers\ReconcileController;
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Service;

use craft\helpers\Db;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;
use yii\base\Event;
use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Runs the callback and returns the availability evaluations it queued, without running them.
 */
function captureEvaluations(callable $callback): array
{
    $jobs = [];
    $queue = Craft::$app->getQueue();
    $handler = function(PushEvent $event) use (&$jobs): void {
        if ($event->job instanceof EvaluateAvailability) {
            $jobs[] = $event->job;
        }
    };
    $queue->on(Queue::EVENT_BEFORE_PUSH, $handler);

    try {
        $callback();
    } finally {
        $queue->off(Queue::EVENT_BEFORE_PUSH, $handler);
    }

    return $jobs;
}

function selectedSubscriptionIds(int $runId): array
{
    return array_map('intval', DeliveryAttempt::find()->select('subscriptionId')->where(['runId' => $runId])->orderBy(['id' => SORT_ASC])->column());
}

function useStockMatchedSettings(): void
{
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchSize = 1;
    $settings->batchDelay = 90;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));
}

it('gives a place cancelled before its send to the next waiting customer', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'places-first@example.test');
    $cancelled = $this->createSubscription($variant, 'places-cancelled@example.test');
    $next = $this->createSubscription($variant, 'places-next@example.test');
    $last = $this->createSubscription($variant, 'places-last@example.test');
    $delivery = BackInStock::$plugin->getDelivery();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();

    expect(selectedSubscriptionIds($run->id))->toBe([(int)$first->id, (int)$cancelled->id]);

    // The second customer cancels through the emailed link before their batch is due.
    BackInStock::$plugin->getSubscriptions()->cancel($cancelled);
    $delivery->deliver((int)$attempts[$first->id]->id);
    $jobs = captureEvaluations(fn() => $delivery->deliver((int)$attempts[$cancelled->id]->id));

    expect($jobs)->toHaveCount(1);
    $jobs[0]->execute(Craft::$app->getQueue());
    $run->refresh();

    expect(selectedSubscriptionIds($run->id))->toBe([(int)$first->id, (int)$cancelled->id, (int)$next->id])
        ->and($run->selectedCount)->toBe(3)
        ->and($run->status)->toBe(RestockRunModel::STATUS_EXHAUSTED);

    // Two units still mean two places, so further evaluations leave the last customer waiting.
    BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $run->refresh();

    expect(DeliveryAttempt::find()->where(['runId' => $run->id])->count())->toBe(3)
        ->and(DeliveryAttempt::find()->where(['subscriptionId' => $last->id])->exists())->toBeFalse()
        ->and($attempts[$cancelled->id]->refresh() && $attempts[$cancelled->id]->errorCode === 'subscription-inactive')->toBeTrue();
});

it('keeps the place of a send a listener cancelled', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'listener-first@example.test');
    $skipped = $this->createSubscription($variant, 'listener-skipped@example.test');
    $this->createSubscription($variant, 'listener-next@example.test');
    $delivery = BackInStock::$plugin->getDelivery();
    $handler = function(SubscriptionMessageEvent $event) use ($skipped): void {
        if ((int)$event->subscription->id === (int)$skipped->id) {
            $event->isValid = false;
        }
    };

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();
    Event::on(Service::class, Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);

    try {
        $delivery->deliver((int)$attempts[$first->id]->id);
        $jobs = captureEvaluations(fn() => $delivery->deliver((int)$attempts[$skipped->id]->id));
    } finally {
        Event::off(Service::class, Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);
    }

    BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($jobs)->toBeEmpty()
        ->and($attempts[$skipped->id]->refresh() && $attempts[$skipped->id]->errorCode === 'send-cancelled')->toBeTrue()
        ->and(selectedSubscriptionIds($run->id))->toBe([(int)$first->id, (int)$skipped->id]);
});

it('selects a waiting customer again once a product disabled before their send is back', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchSize = 1;
    $settings->batchDelay = 90;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'disabled-first@example.test');
    $second = $this->createSubscription($variant, 'disabled-second@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $delivery = BackInStock::$plugin->getDelivery();
    $elements = Craft::$app->getElements();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 4);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();
    $delivery->deliver((int)$attempts[$first->id]->id);

    $product = $variant->getOwner();
    $product->enabled = false;
    expect($elements->saveElement($product))->toBeTrue();

    // With the product disabled everywhere, there's no site to evaluate the released place on yet.
    $jobs = captureEvaluations(fn() => $delivery->deliver((int)$attempts[$second->id]->id));
    expect($jobs)->toBeEmpty()
        ->and($attempts[$second->id]->refresh() && $attempts[$second->id]->errorCode === 'variant-unavailable')->toBeTrue();

    $product->enabled = true;
    expect($elements->saveElement($product))->toBeTrue();
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $retry = DeliveryAttempt::find()->where(['runId' => $run->id, 'subscriptionId' => $second->id, 'attemptNumber' => 2])->one();

    expect($retry)->not->toBeNull()
        ->and($retry->status)->toBe(DeliveryAttemptModel::STATUS_PENDING);

    $delivery->deliver((int)$retry->id);
    $second->refresh();
    $run->refresh();

    expect($second->state)->toBe(SubscriptionModel::STATE_NOTIFIED)
        ->and($run->selectedCount)->toBe(2)
        ->and($run->sentCount)->toBe(2)
        ->and($run->cancelledCount)->toBe(0);
});

it('expires stale requests before reconcile selects recipients', function() {
    useStockMatchedSettings();
    BackInStock::$plugin->getSettings()->activeExpiry = 365;
    $variant = $this->createVariant();
    $stale = $this->createSubscription($variant, 'reconcile-stale@example.test');
    $waiting = $this->createSubscription($variant, 'reconcile-waiting@example.test');
    Craft::$app->getDb()->createCommand()->update(Subscription::tableName(), ['dateUpdated' => Db::prepareDateForDb((new DateTime())->modify('-366 days'))], ['id' => $stale->id], [], false)->execute();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    (new ReconcileController('reconcile', BackInStock::$plugin))->actionIndex();
    $run = RestockRun::find()->where(['variantId' => $variant->id])->one();
    $stale->refresh();

    expect($stale->state)->toBe(SubscriptionModel::STATE_EXPIRED)
        ->and(selectedSubscriptionIds($run->id))->toBe([(int)$waiting->id]);
});

it('starts a new restock when the variant sold out and came back before the queue ran', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $subscriptions = [];

    foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $name) {
        $subscriptions[$name] = $this->createSubscription($variant, "sold-out-$name@example.test");
    }

    $inventory = Commerce::getInstance()->getInventory();
    $delivery = BackInStock::$plugin->getDelivery();
    $inventory->updatePurchasableInventoryLevel($variant, 3);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    foreach (DeliveryAttempt::find()->where(['runId' => $run->id])->all() as $attempt) {
        $delivery->deliver((int)$attempt->id);
    }

    // The queue is held while the stock sells out and comes back.
    $jobs = captureEvaluations(function() use ($inventory, $variant): void {
        $inventory->updatePurchasableInventoryLevel($variant, 0);
        $inventory->updatePurchasableInventoryLevel($variant, 3);
    });

    expect($jobs)->toHaveCount(2)
        ->and($jobs[0]->soldOutRunId)->toBe((int)$run->id)
        ->and($jobs[1]->soldOutRunId)->toBeNull();

    foreach ($jobs as $job) {
        $job->execute(Craft::$app->getQueue());
    }

    $run->refresh();
    $restock = RestockRun::find()->where(['variantId' => $variant->id])->andWhere(['not', ['availabilityKey' => null]])->one();

    expect($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($run->sentCount)->toBe(3)
        ->and($restock->id)->not->toBe($run->id)
        ->and(selectedSubscriptionIds($restock->id))->toBe([(int)$subscriptions['d']->id, (int)$subscriptions['e']->id, (int)$subscriptions['f']->id]);
});

it('starts a new restock when the restock job runs before the sell-out job', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $subscriptions = [];

    foreach (['a', 'b', 'c', 'd'] as $name) {
        $subscriptions[$name] = $this->createSubscription($variant, "out-of-order-$name@example.test");
    }

    $inventory = Commerce::getInstance()->getInventory();
    $inventory->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    $jobs = captureEvaluations(function() use ($inventory, $variant): void {
        $inventory->updatePurchasableInventoryLevel($variant, 0);
        $inventory->updatePurchasableInventoryLevel($variant, 2);
    });

    foreach (array_reverse($jobs) as $job) {
        $job->execute(Craft::$app->getQueue());
    }

    $restock = RestockRun::find()->where(['variantId' => $variant->id])->andWhere(['not', ['availabilityKey' => null]])->one();

    expect($run->refresh() && $run->status === RestockRunModel::STATUS_CLOSED)->toBeTrue()
        ->and(selectedSubscriptionIds($restock->id))->toBe([(int)$subscriptions['a']->id, (int)$subscriptions['b']->id]);
});

it('passes a sell-out seen when a variant is saved to the queued evaluation', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'variant-save@example.test');
    $this->createSubscription($variant, 'variant-save-waiting@example.test');
    $inventory = Commerce::getInstance()->getInventory();
    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $service = BackInStock::$plugin->getService();
    BackInStock::$plugin->getSettings()->includeAvailableForPurchase = true;

    $inStock = captureEvaluations(fn() => $service->queueVariantEvaluation($variant));
    $variant->availableForPurchase = false;
    $soldOut = captureEvaluations(fn() => $service->queueVariantEvaluation($variant));

    expect($inStock[0]->soldOutRunId)->toBeNull()
        ->and($soldOut[0]->soldOutRunId)->toBe((int)$run->id);
});

it('gives a stock-matched place back to its customer once a product disabled before their send is enabled', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'stock-disabled-first@example.test');
    $second = $this->createSubscription($variant, 'stock-disabled-second@example.test');
    $third = $this->createSubscription($variant, 'stock-disabled-third@example.test');
    $delivery = BackInStock::$plugin->getDelivery();
    $elements = Craft::$app->getElements();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();
    $delivery->deliver((int)$attempts[$first->id]->id);

    $product = $variant->getOwner();
    $product->enabled = false;
    expect($elements->saveElement($product))->toBeTrue();
    $delivery->deliver((int)$attempts[$second->id]->id);

    // Enabling the product queues its own evaluations, which give the place back to the customer who waited longest.
    $product->enabled = true;
    $jobs = captureEvaluations(fn() => expect($elements->saveElement($product))->toBeTrue());
    expect($jobs)->not->toBeEmpty();

    foreach ($jobs as $job) {
        $job->execute(Craft::$app->getQueue());
    }

    expect(selectedSubscriptionIds($run->id))->toBe([(int)$first->id, (int)$second->id, (int)$second->id])
        ->and(DeliveryAttempt::find()->where(['subscriptionId' => $third->id])->exists())->toBeFalse();
});

it('queues one refill for places released together, and none under Notify All', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $subscriptions = [];

    foreach (['a', 'b', 'c', 'd'] as $name) {
        $subscriptions[$name] = $this->createSubscription($variant, "refill-$name@example.test");
    }

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();
    BackInStock::$plugin->getSubscriptions()->cancel($subscriptions['a']);
    BackInStock::$plugin->getSubscriptions()->cancel($subscriptions['b']);

    $jobs = captureEvaluations(function() use ($attempts, $subscriptions): void {
        BackInStock::$plugin->getDelivery()->deliver((int)$attempts[$subscriptions['a']->id]->id);
        BackInStock::$plugin->getDelivery()->deliver((int)$attempts[$subscriptions['b']->id]->id);
    });

    expect($jobs)->toHaveCount(1);
    $jobs[0]->execute(Craft::$app->getQueue());

    expect(selectedSubscriptionIds($run->id))->toBe([(int)$subscriptions['a']->id, (int)$subscriptions['b']->id, (int)$subscriptions['c']->id, (int)$subscriptions['d']->id]);

    $run->refresh();
    $run->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    Craft::$app->getCache()->delete('back-in-stock:refill:' . $run->id);
    expect(captureEvaluations(fn() => BackInStock::$plugin->getAvailability()->queueRunEvaluation($run)))->toBeEmpty();
});
