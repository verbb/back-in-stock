<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\console\controllers\ReconcileController;
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\DeliverAttempt as DeliverAttemptJob;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Service;

use craft\db\Query;
use craft\db\Table;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\models\Site;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;
use yii\base\Event;
use yii\db\Expression;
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

/**
 * Craft's multi-site flag and Commerce's site-to-store list last for the whole process, and saving a site doesn't
 * refresh them, so a test adding sites after others have run would still query as a single-site install.
 */
function refreshSiteCaches(): void
{
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);
    (new ReflectionProperty(Commerce::getInstance()->getStores(), '_allSiteStores'))->setValue(Commerce::getInstance()->getStores(), null);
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

/**
 * Works through the variant's queued jobs the way a queue worker catching up does. Craft's own reserve and release
 * path runs each one, in the order its database queue reserves them, and jobs for anything else are left alone.
 */
function runQueuedVariantJobs(int $variantId): void
{
    $queue = Craft::$app->getQueue();
    $runIds = fn() => RestockRun::find()->select('id')->where(['variantId' => $variantId])->column();

    while (true) {
        $rows = (new Query())
            ->select(['id', 'job'])
            ->from(Table::QUEUE)
            ->where(['fail' => false, 'timeUpdated' => null])
            ->andWhere('[[timePushed]] + [[delay]] <= :time', ['time' => DateTimeHelper::currentTimeStamp()])
            ->orderBy(['priority' => SORT_ASC, 'id' => SORT_ASC])
            ->all();
        $nextId = null;

        foreach ($rows as $row) {
            $job = $queue->serializer->unserialize(is_resource($row['job']) ? stream_get_contents($row['job']) : $row['job']);

            if (($job instanceof EvaluateAvailability && $job->variantId === $variantId)
                || ($job instanceof DeliverAttemptJob && DeliveryAttempt::find()->where(['id' => $job->attemptId, 'runId' => $runIds()])->exists())
            ) {
                $nextId = (string)$row['id'];
                break;
            }
        }

        if ($nextId === null) {
            return;
        }

        expect($queue->executeJob($nextId))->toBeTrue()
            ->and((new Query())->from(Table::QUEUE)->where(['id' => $nextId])->exists())->toBeFalse();
    }
}

/**
 * Moves every waiting job back in time, as if the queue had waited that long before running.
 */
function elapseQueueTime(int $seconds): void
{
    Db::update(Table::QUEUE, ['timePushed' => new Expression('[[timePushed]] - :seconds', [':seconds' => $seconds])], ['timeUpdated' => null], [], false);
}

function sentSubscriptionIds(int $variantId): array
{
    return array_map('intval', DeliveryAttempt::find()
        ->alias('a')
        ->select('a.subscriptionId')
        ->innerJoin(['r' => RestockRun::tableName()], '[[r.id]] = [[a.runId]]')
        ->where(['r.variantId' => $variantId, 'a.status' => DeliveryAttemptModel::STATUS_SENT])
        ->orderBy(['a.subscriptionId' => SORT_ASC])
        ->column());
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

/**
 * Opens the customer's verification link, which works while the variant is in stock. A new request wouldn't be accepted then.
 */
function confirmRequest(Subscription $subscription): void
{
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription->refresh();

    expect($subscriptions->verify((int)$subscription->id, $subscriptions->prepareVerification($subscription)))->toBeTrue();
}

it('counts a customer who gave up their place as one of those waiting when a new customer takes it', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $cancelled = $this->createSubscription($variant, 'counts-cancelled@example.test');
    BackInStock::$plugin->getSettings()->requireVerification = true;
    $new = $this->createSubscription($variant, 'counts-new@example.test');
    $availability = BackInStock::$plugin->getAvailability();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getSubscriptions()->cancel($cancelled, 'operator');
    BackInStock::$plugin->getDelivery()->deliver((int)DeliveryAttempt::findOne(['runId' => $run->id])->id);

    expect($run->eligibleCount)->toBe(1);

    // Someone who asked before the restock only confirms their request now, so they start waiting during it.
    confirmRequest($new);
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $run->refresh();

    expect(selectedSubscriptionIds($run->id))->toBe([(int)$cancelled->id, (int)$new->id])
        ->and($run->selectedCount)->toBe(2)
        ->and($run->eligibleCount)->toBe(2);
});

it('counts a customer selected again in the same restock once', function() {
    useStockMatchedSettings();
    BackInStock::$plugin->getSettings()->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $variant = $this->createVariant();
    $cancelled = $this->createSubscription($variant, 'once-cancelled@example.test');
    $reselected = $this->createSubscription($variant, 'once-reselected@example.test');
    BackInStock::$plugin->getSettings()->requireVerification = true;
    $new = $this->createSubscription($variant, 'once-new@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $delivery = BackInStock::$plugin->getDelivery();
    $elements = Craft::$app->getElements();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();

    // Both places are released, but only the second customer is still waiting once the product is back.
    $product = $variant->getOwner();
    $product->enabled = false;
    expect($elements->saveElement($product))->toBeTrue();
    BackInStock::$plugin->getSubscriptions()->cancel($cancelled);
    $delivery->deliver((int)$attempts[$cancelled->id]->id);
    $delivery->deliver((int)$attempts[$reselected->id]->id);
    $product->enabled = true;
    expect($elements->saveElement($product))->toBeTrue();

    // Another customer confirms a request they made before the restock.
    confirmRequest($new);
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $run->refresh();

    expect(selectedSubscriptionIds($run->id))->toBe([(int)$cancelled->id, (int)$reselected->id, (int)$reselected->id, (int)$new->id])
        ->and($run->selectedCount)->toBe(3)
        ->and($run->eligibleCount)->toBe(3);

    // Later evaluations find the same three people.
    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $run->refresh();

    expect($run->selectedCount)->toBe(3)
        ->and($run->eligibleCount)->toBe(3);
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

it('cancels a sold-out restock’s sends before the next restock when the queue catches up later', function() {
    useStockMatchedSettings();
    BackInStock::$plugin->getSettings()->batchSize = 100;
    $variant = $this->createVariant();
    $subscriptions = [];

    foreach (['a', 'b', 'c', 'd'] as $name) {
        $subscriptions[$name] = $this->createSubscription($variant, "queue-behind-$name@example.test");
    }

    // Reconcile selects in its own process, so the restock's sends are queued ahead of the sell-out that follows.
    $inventory = Commerce::getInstance()->getInventory();
    $inventory->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $inventory->updatePurchasableInventoryLevel($variant, 0);
    $inventory->updatePurchasableInventoryLevel($variant, 2);

    runQueuedVariantJobs((int)$variant->id);

    $run->refresh();
    $restock = RestockRun::find()->where(['variantId' => $variant->id])->andWhere(['not', ['availabilityKey' => null]])->one();

    expect(sentSubscriptionIds((int)$variant->id))->toBe([(int)$subscriptions['a']->id, (int)$subscriptions['b']->id])
        ->and($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($run->sentCount)->toBe(0)
        ->and($run->cancelledCount)->toBe(2)
        ->and(selectedSubscriptionIds($restock->id))->toBe([(int)$subscriptions['a']->id, (int)$subscriptions['b']->id]);
});

it('cancels a sold-out restock’s later batch before the next restock when the queue catches up later', function() {
    useStockMatchedSettings();
    $variant = $this->createVariant();
    $subscriptions = [];

    foreach (['a', 'b', 'c', 'd'] as $name) {
        $subscriptions[$name] = $this->createSubscription($variant, "queue-behind-batch-$name@example.test");
    }

    $inventory = Commerce::getInstance()->getInventory();
    $inventory->updatePurchasableInventoryLevel($variant, 2);
    runQueuedVariantJobs((int)$variant->id);
    $run = RestockRun::find()->where(['variantId' => $variant->id])->one();

    // b's batch is still waiting out its delay when the variant sells out and comes back.
    $inventory->updatePurchasableInventoryLevel($variant, 0);
    $inventory->updatePurchasableInventoryLevel($variant, 2);
    elapseQueueTime(90);
    runQueuedVariantJobs((int)$variant->id);
    elapseQueueTime(90);
    runQueuedVariantJobs((int)$variant->id);

    $run->refresh();
    $restock = RestockRun::find()->where(['variantId' => $variant->id])->andWhere(['not', ['availabilityKey' => null]])->one();

    expect(sentSubscriptionIds((int)$variant->id))->toBe([(int)$subscriptions['a']->id, (int)$subscriptions['b']->id, (int)$subscriptions['c']->id])
        ->and($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($run->sentCount)->toBe(1)
        ->and($run->cancelledCount)->toBe(1)
        ->and(selectedSubscriptionIds($restock->id))->toBe([(int)$subscriptions['b']->id, (int)$subscriptions['c']->id]);
});

it('cancels a sold-out restock’s sends before the next restock when a saved variant sells out and the queue catches up later', function() {
    useStockMatchedSettings();
    BackInStock::$plugin->getSettings()->includeAvailableForPurchase = true;
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'queue-behind-save-first@example.test');
    $this->createSubscription($variant, 'queue-behind-save-second@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    // Saving the variant queues its evaluations, behind the send already queued for the first customer.
    foreach ([false, true] as $availableForPurchase) {
        $variant->availableForPurchase = $availableForPurchase;
        expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();
    }

    runQueuedVariantJobs((int)$variant->id);

    expect(sentSubscriptionIds((int)$variant->id))->toBe([(int)$first->id])
        ->and($run->refresh() && $run->status === RestockRunModel::STATUS_CLOSED)->toBeTrue()
        ->and($run->cancelledCount)->toBe(1);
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

it('gives a released place to the next customer when the store has a disabled site and the queue runs on the front end', function() {
    useStockMatchedSettings();
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();
    $request = Craft::$app->getRequest();
    $newSite = fn(string $name, bool $enabled) => new Site([
        'groupId' => $primarySite->groupId,
        'name' => $name,
        'handle' => lcfirst(str_replace(' ', '', $name)) . bin2hex(random_bytes(4)),
        'language' => $primarySite->language,
        'hasUrls' => false,
        'primary' => false,
        'enabled' => $enabled,
    ]);

    // Both sites join the primary store, with the disabled one listed before the site customers use.
    $disabledSite = $newSite('Disabled Site', false);
    expect($sites->saveSite($disabledSite))->toBeTrue();
    $liveSite = $newSite('Live Site', true);
    expect($sites->saveSite($liveSite))->toBeTrue();
    refreshSiteCaches();

    try {
        $primaryVariant = $this->createVariant(0, null, [$disabledSite->id, $liveSite->id]);

        // Hidden on the primary site, so the refill has to look past the disabled site for one where the product is live.
        Db::update('{{%elements_sites}}', ['enabled' => false], ['elementId' => $primaryVariant->getOwnerId(), 'siteId' => $primarySite->id], updateTimestamp: false);
        $variant = Variant::find()->id($primaryVariant->id)->siteId($liveSite->id)->one();

        expect($variant->storeId)->toBe($primaryVariant->storeId)
            ->and(BackInStock::$plugin->getService()->getLiveVariant((int)$variant->id, (int)$primarySite->id))->toBeNull();

        $cancelled = $this->createSubscription($variant, 'disabled-site-cancelled@example.test');
        $next = $this->createSubscription($variant, 'disabled-site-next@example.test');
        $delivery = BackInStock::$plugin->getDelivery();

        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$liveSite->id);
        $attempt = DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $cancelled->id]);

        expect(selectedSubscriptionIds($run->id))->toBe([(int)$cancelled->id]);

        BackInStock::$plugin->getSubscriptions()->cancel($cancelled);

        // A guest site request, such as Craft's web queue runner, sees enabled sites only, so the disabled site is
        // missing from the store's site list.
        $request->setIsConsoleRequest(false);

        try {
            $jobs = captureEvaluations(fn() => $delivery->deliver((int)$attempt->id));

            // Stock changes from a storefront checkout queue evaluations for the open run's store too.
            $inventoryJobs = captureEvaluations(fn() => Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1));
        } finally {
            $request->setIsConsoleRequest(null);
        }

        expect(array_map(fn(EvaluateAvailability $job) => $job->siteId, $jobs))->toBe([(int)$liveSite->id])
            ->and(array_map(fn(EvaluateAvailability $job) => $job->siteId, $inventoryJobs))->not->toContain(0);

        $jobs[0]->execute(Craft::$app->getQueue());

        expect(selectedSubscriptionIds($run->id))->toBe([(int)$cancelled->id, (int)$next->id]);
    } finally {
        // Keeps the in-memory site list in step with the database once the test transaction rolls back.
        $sites->deleteSite($liveSite);
        $sites->deleteSite($disabledSite);
        refreshSiteCaches();
    }
});
