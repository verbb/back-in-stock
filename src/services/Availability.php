<?php
namespace verbb\backinstock\services;

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\RecipientSelectionEvent;
use verbb\backinstock\helpers\RecipientSelection;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\DeliverAttempt;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\Db;

use DateTime;
use Throwable;
use yii\db\ActiveQuery;
use yii\db\Expression;
use yii\db\IntegrityException;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;

class Availability extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_AFTER_SELECT_NOTIFICATION_RECIPIENTS = 'afterSelectNotificationRecipients';

    private const SELECTION_MUTEX_PREFIX = 'back-in-stock:select-recipients:';
    private const SELECTION_LOCK_TIMEOUT = 60;
    private const SELECTION_RETRY_DELAY = 30;
    private const REFILL_CACHE_PREFIX = 'back-in-stock:refill:';
    private const REFILL_DELAY = 30;


    // Public Methods
    // =========================================================================

    public function evaluate(int $variantId, int $siteId): ?RestockRun
    {
        $variant = BackInStock::$plugin->getService()->getLiveVariant($variantId, $siteId);

        if (!$variant) {
            $this->_closeHiddenRun($variantId, $siteId);

            return null;
        }

        $storeId = $variant->storeId;
        $availabilityKey = RestockRunModel::createAvailabilityKey($variantId, $storeId);
        $now = Db::prepareDateForDb(new DateTime());

        if (!BackInStock::$plugin->getService()->isVariantInStock($variant)) {
            $this->_closeRun($availabilityKey);

            return null;
        }

        $stock = BackInStock::$plugin->getService()->getVariantStock($variant);
        $observedStock = RestockRunModel::observedStockSnapshot($stock);
        $run = RestockRun::findOne(['availabilityKey' => $availabilityKey]);

        if (!$run) {
            // Only record availability someone is waiting for, or every in-stock variant would fill Activity with empty runs.
            $hasWaitingSubscribers = Subscription::find()
                ->where(['variantId' => $variantId, 'storeId' => $storeId, 'state' => SubscriptionModel::STATE_ACTIVE])
                ->exists();

            if (!$hasWaitingSubscribers) {
                return null;
            }

            $settings = BackInStock::$plugin->getSettings();
            $run = new RestockRun([
                'variantId' => $variantId,
                'storeId' => $storeId,
                'status' => RestockRunModel::STATUS_OPEN,
                'availabilityKey' => $availabilityKey,
                'observedStock' => $observedStock,
                'notificationPolicy' => $settings->notificationPolicy,
                'subscribersPerUnit' => $settings->subscribersPerUnit,
                'openedAt' => $now,
                'lastEvaluatedAt' => $now,
            ]);

            try {
                $run->save(false);
            } catch (IntegrityException) {
                $run = RestockRun::findOne(['availabilityKey' => $availabilityKey]);
            }
        }

        if (!$run) {
            return null;
        }

        $run->observedStock = $observedStock;
        $run->lastEvaluatedAt = $now;
        $run->save(false);

        // Each inventory change queues an evaluation per subscribed site, so parallel queue workers can evaluate the
        // same run at once. Selection counts the run's places and then fills them, so it must not overlap.
        $mutex = Craft::$app->getMutex();
        $lockName = self::SELECTION_MUTEX_PREFIX . $availabilityKey;

        if (!$mutex->acquire($lockName, self::SELECTION_LOCK_TIMEOUT)) {
            // Still busy after the wait, so try again shortly rather than lose this stock reading.
            BackInStock::warning("Could not lock restock run $run->id for recipient selection. Evaluation requeued.");
            Craft::$app->getQueue()->delay(self::SELECTION_RETRY_DELAY)->push(new EvaluateAvailability([
                'variantId' => $variantId,
                'siteId' => $siteId,
            ]));

            return $run;
        }

        try {
            // Another evaluation may have selected recipients or closed the run while this one waited for the lock.
            if ($run->refresh() && $run->availabilityKey === $availabilityKey) {
                $this->_selectRecipients($run, $variant, $stock);
            }
        } finally {
            $mutex->release($lockName);
        }

        return $run;
    }

    /**
     * Queues an evaluation of an open restock, so a place released by a cancelled send goes to the next waiting
     * subscriber. One site where the variant is live is enough, because selection covers every live site in the store.
     */
    public function queueRunEvaluation(RestockRun $run): void
    {
        // Only a stock-matched limit leaves anyone waiting for a place. Without tracked stock, everyone is selected.
        if (!$run->availabilityKey || $run->notificationPolicy !== Settings::NOTIFICATION_POLICY_STOCK_MATCHED || $run->observedStock === null) {
            return;
        }

        // A product disabled or a batch of requests expired can cancel many sends at once. One delayed evaluation sees
        // every place released before it runs, so later cancels in the window don't queue another.
        if (!Craft::$app->getCache()->add(self::REFILL_CACHE_PREFIX . $run->id, true, self::REFILL_DELAY)) {
            return;
        }

        $stores = Commerce::getInstance()->getStores();
        $store = $stores->getStoreById((int)$run->storeId);

        foreach ($store ? $stores->getAllSitesForStore($store) : [] as $site) {
            if (BackInStock::$plugin->getService()->getLiveVariant((int)$run->variantId, (int)$site->id)) {
                Craft::$app->getQueue()->delay(self::REFILL_DELAY)->push(new EvaluateAvailability([
                    'variantId' => (int)$run->variantId,
                    'siteId' => (int)$site->id,
                ]));

                return;
            }
        }
    }

    /**
     * Closes a restock that was seen to sell out, unless it has already closed.
     */
    public function closeSoldOutRun(int $runId): void
    {
        $run = RestockRun::findOne($runId);

        if ($run?->availabilityKey) {
            $this->_closeRun($run->availabilityKey, $run->id);
        }
    }

    public function reconcile(): array
    {
        $subscriptions = Subscription::find()
            ->select(['variantId', 'siteId'])
            ->where(['state' => SubscriptionModel::STATE_ACTIVE])
            ->groupBy(['variantId', 'siteId'])
            ->asArray()
            ->all();
        $openRuns = RestockRun::find()
            ->select(['variantId', 'storeId'])
            ->where(['not', ['availabilityKey' => null]])
            ->asArray()
            ->all();
        $stores = Commerce::getInstance()->getStores();
        $targets = [];

        foreach ($subscriptions as $subscription) {
            $targets[$subscription['variantId'] . ':' . $subscription['siteId']] = [(int)$subscription['variantId'], (int)$subscription['siteId']];
        }

        // A run with nobody left waiting still has to close when its store sells out, as on the inventory event path.
        foreach ($openRuns as $openRun) {
            $store = $stores->getStoreById((int)$openRun['storeId']);

            if ($store) {
                foreach ($stores->getAllSitesForStore($store) as $site) {
                    $targets[$openRun['variantId'] . ':' . $site->id] = [(int)$openRun['variantId'], (int)$site->id];
                }
            }
        }

        $variantIds = [];
        $runIds = [];

        // Each site is evaluated, but sites of one store share a run, so count distinct variants and runs rather than evaluations.
        foreach ($targets as [$variantId, $siteId]) {
            $run = $this->evaluate($variantId, $siteId);
            $variantIds[$variantId] = true;

            if ($run) {
                $runIds[$run->id] = true;
            }
        }

        return ['evaluated' => count($variantIds), 'runs' => count($runIds)];
    }


    // Private Methods
    // =========================================================================

    private function _closeRun(string $availabilityKey, ?int $runId = null): void
    {
        $now = Db::prepareDateForDb(new DateTime());

        // Take the selection lock so a selection that began before the sell-out can't add sends after the run closes.
        // Close anyway if it stays busy, as leaving the run open would let it absorb the next restock.
        $mutex = Craft::$app->getMutex();
        $lockName = self::SELECTION_MUTEX_PREFIX . $availabilityKey;
        $locked = $mutex->acquire($lockName, self::SELECTION_LOCK_TIMEOUT);

        try {
            foreach (RestockRun::find()->where(['availabilityKey' => $availabilityKey])->andFilterWhere(['id' => $runId])->all() as $run) {
                $run->lastEvaluatedAt = $now;
                BackInStock::$plugin->getDelivery()->closeSoldOutRun($run);
            }
        } finally {
            if ($locked) {
                $mutex->release($lockName);
            }
        }
    }

    /**
     * A product can sell out while it isn't live, and a run left open then absorbs the next restock. Sites in the same
     * store where the product is still live evaluate the run themselves, so this only acts when none of them can, and
     * never while stock remains, so hiding an in-stock product doesn't start a new restock.
     */
    private function _closeHiddenRun(int $variantId, int $siteId): void
    {
        $stores = Commerce::getInstance()->getStores();
        $store = $stores->getStoreBySiteId($siteId);
        $variant = Variant::find()->id($variantId)->siteId($siteId)->status(null)->one();

        if (!$store || !$variant) {
            return;
        }

        $isLiveInStore = Variant::find()
            ->id($variantId)
            ->siteId($stores->getAllSitesForStore($store)->pluck('id')->all())
            ->productStatus(Product::STATUS_LIVE)
            ->exists();

        if ($isLiveInStore || BackInStock::$plugin->getService()->isVariantInStock($variant)) {
            return;
        }

        $this->_closeRun(RestockRunModel::createAvailabilityKey($variantId, $store->id));
    }

    /**
     * Subscribers holding a place in the run: those whose latest attempt is still due, finished, or cancelled for a reason
     * that keeps the place. The unique attempt number gives exactly one latest attempt per subscriber.
     */
    private function _heldPlacesQuery(RestockRun $run): Query
    {
        $latestAttemptNumbers = (new Query())
            ->select(['subscriptionId', 'attemptNumber' => new Expression('MAX([[attemptNumber]])')])
            ->from(DeliveryAttempt::tableName())
            ->where(['runId' => $run->id])
            ->groupBy(['subscriptionId']);

        return (new Query())
            ->select(['attempts.subscriptionId'])
            ->from(['attempts' => DeliveryAttempt::tableName()])
            ->innerJoin(['latest' => $latestAttemptNumbers], '[[latest.subscriptionId]] = [[attempts.subscriptionId]] AND [[latest.attemptNumber]] = [[attempts.attemptNumber]]')
            ->where(['attempts.runId' => $run->id])
            // Written out so an attempt with no error code still counts as holding its place.
            ->andWhere(['or',
                ['not', ['attempts.status' => DeliveryAttemptModel::STATUS_CANCELLED]],
                ['attempts.errorCode' => null],
                ['not in', 'attempts.errorCode', DeliveryAttemptModel::PLACE_RELEASING_CANCELS],
            ]);
    }

    private function _getLiveSiteIds(int $variantId, ActiveQuery $subscriptionQuery): array
    {
        $siteIds = (clone $subscriptionQuery)->select('siteId')->distinct()->column();

        return array_values(array_filter($siteIds, fn($siteId) => BackInStock::$plugin->getService()->getLiveVariant($variantId, (int)$siteId) !== null));
    }

    private function _selectRecipients(RestockRun $run, Variant $variant, ?int $stock): void
    {
        $settings = BackInStock::$plugin->getSettings();
        $eligibleQuery = Subscription::find()
            ->where([
                'variantId' => $run->variantId,
                'storeId' => $run->storeId,
                'state' => SubscriptionModel::STATE_ACTIVE,
            ]);

        // Subscribers on a site without the product can't be sent anything yet, so they shouldn't use up stock-matched places.
        $eligibleQuery->andWhere(['siteId' => $this->_getLiveSiteIds($run->variantId, $eligibleQuery)]);

        // Selected subscribers stay active until delivery, so exclude those holding a place or repeat evaluations count
        // them twice. A subscriber whose place was released can be selected again while they're still waiting.
        $heldPlaces = $this->_heldPlacesQuery($run);
        $eligibleQuery->andWhere(['not in', 'id', $heldPlaces]);
        $eligibleCount = (int)$eligibleQuery->count();
        $alreadySelected = (int)(clone $heldPlaces)->count();
        $selectionLimit = RecipientSelection::selectionLimit(
            $run->notificationPolicy,
            $stock !== null,
            $stock ?? 0,
            (int)$run->subscribersPerUnit,
            $eligibleCount,
            $alreadySelected,
        );
        $run->eligibleCount = max((int)$run->eligibleCount, $eligibleCount + $alreadySelected);

        if ($selectionLimit === 0) {
            $run->status = $eligibleCount === 0 ? RestockRunModel::STATUS_COMPLETED : RestockRunModel::STATUS_EXHAUSTED;
            $run->save(false);

            return;
        }

        $subscriptions = $eligibleQuery
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($selectionLimit)
            ->all();
        $now = new DateTime();
        $selectedSubscriptions = [];

        // Attempt numbers are unique per subscriber in a run, so a subscriber selected again continues their numbering.
        $nextAttemptNumbers = (new Query())
            ->select(['subscriptionId', 'attemptNumber' => new Expression('MAX([[attemptNumber]]) + 1')])
            ->from(DeliveryAttempt::tableName())
            ->where(['runId' => $run->id, 'subscriptionId' => array_map(fn(Subscription $subscription) => $subscription->id, $subscriptions)])
            ->groupBy(['subscriptionId'])
            ->pairs();

        foreach ($subscriptions as $index => $subscription) {
            $batch = intdiv($alreadySelected + $index, $settings->batchSize);
            $dueAt = (clone $now)->modify('+' . ($batch * $settings->batchDelay) . ' seconds');
            $attempt = new DeliveryAttempt([
                'runId' => $run->id,
                'subscriptionId' => $subscription->id,
                'attemptNumber' => (int)($nextAttemptNumbers[$subscription->id] ?? 1),
                'status' => DeliveryAttemptModel::STATUS_PENDING,
                'dueAt' => Db::prepareDateForDb($dueAt),
            ]);

            try {
                $attempt->save(false);
            } catch (IntegrityException) {
                continue;
            }

            $delay = max(0, $dueAt->getTimestamp() - time());
            Craft::$app->getQueue()->delay($delay)->push(new DeliverAttempt(['attemptId' => $attempt->id]));
            $selectedSubscriptions[] = $subscription;
        }

        $selectedCount = (int)DeliveryAttempt::find()
            ->where(['runId' => $run->id, 'attemptNumber' => 1])
            ->count();

        // A sell-out closes the run without the lock if selection takes too long. Cancel what was added since, or it would
        // be sent with the next restock.
        if (!RestockRun::find()->where(['id' => $run->id, 'availabilityKey' => $run->availabilityKey])->exists()) {
            if ($run->refresh()) {
                $run->eligibleCount = max((int)$run->eligibleCount, $eligibleCount + $alreadySelected);
                $run->selectedCount = $selectedCount;
                BackInStock::$plugin->getDelivery()->closeSoldOutRun($run);
            }

            return;
        }

        $run->selectedCount = $selectedCount;
        $run->status = (int)$this->_heldPlacesQuery($run)->count() >= $eligibleCount + $alreadySelected ? RestockRunModel::STATUS_COMPLETED : RestockRunModel::STATUS_EXHAUSTED;
        $run->nextBatchAt = DeliveryAttempt::find()
            ->select('dueAt')
            ->where(['runId' => $run->id, 'status' => DeliveryAttemptModel::STATUS_PENDING])
            ->min('[[dueAt]]');
        $run->save(false);

        if ($selectedSubscriptions) {
            $this->trigger(self::EVENT_AFTER_SELECT_NOTIFICATION_RECIPIENTS, new RecipientSelectionEvent([
                'run' => $run,
                'variant' => $variant,
                'subscriptions' => $selectedSubscriptions,
            ]));
        }
    }
}
