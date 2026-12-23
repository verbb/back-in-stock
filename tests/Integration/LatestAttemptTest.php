<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Variant;
use craft\helpers\Db;
use craft\helpers\StringHelper;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function addRestock(Variant $variant, int $storeId, ?string $availabilityKey = null): RestockRun
{
    $now = Db::prepareDateForDb(new DateTime());
    $run = new RestockRun([
        'variantId' => $variant->id,
        'storeId' => $storeId,
        'status' => $availabilityKey ? RestockRunModel::STATUS_OPEN : RestockRunModel::STATUS_CLOSED,
        'availabilityKey' => $availabilityKey,
        'notificationPolicy' => Settings::NOTIFICATION_POLICY_ALL,
        'openedAt' => $now,
        'lastEvaluatedAt' => $now,
    ]);
    $run->save(false);

    return $run;
}

/**
 * Adds attempts as `[runId, subscriptionId, attemptNumber, status, errorCode]`.
 */
function addAttempts(array $rows): void
{
    $now = Db::prepareDateForDb(new DateTime());
    Craft::$app->getDb()->createCommand()->batchInsert(DeliveryAttempt::tableName(), [
        'runId', 'subscriptionId', 'attemptNumber', 'status', 'errorCode', 'dueAt', 'dateCreated', 'dateUpdated', 'uid',
    ], array_map(fn(array $row) => [...$row, $now, $now, $now, StringHelper::UUID()], $rows))->execute();
}

function callPrivately(object $service, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($service, $method))->invoke($service, ...$arguments);
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

it('counts each subscriber once by their latest attempt, whatever came before it', function() {
    $variant = $this->createVariant();
    $delivery = BackInStock::$plugin->getDelivery();
    [$pending, $sent, $failed, $cancelled, $unknown] = [
        DeliveryAttemptModel::STATUS_PENDING,
        DeliveryAttemptModel::STATUS_SENT,
        DeliveryAttemptModel::STATUS_FAILED,
        DeliveryAttemptModel::STATUS_CANCELLED,
        DeliveryAttemptModel::STATUS_UNKNOWN,
    ];
    // Each subscriber's attempts in order, then whether they hold a place and can be retried.
    $cases = [
        [[[$sent, null]], true, false],
        [[[$failed, null], [$sent, null]], true, false],
        [[[$failed, 'mailer-rejected'], [$failed, 'mailer-rejected']], true, true],
        [[[$failed, 'mailer-rejected'], [$pending, null]], true, false],
        [[[$unknown, 'worker-interrupted']], true, false],
        [[[$failed, 'mailer-rejected'], [$unknown, 'transport-uncertain']], true, false],
        [[[$cancelled, 'subscription-inactive']], false, false],
        [[[$cancelled, 'variant-unavailable']], false, false],
        [[[$cancelled, 'variant-unavailable'], [$sent, null]], true, false],
        [[[$cancelled, 'variant-unavailable'], [$failed, 'mailer-rejected']], true, true],
        [[[$failed, 'mailer-rejected'], [$cancelled, 'variant-unavailable']], false, false],
        [[[$cancelled, 'send-cancelled']], true, false],
        [[[$cancelled, null]], true, false],
        [[[$pending, null]], true, false],
    ];
    $rows = [];
    $held = [];
    $retryable = [];
    $storeId = null;

    foreach ($cases as $index => [$attempts, $holdsPlace, $isRetryable]) {
        $subscription = $this->createSubscription($variant, "latest-$index@example.test");
        $storeId ??= (int)$subscription->storeId;
        $run ??= addRestock($variant, $storeId, StringHelper::randomString(64));
        $otherRun ??= addRestock($variant, $storeId);

        // The later attempt is added first, so a higher ID doesn't mean a later attempt.
        foreach (array_reverse($attempts, true) as $number => [$status, $code]) {
            $rows[] = [$run->id, $subscription->id, $number + 1, $status, $code];
        }

        // The same subscribers' attempts in another restock don't count in this one.
        $rows[] = [$otherRun->id, $subscription->id, 3, $failed, null];

        if ($holdsPlace) {
            $held[] = (int)$subscription->id;
        }

        if ($isRetryable) {
            $retryable[] = [(int)$subscription->id, count($attempts)];
        }
    }

    addAttempts($rows);
    $heldPlaces = callPrivately(BackInStock::$plugin->getAvailability(), '_heldPlacesQuery', $run);

    expect(callPrivately($delivery, '_countOutcomes', (int)$run->id))->toBe([
        'sentCount' => 3,
        'failedCount' => 2,
        'cancelledCount' => 5,
        'unknownCount' => 2,
    ])
        ->and(array_map('intval', $heldPlaces->orderBy(['attempts.subscriptionId' => SORT_ASC])->column()))->toBe($held)
        ->and(array_map(fn(DeliveryAttempt $attempt) => [(int)$attempt->subscriptionId, (int)$attempt->attemptNumber], $delivery->getRetryableAttempts($run)))->toBe($retryable)
        ->and($delivery->getRetryableAttemptCount($run))->toBe(count($retryable));
});

it('reads a new restock’s attempts once when PostgreSQL’s statistics are older than the restock', function() {
    $db = Craft::$app->getDb();

    if (!$db->getIsPgsql()) {
        $this->markTestSkipped('MySQL doesn’t repeat the subquery.');
    }

    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'statistics@example.test');
    $columns = array_diff($first->attributes(), ['id', 'uid', 'email', 'recipientKey', 'activeKey', 'pendingKey']);
    $values = implode(', ', array_map([$db, 'quoteColumnName'], $columns));
    $table = Subscription::tableName();
    $db->createCommand("INSERT INTO $table ([[uid]], [[email]], [[recipientKey]], $values) SELECT gen_random_uuid(), 'statistics-' || n || '@example.test', md5(n::text), $values FROM $table, generate_series(1, 300) n WHERE [[id]] = :id", [':id' => $first->id])->execute();
    $ids = Subscription::find()->select('id')->where(['variantId' => $variant->id])->orderBy('id')->column();

    // Past restocks of one subscriber each lead PostgreSQL to expect one attempt in the new one.
    $past = array_map(fn() => (int)addRestock($variant, (int)$first->storeId)->id, range(1, 200));
    addAttempts(array_merge(...array_map(fn(int $runId) => [[$runId, $ids[0], 1, DeliveryAttemptModel::STATUS_SENT, null]], $past)));
    $db->createCommand('ANALYZE ' . DeliveryAttempt::tableName())->execute();
    $run = addRestock($variant, (int)$first->storeId, StringHelper::randomString(64));
    addAttempts(array_map(fn($id) => [$run->id, $id, 1, DeliveryAttemptModel::STATUS_FAILED, null], $ids));

    $delivery = BackInStock::$plugin->getDelivery();
    $categories = ['yii\db\Command::query'];
    Craft::getLogger()->flush();
    $logged = count(Craft::getLogger()->getProfiling($categories));

    expect(callPrivately($delivery, '_countOutcomes', (int)$run->id)['failedCount'])->toBe(301)
        ->and((int)callPrivately(BackInStock::$plugin->getAvailability(), '_heldPlacesQuery', $run)->count())->toBe(301)
        ->and($delivery->getRetryableAttemptCount($run))->toBe(301);

    $queries = array_column(array_slice(Craft::getLogger()->getProfiling($categories), $logged), 'info');
    $queries = array_values(array_filter($queries, fn(string $sql) => str_contains($sql, $db->getSchema()->getRawTableName(DeliveryAttempt::tableName())) && str_starts_with($sql, 'SELECT')));

    expect($queries)->toHaveCount(3);

    foreach ($queries as $sql) {
        $plan = implode("\n", $db->createCommand("EXPLAIN (ANALYZE, COSTS OFF, TIMING OFF) $sql")->queryColumn());
        // Reading the attempts, and any grouping, numbering or sorting of them.
        preg_match_all('/(?:Aggregate|WindowAgg|Sort|Scan[^\n]* on \S*backinstock_delivery_attempts)\b[^\n]*loops=(\d+)/', $plan, $steps);

        expect(array_unique($steps[1]))->toBe(['1'], $plan)
            ->and(preg_match_all('/Scan[^\n]* on \S*backinstock_delivery_attempts\b/', $plan))->toBe(1, $plan);
    }
});
