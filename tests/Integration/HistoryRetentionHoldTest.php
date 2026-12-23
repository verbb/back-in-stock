<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\helpers\Db;


uses(verbb\backinstock\tests\Integration\TestCase::class);

it('purges old completed history except requests an open restock run still holds', function() {
    BackInStock::$plugin->getSettings()->historyRetention = 30;
    $openVariant = $this->createVariant();
    $closedVariant = $this->createVariant();
    $now = new DateTime();
    $old = Db::prepareDateForDb((clone $now)->modify('-60 days'));
    $recent = Db::prepareDateForDb((clone $now)->modify('-10 days'));

    $createRun = function($variant, bool $open) use ($now): RestockRun {
        $run = new RestockRun();
        $run->variantId = $variant->id;
        $run->storeId = 1;
        $run->status = $open ? 'completed' : 'closed';
        $run->availabilityKey = $open ? RestockRunModel::createAvailabilityKey((int)$variant->id, 1) : null;
        $run->notificationPolicy = 'all';
        $run->openedAt = Db::prepareDateForDb($now);
        $run->lastEvaluatedAt = Db::prepareDateForDb($now);
        $run->closedAt = $open ? null : Db::prepareDateForDb($now);
        expect($run->save(false))->toBeTrue();

        return $run;
    };

    $openRun = $createRun($openVariant, true);
    $closedRun = $createRun($closedVariant, false);
    $earlierClosedRun = $createRun($closedVariant, false);

    $subscription = function(string $name, string $state, string $dateUpdated, array $runs) use ($openVariant, $now): int {
        $record = $this->createSubscription($openVariant, "hold-$name@example.test");

        foreach ($runs as $run) {
            $attempt = new DeliveryAttempt();
            $attempt->runId = $run->id;
            $attempt->subscriptionId = $record->id;
            $attempt->status = 'sent';
            $attempt->dueAt = Db::prepareDateForDb($now);
            expect($attempt->save(false))->toBeTrue();
        }

        // Saving an attempt doesn't touch its subscription, so the age and state set here are what the purge sees.
        Subscription::updateAll(['state' => $state, 'activeKey' => null, 'dateUpdated' => $dateUpdated], ['id' => $record->id]);

        return (int)$record->id;
    };

    $held = $subscription('held', SubscriptionModel::STATE_NOTIFIED, $old, [$openRun]);
    $heldWithClosed = $subscription('held-with-closed', SubscriptionModel::STATE_EXPIRED, $old, [$earlierClosedRun, $openRun]);
    $heldCancelled = $subscription('held-cancelled', SubscriptionModel::STATE_CANCELLED, $old, [$openRun]);
    $closedNotified = $subscription('closed-notified', SubscriptionModel::STATE_NOTIFIED, $old, [$closedRun]);
    $closedExpired = $subscription('closed-expired', SubscriptionModel::STATE_EXPIRED, $old, [$earlierClosedRun, $closedRun]);
    $noAttempts = $subscription('no-attempts', SubscriptionModel::STATE_CANCELLED, $old, []);
    $recentNotified = $subscription('recent', SubscriptionModel::STATE_NOTIFIED, $recent, [$closedRun]);
    $oldActive = $subscription('active', SubscriptionModel::STATE_ACTIVE, $old, []);
    $oldPending = $subscription('pending', SubscriptionModel::STATE_PENDING_VERIFICATION, $old, []);

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(3);

    $remaining = Subscription::find()->select('id')->where(['like', 'email', 'hold-%', false])->column();
    sort($remaining);
    $expected = [$held, $heldWithClosed, $heldCancelled, $recentNotified, $oldActive, $oldPending];
    sort($expected);

    expect(array_map('intval', $remaining))->toBe($expected)
        ->and(DeliveryAttempt::find()->where(['subscriptionId' => [$closedNotified, $closedExpired, $noAttempts]])->exists())->toBeFalse()
        ->and((int)DeliveryAttempt::find()->where(['runId' => $openRun->id])->count())->toBe(3);

    // Once the restock ends, the requests it held follow the normal retention period.
    RestockRun::updateAll(['availabilityKey' => null, 'status' => 'closed'], ['id' => $openRun->id]);

    expect(BackInStock::$plugin->getSubscriptions()->purgeHistory())->toBe(3)
        ->and(Subscription::find()->where(['id' => [$held, $heldWithClosed, $heldCancelled]])->exists())->toBeFalse()
        ->and(Subscription::find()->where(['id' => [$recentNotified, $oldActive, $oldPending]])->count())->toBe(3);
});
