<?php
namespace verbb\backinstock\services;

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\DeliveryAttemptEvent;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\DeliverAttempt as DeliverAttemptJob;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use Craft;
use craft\base\Component;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\queue\Queue;

use DateTime;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\IntegrityException;
use yii\queue\sync\Queue as SyncQueue;

class Delivery extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_AFTER_COMPLETE_DELIVERY_ATTEMPT = 'afterCompleteDeliveryAttempt';

    private const INTERRUPTED_AFTER = 3600;
    private const REQUEUE_AFTER = 900;
    private const RECOVERY_BATCH_SIZE = 500;
    private const EXTERNAL_QUEUE_MAX_DELAY = 900;


    // Public Methods
    // =========================================================================

    /**
     * Queues an attempt's send for when it's due. Amazon SQS, which Craft Cloud uses, refuses a job delayed by more than
     * 15 minutes, so a longer wait on an external queue starts with that much and the job queues itself again.
     */
    public function queueAttempt(int $attemptId, int $dueAt): void
    {
        $queue = Craft::$app->getQueue();
        $delay = max(0, $dueAt - DateTimeHelper::currentTimeStamp());

        // Craft's own queue can hold a job for any length of time, and splitting the wait there would only add jobs. Yii's
        // sync queue ignores delays, so a job that queued itself again would run over and over until the send was due.
        $isExternal = $queue instanceof Queue ? (bool)$queue->proxyQueue : !$queue instanceof SyncQueue;
        $isSplit = $isExternal && $delay > self::EXTERNAL_QUEUE_MAX_DELAY;

        $queue->delay($isSplit ? self::EXTERNAL_QUEUE_MAX_DELAY : $delay)->push(new DeliverAttemptJob([
            'attemptId' => $attemptId,
            'dueAt' => $isSplit ? $dueAt : null,
        ]));
    }

    public function deliver(int $attemptId): void
    {
        $now = Db::prepareDateForDb(new DateTime());
        $claimed = DeliveryAttempt::updateAll([
            'status' => DeliveryAttemptModel::STATUS_PROCESSING,
            'claimedAt' => $now,
        ], [
            'id' => $attemptId,
            'status' => DeliveryAttemptModel::STATUS_PENDING,
        ]);

        if ($claimed !== 1) {
            return;
        }

        $attempt = DeliveryAttempt::findOne($attemptId);
        $run = $attempt ? RestockRun::findOne($attempt->runId) : null;
        $subscription = $attempt ? Subscription::findOne($attempt->subscriptionId) : null;

        if (!$attempt || !$run || !$subscription) {
            return;
        }

        if ($subscription->state !== SubscriptionModel::STATE_ACTIVE) {
            $this->_complete($attempt, DeliveryAttemptModel::STATUS_CANCELLED, 'subscription-inactive', 'The subscription is no longer active.');
            $this->_refreshRun($run);
            BackInStock::$plugin->getAvailability()->queueRunEvaluation($run);
            $this->_triggerAfterComplete($attempt, $run, $subscription);

            return;
        }

        $variant = BackInStock::$plugin->getService()->getLiveVariant($subscription->variantId, $subscription->siteId);

        // The product can be disabled for one site while stock is still available to subscribers on the others.
        if (!$variant) {
            $this->_complete($attempt, DeliveryAttemptModel::STATUS_CANCELLED, 'variant-unavailable', 'The variant is not available on the subscriber’s site.');
            $this->_refreshRun($run);
            BackInStock::$plugin->getAvailability()->queueRunEvaluation($run);
            $this->_triggerAfterComplete($attempt, $run, $subscription);

            return;
        }

        // A site moved to another store reads that store's stock, which says nothing about this restock. Its requests
        // stay with the store they were made in, but aren't notified from it, so the place goes to someone still waiting.
        if ($variant->storeId !== (int)$run->storeId) {
            $this->_complete($attempt, DeliveryAttemptModel::STATUS_CANCELLED, 'variant-unavailable', 'The subscriber’s site has moved to another store.');
            $this->_refreshRun($run);
            BackInStock::$plugin->getAvailability()->queueRunEvaluation($run);
            $this->_triggerAfterComplete($attempt, $run, $subscription);

            return;
        }

        if (!BackInStock::$plugin->getService()->isVariantInStock($variant)) {
            $this->_complete($attempt, DeliveryAttemptModel::STATUS_CANCELLED, 'stock-unavailable', 'The variant was no longer available before delivery.');

            // Takes the selection lock, so a selection under way can't add sends after the run closes. It skips a run that
            // has already closed, as a retry's can be, so this attempt is counted afterwards.
            BackInStock::$plugin->getAvailability()->closeSoldOutRun((int)$run->id);
            $run->refresh();
            $this->closeSoldOutRun($run);
            $this->_triggerAfterComplete($attempt, $run, $subscription);

            return;
        }

        $settings = BackInStock::$plugin->getSettings();
        $result = BackInStock::$plugin->getService()->sendSubscriptionMessage(
            $subscription,
            'back_in_stock_available',
            $settings->getEmailTemplate(),
            $settings->getEmailSubject(),
        );
        $this->_complete($attempt, $result['status'], $result['code'], $result['message']);

        if ($result['status'] === DeliveryAttemptModel::STATUS_SENT) {
            BackInStock::$plugin->getSubscriptions()->markNotified($subscription);
        } elseif ($result['status'] === DeliveryAttemptModel::STATUS_FAILED && $attempt->attemptNumber < $settings->maximumAttempts) {
            $this->_scheduleRetry($attempt);
        }

        $this->_refreshRun($run);
        $this->_triggerAfterComplete($attempt, $run, $subscription);

        // Deleting the row would cascade its attempts, losing the counts and stock-matched places the run relies on.
        if ($result['status'] === DeliveryAttemptModel::STATUS_SENT && $settings->purgeRequests) {
            BackInStock::$plugin->getSubscriptions()->scrubRecipient($subscription);
        }
    }

    /**
     * Ends a restock whose variant sold out. Sends it hasn't made yet are cancelled, or a later restock would deliver
     * them on top of its own selection.
     */
    public function closeSoldOutRun(RestockRun $run): void
    {
        $now = Db::prepareDateForDb(new DateTime());

        // Callers can pass changes to save with the close, such as when the run was evaluated or how many were selected.
        $changes = $run->getDirtyAttributes();

        $this->_withLockedRun($run->id, function(RestockRun $current) use ($now, $changes) {
            $current->setAttributes($changes, false);
            $cancelled = DeliveryAttempt::updateAll([
                'status' => DeliveryAttemptModel::STATUS_CANCELLED,
                'completedAt' => $now,
                'errorCode' => 'stock-unavailable',
                'errorMessage' => 'The variant was no longer available before delivery.',
            ], ['runId' => $current->id, 'status' => DeliveryAttemptModel::STATUS_PENDING]);

            $remaining = (int)DeliveryAttempt::find()->where(['runId' => $current->id, 'attemptNumber' => 1])->count();

            // A last count corrects totals that an earlier version left wrong. That needs every selected subscriber's
            // attempts, so with some removed, or a selection still adding them, only add what was cancelled here.
            if ($current->availabilityKey !== null && $remaining === (int)$current->selectedCount) {
                $current->setAttributes($this->_countOutcomes($current->id), false);
            } else {
                $current->cancelledCount += $cancelled;
            }

            // A retry can run after the notification has already closed, and closing it again would move its finish time.
            if ($current->availabilityKey !== null) {
                $current->availabilityKey = null;
                $current->closedAt = $now;
            }

            $current->status = RestockRunModel::STATUS_CLOSED;

            $this->_saveSchedule($current);
        });
        $run->refresh();
    }

    /**
     * The database owns due work, so attempts stranded by a dead worker or a lost queue job are recovered from here.
     */
    public function recoverStalled(): array
    {
        // In UTC, because taking seconds off a date in the site's time zone is an hour out around a clock change.
        $now = DateTimeHelper::currentUTCDateTime();
        $runIds = [];

        // A worker that died mid-send may already have handed the message over, so this can only be flagged for review.
        $interrupted = DeliveryAttempt::find()
            ->where(['status' => DeliveryAttemptModel::STATUS_PROCESSING])
            ->andWhere(['<', 'claimedAt', Db::prepareDateForDb((clone $now)->modify('-' . self::INTERRUPTED_AFTER . ' seconds'))])
            ->limit(self::RECOVERY_BATCH_SIZE)
            ->all();

        foreach ($interrupted as $attempt) {
            $this->_complete($attempt, DeliveryAttemptModel::STATUS_UNKNOWN, 'worker-interrupted', 'The worker stopped before the send could be confirmed.');
            $runIds[$attempt->runId] = true;
        }

        // Claims are atomic, so a job that was only delayed can't send twice. Moving dueAt limits this to one job per window.
        $lost = DeliveryAttempt::find()
            ->where(['status' => DeliveryAttemptModel::STATUS_PENDING])
            ->andWhere(['<', 'dueAt', Db::prepareDateForDb((clone $now)->modify('-' . self::REQUEUE_AFTER . ' seconds'))])
            ->limit(self::RECOVERY_BATCH_SIZE)
            ->all();

        foreach ($lost as $attempt) {
            $attempt->dueAt = Db::prepareDateForDb($now);
            $attempt->save(false);
            Craft::$app->getQueue()->push(new DeliverAttemptJob(['attemptId' => $attempt->id]));
            $runIds[$attempt->runId] = true;
        }

        // A worker can also stop once a send is recorded and before its request is, which would leave the customer waiting
        // for an email they've had. A request submitted again since then has a later update, and keeps waiting.
        // The waiting requests are found first, each with a lookup of its own sends. With only the join below,
        // both databases can read the whole send history.
        $sentBefore = Db::prepareDateForDb((clone $now)->modify('-' . self::REQUEUE_AFTER . ' seconds'));
        $lastSent = DeliveryAttempt::find()
            ->alias('attempts')
            ->select('MAX([[attempts.completedAt]])')
            ->where(['attempts.status' => DeliveryAttemptModel::STATUS_SENT])
            ->andWhere(['<', 'attempts.completedAt', $sentBefore])
            ->andWhere('[[attempts.subscriptionId]] = ' . Subscription::tableName() . '.[[id]]');
        $unfinishedIds = Subscription::find()
            ->select('id')
            ->where(['state' => SubscriptionModel::STATE_ACTIVE])
            ->andWhere(['<', 'dateUpdated', $lastSent])
            ->limit(self::RECOVERY_BATCH_SIZE)
            ->column();
        $unfinished = DeliveryAttempt::find()
            ->alias('attempts')
            ->select(['attempts.*'])
            ->innerJoin(['subscriptions' => Subscription::tableName()], '[[subscriptions.id]] = [[attempts.subscriptionId]]')
            ->where(['attempts.status' => DeliveryAttemptModel::STATUS_SENT, 'subscriptions.state' => SubscriptionModel::STATE_ACTIVE])
            ->andWhere(['attempts.subscriptionId' => $unfinishedIds])
            ->andWhere(['<', 'attempts.completedAt', $sentBefore])
            ->andWhere('[[attempts.completedAt]] > [[subscriptions.dateUpdated]]')
            ->limit(self::RECOVERY_BATCH_SIZE)
            ->all();

        $finished = [];

        foreach ($unfinished as $attempt) {
            $subscription = Subscription::findOne($attempt->subscriptionId);

            // The customer can ask again, or another recovery can finish the request, while this works through the others.
            if ($subscription?->state !== SubscriptionModel::STATE_ACTIVE || $subscription->dateUpdated >= $attempt->completedAt) {
                continue;
            }

            if (BackInStock::$plugin->getSubscriptions()->markNotified($subscription)) {
                $runIds[$attempt->runId] = true;
                $finished[] = $attempt;
            }
        }

        foreach (RestockRun::find()->where(['id' => array_keys($runIds)])->all() as $run) {
            $this->_refreshRun($run);
        }

        // Before each send was counted as it was recorded, a worker that stopped in between left the totals short. A restock
        // with removed requests is left alone, as counting what remains could lower its totals.
        $shortRuns = RestockRun::find()
            ->where(['not', ['availabilityKey' => null]])
            ->andWhere('[[sentCount]] + [[failedCount]] + [[cancelledCount]] + [[unknownCount]] < [[selectedCount]]')
            ->all();

        foreach ($shortRuns as $run) {
            if ($this->_hasUnfinishedSends($run->id)) {
                continue;
            }

            $remaining = (int)DeliveryAttempt::find()->where(['runId' => $run->id, 'attemptNumber' => 1])->count();

            if ($remaining >= $run->selectedCount) {
                $this->_recountRun($run);
            }
        }

        foreach ([...$interrupted, ...$finished] as $attempt) {
            $run = RestockRun::findOne($attempt->runId);
            $subscription = Subscription::findOne($attempt->subscriptionId);

            if ($run && $subscription) {
                $this->_triggerAfterComplete($attempt, $run, $subscription);

                if ($attempt->status === DeliveryAttemptModel::STATUS_SENT && BackInStock::$plugin->getSettings()->purgeRequests) {
                    BackInStock::$plugin->getSubscriptions()->scrubRecipient($subscription);
                }
            }
        }

        return ['interrupted' => count($interrupted), 'requeued' => count($lost)];
    }

    /**
     * Returns the latest attempt for each subscriber whose message definitely wasn't sent and who is still waiting.
     * Unconfirmed sends are left out because the message may already have reached the subscriber.
     */
    public function getRetryableAttempts(RestockRun $run): array
    {
        return $this->_retryableAttemptsQuery($run)->all();
    }

    /**
     * Counts what [[getRetryableAttempts()]] would return, without loading the attempts.
     */
    public function getRetryableAttemptCount(RestockRun $run): int
    {
        return (int)$this->_retryableAttemptsQuery($run)->count();
    }

    /**
     * Queues another attempt straight away for each retryable subscriber, regardless of the automatic retry limit.
     * Delivery still rechecks the subscription and stock, so a sold-out variant cancels the attempt instead.
     */
    public function retryFailed(RestockRun $run): int
    {
        $queued = 0;

        foreach ($this->getRetryableAttempts($run) as $attempt) {
            $queued += (int)$this->_scheduleRetry($attempt, 0);
        }

        if ($queued) {
            $this->_refreshRun($run);
        }

        return $queued;
    }

    /**
     * Takes the notification off the review list. It returns there if a later attempt fails or can't be confirmed.
     */
    public function markReviewed(RestockRun $run): void
    {
        $run->reviewedAt = Db::prepareDateForDb(new DateTime());
        $run->save(false);
    }

    public function needsReview(RestockRun $run): bool
    {
        return ($run->failedCount || $run->unknownCount) && !$run->reviewedAt;
    }

    /**
     * Saves another attempt for a subscriber whose last one failed or was cancelled. They're waiting again, so they no
     * longer count towards that total. Returns false if it can't be added, such as when the attempt already exists or the
     * subscription has been removed.
     *
     * An automatic retry passes the send that failed. If the restock ended during that send, the retry is saved as
     * cancelled.
     *
     * @internal
     */
    public function addRepeatAttempt(DeliveryAttempt $attempt, string $previousStatus, ?DeliveryAttempt $failedAttempt = null): bool
    {
        try {
            $this->_withLockedRun($attempt->runId, function(RestockRun $run) use ($attempt, $previousStatus, $failedAttempt) {
                if ($failedAttempt && $run->availabilityKey === null) {
                    // This send was added after the restock ended, such as by staff, so leave it as failed for them to see
                    // and retry.
                    if ($failedAttempt->dateCreated > $run->closedAt) {
                        return;
                    }

                    // The restock ended during the send. Its other waiting sends were cancelled then, and this one would be
                    // delivered on top of the next restock's own selection.
                    $attempt->status = DeliveryAttemptModel::STATUS_CANCELLED;
                    $attempt->completedAt = Db::prepareDateForDb(new DateTime());
                    $attempt->errorCode = 'stock-unavailable';
                    $attempt->errorMessage = 'The variant was no longer available before delivery.';
                    $run->cancelledCount++;
                }

                $attempt->save(false);
                $run->{$previousStatus . 'Count'} = max(0, $run->{$previousStatus . 'Count'} - 1);
                $run->save(false);
            });
        } catch (IntegrityException) {
            return false;
        }

        return !$attempt->getIsNewRecord();
    }


    // Private Methods
    // =========================================================================

    private function _complete(DeliveryAttempt $attempt, string $status, ?string $code, ?string $message): void
    {
        $this->_withLockedRun($attempt->runId, function(RestockRun $run) use ($attempt, $status, $code, $message) {
            // A late worker can complete an attempt already recorded as unconfirmed by recovery. An attempt removed with its
            // subscription during the send returns false, and its outcome still counts.
            $previous = DeliveryAttempt::find()->select('status')->where(['id' => $attempt->id])->scalar();

            // Recovery only knows it found the attempt earlier, so leave a removed one to the worker that may still finish it.
            if ($previous === false && $code === 'worker-interrupted') {
                return;
            }

            if (!in_array($previous, [DeliveryAttemptModel::STATUS_PROCESSING, DeliveryAttemptModel::STATUS_UNKNOWN, false], true)) {
                return;
            }

            $attempt->status = $status;
            $attempt->completedAt = Db::prepareDateForDb(new DateTime());
            $attempt->errorCode = $code;
            $attempt->errorMessage = $message ? mb_substr($message, 0, 1024) : null;

            // A late worker's copy was loaded before recovery recorded an error, so clearing these wouldn't count as a change.
            $attempt->markAttributeDirty('errorCode');
            $attempt->markAttributeDirty('errorMessage');
            $attempt->save(false);

            if ($previous !== $status) {
                if ($previous === DeliveryAttemptModel::STATUS_UNKNOWN) {
                    $run->unknownCount = max(0, $run->unknownCount - 1);
                }

                $run->{$status . 'Count'}++;
            }

            // Stored dates only have whole seconds, so a review in the same second can't be told apart from this failure
            // later. Holding the run's lock here orders them.
            if (in_array($status, [DeliveryAttemptModel::STATUS_FAILED, DeliveryAttemptModel::STATUS_UNKNOWN], true)) {
                $run->reviewedAt = null;
            }

            $run->save(false);
        });
    }

    private function _scheduleRetry(DeliveryAttempt $attempt, ?int $delay = null): bool
    {
        // Staff retries are sent straight away, so only an automatic one works out its own delay.
        $failedAttempt = $delay === null ? $attempt : null;
        $attemptNumber = $attempt->attemptNumber + 1;
        $delay ??= 60 * (2 ** ($attemptNumber - 2));
        $retry = new DeliveryAttempt([
            'runId' => $attempt->runId,
            'subscriptionId' => $attempt->subscriptionId,
            'attemptNumber' => $attemptNumber,
            'status' => DeliveryAttemptModel::STATUS_PENDING,
            'dueAt' => Db::prepareDateForDb(DateTimeHelper::currentUTCDateTime()->modify("+$delay seconds")),
        ]);

        // The unique attempt number stops a double-clicked retry from queueing two sends.
        if (!$this->addRepeatAttempt($retry, DeliveryAttemptModel::STATUS_FAILED, $failedAttempt) || $retry->status !== DeliveryAttemptModel::STATUS_PENDING) {
            return false;
        }

        $this->queueAttempt((int)$retry->id, DateTimeHelper::currentTimeStamp() + $delay);

        return true;
    }

    /**
     * Filters in the database, because a large run can have more attempts than a CP request can load.
     */
    private function _retryableAttemptsQuery(RestockRun $run): ActiveQuery
    {
        // Looked up for each failed attempt rather than joined, as PostgreSQL can also repeat the whole query to join it.
        $subscriptionState = Subscription::find()
            ->alias('subscriptions')
            ->select(['subscriptions.state'])
            ->where('[[subscriptions.id]] = [[attempts.subscriptionId]]');

        return DeliveryAttempt::findLatest($run->id, ['*'])
            ->select(['attempts.*'])
            ->andWhere(['attempts.status' => DeliveryAttemptModel::STATUS_FAILED])
            ->andWhere(['=', $subscriptionState, SubscriptionModel::STATE_ACTIVE])
            ->orderBy(['attempts.subscriptionId' => SORT_ASC]);
    }

    private function _recountRun(RestockRun $run): void
    {
        $this->_withLockedRun($run->id, function(RestockRun $current) {
            if ($current->availabilityKey !== null) {
                $current->setAttributes($this->_countOutcomes($current->id), false);
                $this->_saveSchedule($current);
            }
        });
    }

    private function _refreshRun(RestockRun $run): void
    {
        $this->_withLockedRun($run->id, fn(RestockRun $current) => $this->_saveSchedule($current));
        $run->refresh();
    }

    /**
     * Serialise outcome changes with closing the run. Its totals include recipients whose details may have been removed,
     * with their site for example, so they can only be recounted from the attempts when none are missing. Otherwise only the
     * recipient changing state may add to or subtract from them.
     */
    private function _withLockedRun(int $runId, callable $update): void
    {
        Craft::$app->getDb()->transaction(function() use ($runId, $update) {
            $run = RestockRun::findBySql('SELECT * FROM ' . RestockRun::tableName() . ' WHERE [[id]] = :id FOR UPDATE', [':id' => $runId])->one();

            if ($run) {
                $update($run);
            }
        });
    }

    private function _hasUnfinishedSends(int $runId): bool
    {
        return DeliveryAttempt::find()
            ->where(['runId' => $runId, 'status' => [DeliveryAttemptModel::STATUS_PENDING, DeliveryAttemptModel::STATUS_PROCESSING]])
            ->exists();
    }

    private function _countOutcomes(int $runId): array
    {
        // A large run can have too many attempts to load, so count each subscriber's latest one in the database.
        $outcomes = DeliveryAttempt::findLatest($runId, ['subscriptionId', 'status'])
            ->select(['count' => new Expression('COUNT(*)'), 'attempts.status'])
            ->groupBy(['attempts.status'])
            ->indexBy('status')
            ->column();

        return [
            'sentCount' => (int)($outcomes[DeliveryAttemptModel::STATUS_SENT] ?? 0),
            'failedCount' => (int)($outcomes[DeliveryAttemptModel::STATUS_FAILED] ?? 0),
            'cancelledCount' => (int)($outcomes[DeliveryAttemptModel::STATUS_CANCELLED] ?? 0),
            'unknownCount' => (int)($outcomes[DeliveryAttemptModel::STATUS_UNKNOWN] ?? 0),
        ];
    }

    private function _saveSchedule(RestockRun $run): void
    {
        $run->nextBatchAt = DeliveryAttempt::find()
            ->select('dueAt')
            ->where(['runId' => $run->id, 'status' => DeliveryAttemptModel::STATUS_PENDING])
            ->min('[[dueAt]]');

        // A failure recorded after someone reviewed the notification needs their attention again.
        if ($run->reviewedAt && DeliveryAttempt::find()
            ->where(['runId' => $run->id, 'status' => [DeliveryAttemptModel::STATUS_FAILED, DeliveryAttemptModel::STATUS_UNKNOWN]])
            ->andWhere(['>', 'completedAt', $run->reviewedAt])
            ->exists()) {
            $run->reviewedAt = null;
        }

        $run->save(false);
    }

    private function _triggerAfterComplete(DeliveryAttempt $attempt, RestockRun $run, Subscription $subscription): void
    {
        $this->trigger(self::EVENT_AFTER_COMPLETE_DELIVERY_ATTEMPT, new DeliveryAttemptEvent([
            'attempt' => $attempt,
            'run' => $run,
            'subscription' => $subscription,
        ]));
    }
}
