<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\db\Command;
use craft\helpers\Db;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Records how many requests each DELETE removes, and can run a callback just before one.
 */
class HistoryRetentionCommand extends Command
{
    public static array $deleted = [];
    public static ?Closure $beforeDelete = null;

    public function execute(): int
    {
        if (!str_starts_with($this->getRawSql(), 'DELETE FROM ' . $this->db->quoteSql(Subscription::tableName()))) {
            return parent::execute();
        }

        if (self::$beforeDelete) {
            (self::$beforeDelete)(count(self::$deleted) + 1);
        }

        return self::$deleted[] = parent::execute();
    }
}

beforeEach(function() {
    BackInStock::$plugin->getSettings()->historyRetention = 30;
    $this->variant = $this->createVariant();

    // Adds this many requests in one state, last updated 60 days ago, and returns their IDs.
    $this->addRequests = function(int $count, string $state): array {
        $lastId = (int)Subscription::find()->max('[[id]]');
        $old = Db::prepareDateForDb((new DateTime())->modify('-60 days'));
        $rows = [];

        for ($i = 1; $i <= $count; $i++) {
            $email = "history-batch-$state-$i@example.test";
            $rows[] = [$email, SubscriptionModel::createRecipientKey($email), $this->variant->id, $this->variant->siteId, 1, $state, $old];
        }

        Db::batchInsert(Subscription::tableName(), ['email', 'recipientKey', 'variantId', 'siteId', 'storeId', 'state', 'dateUpdated'], $rows);

        return Subscription::find()->select('id')->where(['>', 'id', $lastId])->orderBy(['id' => SORT_ASC])->column();
    };

    $this->remainingIds = fn() => Subscription::find()->select('id')->where(['variantId' => $this->variant->id])->orderBy(['id' => SORT_ASC])->column();

    $db = Craft::$app->getDb();
    $this->commandClass = $db->commandClass;
    $db->commandClass = HistoryRetentionCommand::class;
    HistoryRetentionCommand::$deleted = [];
    HistoryRetentionCommand::$beforeDelete = null;
});

afterEach(function() {
    Craft::$app->getDb()->commandClass = $this->commandClass;
});

it('removes a large history in batches, past requests that an open restock holds', function() {
    $held = ($this->addRequests)(501, SubscriptionModel::STATE_NOTIFIED);
    $waiting = ($this->addRequests)(3, SubscriptionModel::STATE_ACTIVE);
    ($this->addRequests)(1001, SubscriptionModel::STATE_NOTIFIED);
    ($this->addRequests)(2, SubscriptionModel::STATE_CANCELLED);
    ($this->addRequests)(501, SubscriptionModel::STATE_EXPIRED);

    $now = Db::prepareDateForDb(new DateTime());
    $run = new RestockRun([
        'variantId' => $this->variant->id,
        'storeId' => 1,
        'availabilityKey' => RestockRunModel::createAvailabilityKey((int)$this->variant->id, 1),
        'notificationPolicy' => 'all',
        'openedAt' => $now,
        'lastEvaluatedAt' => $now,
    ]);
    $run->save(false);
    Db::batchInsert(DeliveryAttempt::tableName(), ['runId', 'subscriptionId', 'status', 'dueAt'], array_map(fn($id) => [$run->id, $id, DeliveryAttemptModel::STATUS_SENT, $now], $held));

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(1504)
        ->and(($this->remainingIds)())->toBe([...$held, ...$waiting])
        ->and((int)DeliveryAttempt::find()->where(['runId' => $run->id])->count())->toBe(501)
        ->and(array_sum(HistoryRetentionCommand::$deleted))->toBe(1504)
        ->and(max(HistoryRetentionCommand::$deleted))->toBeLessThanOrEqual(500);
});

it('keeps a request that becomes active again before its batch is removed', function() {
    $ids = ($this->addRequests)(3, SubscriptionModel::STATE_CANCELLED);

    HistoryRetentionCommand::$beforeDelete = function() use ($ids) {
        Subscription::updateAll(['state' => SubscriptionModel::STATE_ACTIVE], ['id' => $ids[1]]);
    };

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(2)
        ->and(($this->remainingIds)())->toBe([$ids[1]]);
});

it('keeps the batches it has removed when it is interrupted', function() {
    ($this->addRequests)(1200, SubscriptionModel::STATE_NOTIFIED);
    $subscriptions = BackInStock::$plugin->getSubscriptions();

    HistoryRetentionCommand::$beforeDelete = function(int $number) {
        if ($number === 3) {
            throw new RuntimeException('Interrupted');
        }
    };

    expect(fn() => $subscriptions->purgeHistory())->toThrow(RuntimeException::class, 'Interrupted')
        ->and(count(($this->remainingIds)()))->toBe(200);

    HistoryRetentionCommand::$beforeDelete = null;

    expect($subscriptions->purgeHistory())->toBe(200);
});

it('sends no delete when there is nothing old enough to remove', function() {
    $this->createSubscription($this->variant, 'history-batch-waiting@example.test');

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(0)
        ->and(HistoryRetentionCommand::$deleted)->toBe([]);
});
