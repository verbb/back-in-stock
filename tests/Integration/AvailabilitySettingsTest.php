<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\queue\jobs\EvaluateWaitingVariants;
use verbb\backinstock\records\DeliveryAttempt;

use craft\queue\BaseJob;
use craft\services\ProjectConfig;

use craft\commerce\Plugin as Commerce;

use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Runs the callback and returns the jobs of the given class it queued, without running them.
 */
function captureJobs(string $class, callable $callback): array
{
    $jobs = [];
    $queue = Craft::$app->getQueue();
    $handler = function(PushEvent $event) use (&$jobs, $class): void {
        if ($event->job instanceof $class) {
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

/**
 * Applies the settings through project config, as a save in the control panel or a deploy does, and returns the
 * evaluations that follows queue.
 */
function applySettings(array $settings): array
{
    $path = ProjectConfig::PATH_PLUGINS . '.' . BackInStock::$plugin->handle . '.settings';
    $projectConfig = Craft::$app->getProjectConfig();
    $current = $projectConfig->get($path) ?? [];
    $jobs = captureJobs(EvaluateWaitingVariants::class, fn() => $projectConfig->set($path, array_merge($current, $settings)));
    BackInStock::$plugin->getSettings()->setAttributes($settings, false);

    return array_merge(...array_map(fn(BaseJob $job) => captureJobs(EvaluateAvailability::class, fn() => $job->execute(Craft::$app->getQueue())), $jobs));
}

it('evaluates waiting variants when an availability setting changes', function() {
    $path = ProjectConfig::PATH_PLUGINS . '.' . BackInStock::$plugin->handle . '.settings';
    $original = Craft::$app->getProjectConfig()->get($path);
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'settings-threshold@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3);

    try {
        applySettings(['stockThreshold' => 5]);

        // A setting that doesn't decide availability queues nothing.
        expect(applySettings(['emailSubject' => 'Back in stock']))->toBeEmpty();

        $lowered = applySettings(['stockThreshold' => 0]);

        expect(array_filter($lowered, fn(EvaluateAvailability $job) => $job->variantId === (int)$variant->id))->not->toBeEmpty()
            ->and(DeliveryAttempt::find()->where(['subscriptionId' => $subscription->id])->exists())->toBeFalse();

        foreach ($lowered as $job) {
            $job->execute(Craft::$app->getQueue());
        }

        expect(DeliveryAttempt::find()->where(['subscriptionId' => $subscription->id])->exists())->toBeTrue()
            ->and(applySettings(['includeAvailableForPurchase' => true]))->not->toBeEmpty();
    } finally {
        Craft::$app->getProjectConfig()->set($path, $original);
    }
});
