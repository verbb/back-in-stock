<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Settings;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;

use craft\commerce\Plugin as Commerce;

use yii\log\Logger;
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
