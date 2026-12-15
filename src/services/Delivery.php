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
use craft\db\Query;
use craft\helpers\Db;

use DateTime;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\IntegrityException;

class Delivery extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_AFTER_COMPLETE_DELIVERY_ATTEMPT = 'afterCompleteDeliveryAttempt';

    private const INTERRUPTED_AFTER = 3600;
    private const REQUEUE_AFTER = 900;
    private const RECOVERY_BATCH_SIZE = 500;


    // Public Methods
    // =========================================================================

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

            // A retry can run after the notification has already closed, and closing it again would move its finish time.
            if ($this->_hasEnded($current)) {
                $current->cancelledCount += $cancelled;
            } else {
                // Retention can remove details as soon as this transaction publishes the closed run.
                $current->setAttributes($this->_countOutcomes($current->id), false);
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
        $now = new DateTime();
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

        foreach (RestockRun::find()->where(['id' => array_keys($runIds)])->all() as $run) {
            $this->_refreshRun($run);
        }

        foreach ($interrupted as $attempt) {
            $run = RestockRun::findOne($attempt->runId);
            $subscription = Subscription::findOne($attempt->subscriptionId);

            if ($run && $subscription) {
                $this->_triggerAfterComplete($attempt, $run, $subscription);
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


    // Private Methods
    // =========================================================================

    private function _complete(DeliveryAttempt $attempt, string $status, ?string $code, ?string $message): void
    {
        $this->_withLockedRun($attempt->runId, function(RestockRun $run) use ($attempt, $status, $code, $message) {
            // A late worker can complete an attempt already recorded as unconfirmed by recovery.
            $previous = DeliveryAttempt::find()->select('status')->where(['id' => $attempt->id])->scalar();

            if (!in_array($previous, [DeliveryAttemptModel::STATUS_PROCESSING, DeliveryAttemptModel::STATUS_UNKNOWN], true)) {
                return;
            }

            $attempt->status = $status;
            $attempt->completedAt = Db::prepareDateForDb(new DateTime());
            $attempt->errorCode = $code;
            $attempt->errorMessage = $message ? mb_substr($message, 0, 1024) : null;
            $attempt->save(false);

            if ($this->_hasEnded($run) && $previous !== $status) {
                if ($previous === DeliveryAttemptModel::STATUS_UNKNOWN) {
                    $run->unknownCount = max(0, $run->unknownCount - 1);
                }

                $run->{$status . 'Count'}++;
                $run->save(false);
            }
        });
    }

    private function _scheduleRetry(DeliveryAttempt $attempt, ?int $delay = null): bool
    {
        $attemptNumber = $attempt->attemptNumber + 1;
        $delay ??= 60 * (2 ** ($attemptNumber - 2));
        $retry = new DeliveryAttempt([
            'runId' => $attempt->runId,
            'subscriptionId' => $attempt->subscriptionId,
            'attemptNumber' => $attemptNumber,
            'status' => DeliveryAttemptModel::STATUS_PENDING,
            'dueAt' => Db::prepareDateForDb((new DateTime())->modify("+$delay seconds")),
        ]);

        // The unique attempt number stops a double-clicked retry from queueing two sends.
        try {
            $this->_withLockedRun($attempt->runId, function(RestockRun $run) use ($retry) {
                $retry->save(false);

                if ($this->_hasEnded($run)) {
                    $run->failedCount = max(0, $run->failedCount - 1);
                    $run->save(false);
                }
            });
        } catch (IntegrityException) {
            return false;
        }

        if ($retry->getIsNewRecord()) {
            return false;
        }

        Craft::$app->getQueue()->delay($delay)->push(new DeliverAttemptJob(['attemptId' => $retry->id]));

        return true;
    }

    /**
     * Filters in the database, because a large run can have more attempts than a CP request can load.
     */
    private function _retryableAttemptsQuery(RestockRun $run): ActiveQuery
    {
        $latestAttemptNumbers = (new Query())
            ->select(['subscriptionId', 'attemptNumber' => new Expression('MAX([[attemptNumber]])')])
            ->from(DeliveryAttempt::tableName())
            ->where(['runId' => $run->id])
            ->groupBy(['subscriptionId']);

        return DeliveryAttempt::find()
            ->alias('attempts')
            ->select(['attempts.*'])
            ->innerJoin(['latest' => $latestAttemptNumbers], '[[latest.subscriptionId]] = [[attempts.subscriptionId]] AND [[latest.attemptNumber]] = [[attempts.attemptNumber]]')
            ->innerJoin(['subscriptions' => Subscription::tableName()], '[[subscriptions.id]] = [[attempts.subscriptionId]]')
            ->where([
                'attempts.runId' => $run->id,
                'attempts.status' => DeliveryAttemptModel::STATUS_FAILED,
                'subscriptions.state' => SubscriptionModel::STATE_ACTIVE,
            ])
            ->orderBy(['attempts.subscriptionId' => SORT_ASC]);
    }

    private function _refreshRun(RestockRun $run): void
    {
        // Counting a large run takes a while, so it happens before the lock rather than holding up other sends.
        $outcomes = $this->_hasEnded($run) ? null : $this->_countOutcomes($run->id);

        $this->_withLockedRun($run->id, function(RestockRun $current) use ($outcomes) {
            if ($outcomes !== null && !$this->_hasEnded($current)) {
                $current->setAttributes($outcomes, false);
            }

            $this->_saveSchedule($current);
        });
        $run->refresh();
    }

    /**
     * Serialise outcome changes with closing the run. Once closed, its totals include recipients whose details
     * may have been removed. Only the recipient changing state may add to or subtract from those totals.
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

    /**
     * Retention only keeps a run's details while it has an availability key, so that decides whether its totals can
     * still be recounted from the attempts.
     */
    private function _hasEnded(RestockRun $run): bool
    {
        return $run->availabilityKey === null;
    }

    private function _countOutcomes(int $runId): array
    {
        // This runs after every send, so count each subscriber's latest attempt in the database rather than loading
        // the whole run each time. The unique attempt number gives exactly one latest attempt per subscriber.
        $latestAttemptNumbers = (new Query())
            ->select(['subscriptionId', 'attemptNumber' => new Expression('MAX([[attemptNumber]])')])
            ->from(DeliveryAttempt::tableName())
            ->where(['runId' => $runId])
            ->groupBy(['subscriptionId']);
        $outcomes = (new Query())
            ->select(['attempts.status', 'count' => new Expression('COUNT(*)')])
            ->from(['attempts' => DeliveryAttempt::tableName()])
            ->innerJoin(['latest' => $latestAttemptNumbers], '[[latest.subscriptionId]] = [[attempts.subscriptionId]] AND [[latest.attemptNumber]] = [[attempts.attemptNumber]]')
            ->where(['attempts.runId' => $runId])
            ->groupBy(['attempts.status'])
            ->pairs();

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
