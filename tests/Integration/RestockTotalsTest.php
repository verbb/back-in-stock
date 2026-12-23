<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionStateEvent;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;
use yii\log\Logger;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->maximumAttempts = 1;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    // Selects one recipient for each address and returns the restock with its attempts in the order they were requested.
    $this->restock = function(int $recipients): array {
        $variant = $this->createVariant();
        $subscriptions = array_map(fn($number) => $this->createSubscription($variant, "totals-$number@example.test"), range(1, $recipients));
        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
        $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();

        return [$run, array_map(fn($subscription) => (int)$attempts[$subscription->id]->id, $subscriptions)];
    };
});

/**
 * Delivers an attempt and runs $callback after it has counted the restock's totals, just before it takes the lock to save
 * them. The first lock records the send, and Dev Mode logs each query right before running it.
 */
function deliverWithPauseBeforeSaving(int $attemptId, callable $callback): void
{
    $original = Yii::getLogger();
    $logger = new class($original, $callback) extends Logger {
        private int $_locks = 0;

        public function __construct(private Logger $_inner, private $_callback)
        {
            parent::__construct();
        }

        public function log($message, $level, $category = 'application'): void
        {
            if ($level === self::LEVEL_PROFILE_BEGIN && is_string($message) && str_ends_with($message, 'FOR UPDATE') && ++$this->_locks === 2) {
                ($this->_callback)();
            }

            $this->_inner->log($message, $level, $category);
        }
    };

    Yii::setLogger($logger);

    try {
        BackInStock::$plugin->getDelivery()->deliver($attemptId);
    } finally {
        Yii::setLogger($original);
    }
}

/**
 * Delivers an attempt whose worker stops once the send and the request are saved, before the restock's totals are.
 */
function deliverAndStopBeforeCounting(int $attemptId): void
{
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $stop = fn(SubscriptionStateEvent $event) => throw new RuntimeException('The worker stopped.');
    $subscriptions->on(Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $stop);

    try {
        expect(fn() => BackInStock::$plugin->getDelivery()->deliver($attemptId))->toThrow(RuntimeException::class, 'The worker stopped.');
    } finally {
        $subscriptions->off(Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $stop);
    }

    expect(DeliveryAttempt::findOne($attemptId)->status)->toBe(DeliveryAttemptModel::STATUS_SENT);
}

function savedTotals(RestockRun $run): array
{
    $run->refresh();

    return array_map(intval(...), $run->getAttributes(['selectedCount', 'sentCount', 'failedCount', 'cancelledCount', 'unknownCount']));
}

it('counts both of the last two sends when they finish together', function(string $outcome) {
    [$run, $attemptIds] = ($this->restock)(2);

    deliverWithPauseBeforeSaving($attemptIds[0], function() use ($attemptIds, $outcome): void {
        if ($outcome === 'failedCount') {
            BackInStock::$plugin->getSettings()->emailTemplate = 'missing/template';
        } elseif ($outcome === 'cancelledCount') {
            $attempt = DeliveryAttempt::findOne($attemptIds[1]);
            BackInStock::$plugin->getSubscriptions()->cancel(Subscription::findOne($attempt->subscriptionId));
        }

        BackInStock::$plugin->getDelivery()->deliver($attemptIds[1]);
    });

    $expected = ['selectedCount' => 2, 'sentCount' => 1, 'failedCount' => 0, 'cancelledCount' => 0, 'unknownCount' => 0];
    $expected[$outcome]++;

    expect(savedTotals($run))->toBe($expected)
        ->and($run->nextBatchAt)->toBeNull();
})->with(['sentCount', 'failedCount', 'cancelledCount']);

it('corrects the totals when a worker stopped before counting the last send', function() {
    [$run, $attemptIds] = ($this->restock)(2);
    $delivery = BackInStock::$plugin->getDelivery();
    $delivery->deliver($attemptIds[0]);
    deliverAndStopBeforeCounting($attemptIds[1]);

    // The send is counted as it's recorded, so this is how an earlier version would have left it.
    expect(savedTotals($run)['sentCount'])->toBe(2);
    RestockRun::updateAll(['sentCount' => 1], ['id' => $run->id]);

    expect($delivery->recoverStalled())->toBe(['interrupted' => 0, 'requeued' => 0])
        ->and(savedTotals($run))->toBe(['selectedCount' => 2, 'sentCount' => 2, 'failedCount' => 0, 'cancelledCount' => 0, 'unknownCount' => 0])
        ->and($run->nextBatchAt)->toBeNull();
});

it('keeps a restock’s totals when some of its requests have been removed', function() {
    [$run, $attemptIds] = ($this->restock)(4);
    $delivery = BackInStock::$plugin->getDelivery();
    array_map(fn($attemptId) => $delivery->deliver($attemptId), array_slice($attemptIds, 0, 3));

    // Removing a site deletes its requests and their sends. Here that's one already sent and the only one still waiting.
    Subscription::deleteAll(['id' => DeliveryAttempt::find()->select('subscriptionId')->where(['id' => array_slice($attemptIds, 2)])->column()]);
    $delivery->recoverStalled();

    expect(savedTotals($run))->toBe(['selectedCount' => 4, 'sentCount' => 3, 'failedCount' => 0, 'cancelledCount' => 0, 'unknownCount' => 0]);
});

it('leaves a restock alone when its totals are right or still changing', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    [$finished, $attemptIds] = ($this->restock)(2);
    array_walk($attemptIds, fn($attemptId) => $delivery->deliver($attemptId));

    [$sending, $attemptIds] = ($this->restock)(2);
    $delivery->deliver($attemptIds[0]);

    // Deleting a request also deletes its attempts, so this restock can only count one of the two it selected.
    [$partlyDeleted, $attemptIds] = ($this->restock)(2);
    Subscription::deleteAll(['id' => DeliveryAttempt::findOne($attemptIds[0])->subscriptionId]);
    $delivery->deliver($attemptIds[1]);

    $runIds = [$finished->id, $sending->id, $partlyDeleted->id];
    RestockRun::updateAll(['dateUpdated' => '2026-01-01 00:00:00'], ['id' => $runIds]);
    $delivery->recoverStalled();

    expect(savedTotals($partlyDeleted)['sentCount'])->toBe(1)
        ->and(RestockRun::find()->select('dateUpdated')->where(['id' => $runIds])->distinct()->column())->toBe(['2026-01-01 00:00:00']);
});
