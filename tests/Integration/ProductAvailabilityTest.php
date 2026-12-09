<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;

use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function productAvailabilityJobs(callable $callback): array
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

function productAvailabilityProduct(Variant $variant): Product
{
    return Product::find()->id($variant->getOwnerId())->status(null)->one();
}

function productAvailabilityExpectSelection(array $jobs, Variant $variant, int $subscriptionId): void
{
    expect(array_map(fn(EvaluateAvailability $job) => [$job->variantId, $job->siteId], $jobs))->toBe([[(int)$variant->id, (int)$variant->siteId]]);

    $jobs[0]->execute(Craft::$app->getQueue());
    $run = RestockRun::find()->where(['variantId' => $variant->id])->one();

    expect($run)->not->toBeNull()
        ->and(DeliveryAttempt::find()->where(['runId' => $run?->id, 'subscriptionId' => $subscriptionId])->exists())->toBeTrue();
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

it('checks availability when a product is enabled after stock arrived while it was disabled', function() {
    $elements = Craft::$app->getElements();
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'product-enabled@example.test');
    $product = productAvailabilityProduct($variant);
    $product->enabled = false;
    expect($elements->saveElement($product))->toBeTrue();

    // Stock arrives while nobody can buy the product, so that check has nothing to announce.
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    expect(BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $product = productAvailabilityProduct($variant);
    $product->enabled = true;
    $jobs = productAvailabilityJobs(fn() => expect($elements->saveElement($product))->toBeTrue());

    productAvailabilityExpectSelection($jobs, $variant, (int)$subscription->id);
});

it('checks availability when a product is restored after stock arrived while it was trashed', function() {
    $elements = Craft::$app->getElements();
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'product-restored@example.test');
    expect($elements->deleteElement(productAvailabilityProduct($variant)))->toBeTrue();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    expect(BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $product = Product::find()->id($variant->getOwnerId())->status(null)->trashed()->one();
    $jobs = productAvailabilityJobs(fn() => expect($elements->restoreElement($product))->toBeTrue());

    productAvailabilityExpectSelection($jobs, $variant, (int)$subscription->id);
});

it('queues nothing for a product save when nobody is waiting for its variants', function() {
    $variant = $this->createVariant(5);
    $product = productAvailabilityProduct($variant);

    expect(productAvailabilityJobs(fn() => expect(Craft::$app->getElements()->saveElement($product))->toBeTrue()))->toBe([]);
});
