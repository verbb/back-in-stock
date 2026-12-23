<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Settings;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;

use craft\commerce\elements\Product;
use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;

use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function hiddenProductEvaluations(callable $callback): array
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

it('closes the run when a product sells out while it is disabled, so its next restock starts a new run', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'hidden-first@example.test');
    $waiting = $this->createSubscription($variant, 'hidden-waiting@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();
    $elements = Craft::$app->getElements();
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $firstRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getDelivery()->deliver((int)DeliveryAttempt::find()->where(['runId' => $firstRun->id])->one()->id);

    $product = $variant->getOwner();
    $product->enabled = false;
    expect($elements->saveElement($product))->toBeTrue();

    $inventory->updatePurchasableInventoryLevel($variant, 0);

    expect($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $firstRun->refresh();

    expect($firstRun->availabilityKey)->toBeNull()
        ->and($firstRun->closedAt)->not->toBeNull();

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $product->enabled = true;
    expect($elements->saveElement($product))->toBeTrue();

    $secondRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($secondRun->id)->not->toBe($firstRun->id)
        ->and(DeliveryAttempt::find()->where(['runId' => $secondRun->id, 'subscriptionId' => $waiting->id])->exists())->toBeTrue();
});

it('leaves the run open while a disabled product is still in stock', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'hidden-stocked@example.test');
    $this->createSubscription($variant, 'hidden-stocked-waiting@example.test');
    $availability = BackInStock::$plugin->getAvailability();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    $product = $variant->getOwner();
    $product->enabled = false;
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

    expect($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $run->refresh();

    expect($run->availabilityKey)->not->toBeNull()
        ->and($run->closedAt)->toBeNull();
});

it('closes the run when a product sells out while it is in the trash, so its next restock starts a new run', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'trashed-first@example.test');
    $waiting = $this->createSubscription($variant, 'trashed-waiting@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();
    $elements = Craft::$app->getElements();
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $firstRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getDelivery()->deliver((int)DeliveryAttempt::find()->where(['runId' => $firstRun->id])->one()->id);

    expect($elements->deleteElement($variant->getOwner()))->toBeTrue();

    // A stock sync can still change a trashed product's inventory. The sell-out reaches the queued evaluation, and
    // the evaluation closes the run on its own too.
    $jobs = hiddenProductEvaluations(fn() => $inventory->updatePurchasableInventoryLevel($variant, 0));

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->soldOutRunId)->toBe((int)$firstRun->id)
        ->and($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $firstRun->refresh();

    expect($firstRun->availabilityKey)->toBeNull()
        ->and($firstRun->closedAt)->not->toBeNull();

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $product = Product::find()->id($variant->getOwnerId())->status(null)->trashed()->one();
    expect($elements->restoreElement($product))->toBeTrue();

    $secondRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($secondRun->id)->not->toBe($firstRun->id)
        ->and(DeliveryAttempt::find()->where(['runId' => $secondRun->id, 'subscriptionId' => $waiting->id])->exists())->toBeTrue();
});

it('leaves the run open while a trashed product is still in stock', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'trashed-stocked@example.test');
    $this->createSubscription($variant, 'trashed-stocked-waiting@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect(Craft::$app->getElements()->deleteElement($variant->getOwner()))->toBeTrue();

    // Commerce leaves a trashed variant's inventory out of its stock, which mustn't read as a sell-out.
    $jobs = hiddenProductEvaluations(fn() => $inventory->updatePurchasableInventoryLevel($variant, 2));

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0]->soldOutRunId)->toBeNull()
        ->and($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $run->refresh();

    expect($run->availabilityKey)->not->toBeNull()
        ->and($run->closedAt)->toBeNull();
});
