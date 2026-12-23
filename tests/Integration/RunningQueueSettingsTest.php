<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\DeliverAttempt;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\queue\jobs\EvaluateWaitingVariants;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\DateTimeHelper;
use craft\helpers\FileHelper;
use craft\services\ProjectConfig;

use Symfony\Component\Mailer\Transport;
use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Saves the settings as another request would. Project config gets the new values, while the settings this process has
 * already loaded stay as they were.
 */
function saveSettingsInAnotherRequest(array $settings): void
{
    $path = ProjectConfig::PATH_PLUGINS . '.' . BackInStock::$plugin->handle . '.settings';
    $projectConfig = Craft::$app->getProjectConfig();
    $loaded = BackInStock::$plugin->getSettings()->getAttributes();
    $projectConfig->set($path, array_merge($projectConfig->get($path) ?? [], $settings));

    expect(BackInStock::$plugin->getSettings()->getAttributes())->toBe($loaded);
}

/**
 * Starts this process off with the given settings both saved and loaded, and puts project config back afterwards.
 */
function withLoadedSettings(array $settings, callable $work): void
{
    $path = ProjectConfig::PATH_PLUGINS . '.' . BackInStock::$plugin->handle . '.settings';
    $original = Craft::$app->getProjectConfig()->get($path);

    BackInStock::$plugin->getSettings()->setAttributes(array_merge([
        'stockThreshold' => 0,
        'includeAvailableForPurchase' => false,
        'requireVerification' => false,
        'sendConfirmation' => false,
        'purgeRequests' => false,
        'notificationPolicy' => Settings::NOTIFICATION_POLICY_ALL,
        'batchSize' => 100,
    ], $settings), false);
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    try {
        saveSettingsInAnotherRequest(array_merge(['stockThreshold' => 0, 'includeAvailableForPurchase' => false], $settings));
        runAvailabilityJobs();
        $work();
    } finally {
        Craft::$app->getProjectConfig()->set($path, $original);
    }
}

/**
 * Works through the plugin's due jobs as one queue runner does, all in this process and in the order Craft's queue
 * reserves them.
 */
function runAvailabilityJobs(?int $limit = null): void
{
    $queue = Craft::$app->getQueue();

    while ($limit === null || $limit-- > 0) {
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

            if ($job instanceof EvaluateWaitingVariants || $job instanceof EvaluateAvailability || $job instanceof DeliverAttempt) {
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

function attemptStatuses(int $variantId): array
{
    return DeliveryAttempt::find()
        ->select('status')
        ->where(['runId' => RestockRun::find()->select('id')->where(['variantId' => $variantId])])
        ->orderBy(['id' => SORT_ASC])
        ->column();
}

it('notifies waiting customers when a setting is saved while the queue is running', function(array $loaded, array $saved) {
    withLoadedSettings($loaded, function() use ($saved) {
        $variant = $this->createVariant();
        $variant->availableForPurchase = false;
        expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();
        $subscription = $this->createSubscription($variant, 'running-queue@example.test');
        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3);
        runAvailabilityJobs();

        expect(attemptStatuses((int)$variant->id))->toBe([]);

        saveSettingsInAnotherRequest($saved);
        runAvailabilityJobs();

        expect(attemptStatuses((int)$variant->id))->toBe([DeliveryAttemptModel::STATUS_SENT])
            ->and($subscription->refresh())->toBeTrue()
            ->and($subscription->state)->toBe(SubscriptionModel::STATE_NOTIFIED);
    });
})->with([
    'a lower Stock Threshold' => [['stockThreshold' => 5], ['stockThreshold' => 0]],
    'Require Available for Purchase turned off' => [['includeAvailableForPurchase' => true], ['includeAvailableForPurchase' => false]],
]);

it('stops a running queue’s remaining sends when a higher threshold is saved', function() {
    withLoadedSettings(['stockThreshold' => 0], function() {
        $variant = $this->createVariant();

        foreach (['a', 'b', 'c'] as $name) {
            $this->createSubscription($variant, "running-queue-raised-$name@example.test");
        }

        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3);

        // Stop part way, once the first email has gone and the others are still queued.
        for ($jobs = 0; $jobs < 20 && !in_array(DeliveryAttemptModel::STATUS_SENT, attemptStatuses((int)$variant->id), true); $jobs++) {
            runAvailabilityJobs(1);
        }

        expect(attemptStatuses((int)$variant->id))->toBe([DeliveryAttemptModel::STATUS_SENT, DeliveryAttemptModel::STATUS_PENDING, DeliveryAttemptModel::STATUS_PENDING]);

        saveSettingsInAnotherRequest(['stockThreshold' => 5]);
        runAvailabilityJobs();
        $run = RestockRun::find()->where(['variantId' => $variant->id])->one();

        expect(attemptStatuses((int)$variant->id))->toBe([DeliveryAttemptModel::STATUS_SENT, DeliveryAttemptModel::STATUS_CANCELLED, DeliveryAttemptModel::STATUS_CANCELLED])
            ->and($run->status)->toBe(RestockRunModel::STATUS_CLOSED);
    });
});

it('uses the last value when a setting is saved twice while the queue is running', function(array $thresholds, array $statuses) {
    withLoadedSettings(['stockThreshold' => 5], function() use ($thresholds, $statuses) {
        $variant = $this->createVariant();
        $this->createSubscription($variant, 'running-queue-twice@example.test');
        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3);
        runAvailabilityJobs();

        foreach ($thresholds as $threshold) {
            saveSettingsInAnotherRequest(['stockThreshold' => $threshold]);
        }

        runAvailabilityJobs();

        expect(attemptStatuses((int)$variant->id))->toBe($statuses)
            ->and(BackInStock::$plugin->getSettings()->stockThreshold)->toBe($thresholds[1]);
    });
})->with([
    'ending below the stock' => [[9, 0], [DeliveryAttemptModel::STATUS_SENT]],
    'ending above the stock' => [[0, 5], []],
]);

it('keeps the settings of a process that started after they were saved', function() {
    withLoadedSettings(['stockThreshold' => 5], function() {
        $queue = Craft::$app->getQueue();

        // A failed check that's retried later, and one queued without any settings.
        (new EvaluateWaitingVariants(['settings' => ['stockThreshold' => 0], 'savedAt' => YII_BEGIN_TIME - 1]))->execute($queue);
        (new EvaluateWaitingVariants())->execute($queue);

        expect(BackInStock::$plugin->getSettings()->stockThreshold)->toBe(5);
    });
});

it('leaves a setting overridden in config as it is in a running queue', function(string $source) {
    withLoadedSettings(['stockThreshold' => 5, 'includeAvailableForPurchase' => true], function() use ($source) {
        $handle = BackInStock::$plugin->handle;
        $plugins = Craft::$app->getPlugins();
        $config = Craft::$app->getConfig();
        $originalPluginConfigs = $plugins->pluginConfigs ?? [];
        $originalConfigDir = $config->configDir;
        $jobs = [];
        $handler = function(PushEvent $event) use (&$jobs): void {
            if ($event->job instanceof EvaluateWaitingVariants) {
                $jobs[] = $event->job;
            }
        };
        $queue = Craft::$app->getQueue();
        $queue->on(Queue::EVENT_BEFORE_PUSH, $handler);

        try {
            if ($source === 'file') {
                $config->configDir = Craft::$app->getPath()->getTempPath() . '/running-queue-' . bin2hex(random_bytes(4));
                FileHelper::writeToFile("$config->configDir/$handle.php", "<?php return ['stockThreshold' => 5];");
            } else {
                $plugins->pluginConfigs = [$handle => ['settings' => ['stockThreshold' => 5]]];
            }

            saveSettingsInAnotherRequest(['stockThreshold' => 0]);
            expect($jobs)->toBe([]);

            saveSettingsInAnotherRequest(['stockThreshold' => 1, 'includeAvailableForPurchase' => false]);
            expect($jobs)->toHaveCount(1);
            $jobs[0]->execute($queue);

            expect(BackInStock::$plugin->getSettings()->stockThreshold)->toBe(5)
                ->and(BackInStock::$plugin->getSettings()->includeAvailableForPurchase)->toBeFalse();
        } finally {
            $queue->off(Queue::EVENT_BEFORE_PUSH, $handler);
            $plugins->pluginConfigs = $originalPluginConfigs;

            if ($config->configDir !== $originalConfigDir) {
                FileHelper::removeDirectory($config->configDir);
                $config->configDir = $originalConfigDir;
            }
        }
    });
})->with(['file', 'app']);
