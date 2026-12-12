<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\services\Availability;

use craft\commerce\Plugin as Commerce;

use yii\base\Event;
use yii\base\ModelEvent;
use yii\log\Logger;
use yii\mutex\Mutex;
use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Runs $callback once, just before the first SQL query matching $pattern executes. Dev Mode logs each query before
 * running it, which gives a deterministic point between two queries of the same method.
 */
function beforeQueryMatching(string $pattern, callable $callback, callable $work): void
{
    $original = Yii::getLogger();
    $logger = new class($original, $pattern, $callback) extends Logger {
        private bool $_fired = false;

        public function __construct(private Logger $_inner, private string $_pattern, private $_callback)
        {
            parent::__construct();
        }

        public function log($message, $level, $category = 'application'): void
        {
            if (!$this->_fired && $category === 'yii\db\Command::query' && is_string($message) && preg_match($this->_pattern, $message)) {
                $this->_fired = true;
                ($this->_callback)();
            }

            $this->_inner->log($message, $level, $category);
        }
    };

    Yii::setLogger($logger);

    try {
        $work();
    } finally {
        Yii::setLogger($original);
    }
}

it('keeps the stock-matched limit when another evaluation selects for the same run at the same time', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();

    foreach (range(1, 10) as $number) {
        $this->createSubscription($variant, "waiting-$number@example.test");
    }

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3);
    $availability = BackInStock::$plugin->getAvailability();
    $requeued = [];
    $pushHandler = function(PushEvent $event) use (&$requeued): void {
        if ($event->job instanceof EvaluateAvailability) {
            $requeued[] = $event->job;
        }
    };
    Craft::$app->getQueue()->on(Queue::EVENT_AFTER_PUSH, $pushHandler);

    try {
        // A second queue worker evaluates the same variant after this evaluation has counted the run's selections
        // but before it fetches the eligible subscribers.
        beforeQueryMatching('/FROM `[^`]*backinstock_records`.*NOT IN.*LIMIT/s', function() use ($availability, $variant): void {
            $availability->evaluate((int)$variant->id, (int)$variant->siteId);
        }, function() use ($availability, $variant): void {
            $availability->evaluate((int)$variant->id, (int)$variant->siteId);
        });
    } finally {
        Craft::$app->getQueue()->off(Queue::EVENT_AFTER_PUSH, $pushHandler);
    }

    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $firstAttempts = (int)DeliveryAttempt::find()->where(['runId' => $run->id, 'attemptNumber' => 1])->count();

    expect($firstAttempts)->toBe(3)
        ->and($run->selectedCount)->toBe(3)
        ->and($run->eligibleCount)->toBe(10)
        ->and($run->status)->toBe('exhausted')
        // The evaluation that found the run busy tries again later rather than dropping its stock reading.
        ->and($requeued)->toHaveCount(1);
});

/**
 * Swaps in a mutex that refuses a held lock straight away, as a real one does when it times out.
 */
function withInstantMutex(callable $work): void
{
    $original = Craft::$app->getMutex();
    $mutex = new class extends Mutex {
        public array $held = [];

        protected function acquireLock($name, $timeout = 0): bool
        {
            if (isset($this->held[$name])) {
                return false;
            }

            return $this->held[$name] = true;
        }

        protected function releaseLock($name): bool
        {
            unset($this->held[$name]);

            return true;
        }
    };
    Craft::$app->set('mutex', $mutex);

    try {
        $work($mutex);
    } finally {
        Craft::$app->set('mutex', $original);
    }
}

it('waits for recipient selection before a delivery closes a sold-out run', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $inventory = Commerce::getInstance()->getInventory();
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'delivery-lock@example.test');
    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attemptId = (int)DeliveryAttempt::find()->where(['runId' => $run->id])->min('[[id]]');
    $inventory->updatePurchasableInventoryLevel($variant, 0);
    $locksWhenClosed = null;

    withInstantMutex(function($mutex) use ($attemptId, &$locksWhenClosed): void {
        $handler = function(ModelEvent $event) use ($mutex, &$locksWhenClosed): void {
            if ($event->sender->status === RestockRunModel::STATUS_CLOSED) {
                $locksWhenClosed ??= array_keys($mutex->held);
            }
        };
        Event::on(RestockRun::class, RestockRun::EVENT_BEFORE_UPDATE, $handler);

        try {
            BackInStock::$plugin->getDelivery()->deliver($attemptId);
        } finally {
            Event::off(RestockRun::class, RestockRun::EVENT_BEFORE_UPDATE, $handler);
        }
    });

    $run->refresh();

    expect($locksWhenClosed)->toBe(['back-in-stock:select-recipients:' . RestockRunModel::createAvailabilityKey((int)$variant->id, (int)$variant->storeId)])
        ->and($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($run->availabilityKey)->toBeNull()
        ->and((int)$run->cancelledCount)->toBe(1);
});

it('cancels sends added to a run that sold out while its recipients were being selected', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $inventory = Commerce::getInstance()->getInventory();
    $availability = BackInStock::$plugin->getAvailability();
    $variant = $this->createVariant();

    foreach (range(1, 3) as $number) {
        $this->createSubscription($variant, "mid-selection-$number@example.test");
    }

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $dueAttemptId = (int)DeliveryAttempt::find()->where(['runId' => $run->id])->min('[[id]]');
    $inventory->updatePurchasableInventoryLevel($variant, 3);
    $selected = 0;
    $selectHandler = function() use (&$selected): void {
        $selected++;
    };
    $availability->on(Availability::EVENT_AFTER_SELECT_NOTIFICATION_RECIPIENTS, $selectHandler);

    withInstantMutex(function() use ($availability, $inventory, $variant, $dueAttemptId): void {
        $sellOut = function() use (&$sellOut, $inventory, $variant, $dueAttemptId): void {
            Event::off(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_INSERT, $sellOut);

            // The last units sell, and another worker's delivery sees it before the third customer is added.
            $inventory->updatePurchasableInventoryLevel($variant, 0);
            BackInStock::$plugin->getDelivery()->deliver($dueAttemptId);
        };
        Event::on(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_INSERT, $sellOut);

        try {
            $availability->evaluate((int)$variant->id, (int)$variant->siteId);
        } finally {
            Event::off(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_INSERT, $sellOut);
        }
    });

    $availability->off(Availability::EVENT_AFTER_SELECT_NOTIFICATION_RECIPIENTS, $selectHandler);
    $run->refresh();

    expect((int)DeliveryAttempt::find()->where(['runId' => $run->id])->count())->toBe(3)
        ->and((int)DeliveryAttempt::find()->where(['runId' => $run->id, 'status' => DeliveryAttemptModel::STATUS_PENDING])->count())->toBe(0)
        ->and($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and($run->availabilityKey)->toBeNull()
        ->and((int)$run->selectedCount)->toBe(3)
        ->and((int)$run->eligibleCount)->toBe(3)
        ->and((int)$run->cancelledCount)->toBe(3)
        ->and($selected)->toBe(0);
});
