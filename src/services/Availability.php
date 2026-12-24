<?php
namespace verbb\backinstock\services;

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\RecipientSelectionEvent;
use verbb\backinstock\helpers\RecipientSelection;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\models\Site;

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
        $service = BackInStock::$plugin->getService();
        $variant = $service->getLiveVariant($variantId, $siteId);

        if (!$variant || !$service->isVariantInStock($variant)) {
            $this->_closeUnavailableRun($variantId, $siteId, $variant);

            return null;
        }

        $storeId = $variant->storeId;
        $availabilityKey = RestockRunModel::createAvailabilityKey($variantId, $storeId);
        $now = Db::prepareDateForDb(new DateTime());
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
                'observedStock' => RestockRunModel::observedStockSnapshot($this->_getStoreStock($variant)),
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
            // Read the stock again, because another evaluation may have used a newer figure while this one waited for the
            // lock. Going back to the older one would look like stock being added.
            $variant = $service->getLiveVariant($variantId, $siteId);
            $isAvailable = $variant && $service->isVariantInStock($variant);

            // Another evaluation may have selected recipients or closed the run in the meantime too.
            if ($isAvailable && $run->refresh() && $run->availabilityKey === $availabilityKey) {
                $this->_selectRecipients($run, $variant, $this->_getStoreStock($variant));
            }
        } finally {
            $mutex->release($lockName);
        }

        if (!$isAvailable) {
            $this->_closeUnavailableRun($variantId, $siteId, $variant);

            return null;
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

        // Outside the console and the control panel, Craft leaves disabled sites out, so they appear as nulls in the list.
        foreach ($store ? $stores->getAllSitesForStore($store)->filter() : [] as $site) {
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
                // Disabled sites are nulls in the list unless the request can see them.
                foreach ($stores->getAllSitesForStore($store)->filter() as $site) {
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

    private function _closeUnavailableRun(int $variantId, int $siteId, ?Variant $variant): void
    {
        if ($variant) {
            $this->_closeRun(RestockRunModel::createAvailabilityKey($variantId, $variant->storeId));
        } else {
            $this->_closeHiddenRun($variantId, $siteId);
        }
    }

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
     * A product can sell out while it isn't live, including while it's in the trash, and a run left open then absorbs
     * the next restock. Sites in the same store where the product is still live evaluate the run themselves, so this only
     * acts when none of them can, and never while stock remains, so hiding an in-stock product doesn't start a new restock.
     */
    private function _closeHiddenRun(int $variantId, int $siteId): void
    {
        $stores = Commerce::getInstance()->getStores();
        $store = $stores->getStoreBySiteId($siteId);
        $variant = Variant::find()->id($variantId)->siteId($siteId)->status(null)->trashed(null)->one();

        if (!$store || !$variant) {
            return;
        }

        // Only enabled sites evaluate the run, as `getLiveVariant()` treats a disabled site as unavailable. Craft hides
        // disabled sites from guest requests only, so check the status here. An empty list would query the current site.
        $siteIds = $stores->getAllSitesForStore($store)->filter(fn(?Site $site) => $site?->getEnabled())->pluck('id')->all();
        $isLiveInStore = $siteIds && Variant::find()
            ->id($variantId)
            ->siteId($siteIds)
            ->productStatus(Product::STATUS_LIVE)
            ->exists();

        if ($isLiveInStore || BackInStock::$plugin->getService()->isVariantInStock($variant)) {
            return;
        }

        $this->_closeRun(RestockRunModel::createAvailabilityKey($variantId, $store->id));
    }

    /**
     * Sites in a store share a run, but a translatable custom stock field can hold a different quantity on each. The
     * highest is used whichever site is evaluated, or moving between them would look like stock being added.
     */
    private function _getStoreStock(Variant $variant): ?int
    {
        $service = BackInStock::$plugin->getService();
        $stock = $service->getVariantStock($variant);

        if ($stock === null || trim(BackInStock::$plugin->getSettings()->stockFieldHandle ?? '') === '') {
            return $stock;
        }

        foreach (Commerce::getInstance()->getStores()->getAllSitesForStore($variant->getStore())->filter() as $site) {
            $siteVariant = (int)$site->id === (int)$variant->siteId ? null : $service->getLiveVariant((int)$variant->id, (int)$site->id);

            if ($siteVariant && $service->isVariantInStock($siteVariant)) {
                $stock = max($stock, $service->getVariantStock($siteVariant));
            }
        }

        return $stock;
    }

    /**
     * Subscribers holding a place in the run: those whose latest attempt is still due, finished, or cancelled for a reason
     * that keeps the place.
     */
    private function _heldPlacesQuery(RestockRun $run): ActiveQuery
    {
        return DeliveryAttempt::findLatest($run->id, ['subscriptionId', 'status', 'errorCode'])
            ->select(['attempts.subscriptionId'])
            // Written out so an attempt with no error code still counts as holding its place.
            ->andWhere(['or',
                ['not', ['attempts.status' => DeliveryAttemptModel::STATUS_CANCELLED]],
                ['attempts.errorCode' => null],
                ['not in', 'attempts.errorCode', DeliveryAttemptModel::PLACE_RELEASING_CANCELS],
            ]);
    }

    /**
     * A site moved to another store reads that store's stock and prices, so only sites still in the run's store count.
     */
    private function _getLiveSiteIds(RestockRun $run, ActiveQuery $subscriptionQuery): array
    {
        $siteIds = (clone $subscriptionQuery)->select('siteId')->distinct()->column();

        return array_values(array_filter($siteIds, fn($siteId) => BackInStock::$plugin->getService()->getLiveVariant((int)$run->variantId, (int)$siteId)?->storeId === (int)$run->storeId));
    }

    private function _selectRecipients(RestockRun $run, Variant $variant, ?int $stock): void
    {
        $settings = BackInStock::$plugin->getSettings();
        $waitingQuery = Subscription::find()
            ->where([
                'variantId' => $run->variantId,
                'storeId' => $run->storeId,
                'state' => SubscriptionModel::STATE_ACTIVE,
            ]);
        $eligibleQuery = clone $waitingQuery;

        // Subscribers on a site without the product can't be sent anything yet, so they shouldn't use up stock-matched places.
        // Requests from a site since moved to another store stay with this one, but aren't notified from it.
        $eligibleQuery->andWhere(['siteId' => $this->_getLiveSiteIds($run, $eligibleQuery)]);

        // Selected subscribers stay active until delivery, so exclude those holding a place or repeat evaluations count
        // them twice. A subscriber whose place was released can be selected again while they're still waiting.
        $heldPlaces = $this->_heldPlacesQuery($run);
        $eligibleQuery->andWhere(['not in', 'id', $heldPlaces]);
        $eligibleCount = (int)$eligibleQuery->count();
        $alreadySelected = (int)(clone $heldPlaces)->count();

        $observedStock = RestockRunModel::observedStockSnapshot($stock);

        // Used places belong to subscribers who still hold one, so those released since can't be counted as used as well.
        $run->usedPlaces = min((int)$run->usedPlaces, $alreadySelected);

        // Subscribers already told can outnumber what's left once some of it sells. When stock is added, the places beyond
        // what was left are counted as used, or the new units would be held for units that have already gone.
        if ($observedStock !== null && $run->observedStock !== null && $observedStock > (int)$run->observedStock) {
            $previousCapacity = RecipientSelection::stockCapacity((int)$run->observedStock, (int)$run->subscribersPerUnit, $run->usedPlaces);
            $run->usedPlaces += max(0, $alreadySelected - $previousCapacity);
        }

        // Saved together and before anyone is selected, so an interrupted evaluation doesn't count the same stock twice.
        $run->observedStock = $observedStock;
        $run->save(false);

        // Everyone selected so far, including those whose place was released. Each has one first attempt, but deleting a
        // subscription, such as with its site, deletes its attempts too, so the stored total can be higher than what's left.
        $everSelected = DeliveryAttempt::find()->select('subscriptionId')->where(['runId' => $run->id, 'attemptNumber' => 1]);
        $selectedCount = max((int)$run->selectedCount, (int)(clone $everSelected)->count());

        // Only used to report how many were waiting, so it includes subscribers on the store's sites without the product.
        // Read from the database, because Craft leaves disabled sites out of a store's site list for guests.
        $storeSiteIds = (new Query())->select('siteId')->from('{{%commerce_site_stores}}')->where(['storeId' => $run->storeId]);

        // Everyone selected was waiting too. Add only waiting subscribers who were never selected, so someone selected again
        // isn't counted twice.
        $waitingCount = $selectedCount + (int)$waitingQuery->andWhere(['in', 'siteId', $storeSiteIds])->andWhere(['not in', 'id', $everSelected])->count();
        $selectionLimit = RecipientSelection::selectionLimit(
            $run->notificationPolicy,
            $stock !== null,
            $stock ?? 0,
            (int)$run->subscribersPerUnit,
            $eligibleCount,
            $alreadySelected,
            (int)$run->usedPlaces,
        );
        $run->eligibleCount = max((int)$run->eligibleCount, $waitingCount);

        if ($selectionLimit === 0) {
            $run->status = $eligibleCount === 0 ? RestockRunModel::STATUS_COMPLETED : RestockRunModel::STATUS_EXHAUSTED;
            $run->save(false);

            return;
        }

        $subscriptions = $eligibleQuery
            ->orderBy(['dateCreated' => SORT_ASC, 'id' => SORT_ASC])
            ->limit($selectionLimit)
            ->all();
        // In UTC, because adding seconds to a date in the site's time zone is an hour out for a batch on the other side of a
        // clock change.
        $now = DateTimeHelper::currentUTCDateTime();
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

            if ($attempt->attemptNumber > 1) {
                if (!BackInStock::$plugin->getDelivery()->addRepeatAttempt($attempt, DeliveryAttemptModel::STATUS_CANCELLED)) {
                    continue;
                }
            } else {
                try {
                    $attempt->save(false);
                } catch (IntegrityException) {
                    continue;
                }

                $selectedCount++;
            }

            BackInStock::$plugin->getDelivery()->queueAttempt((int)$attempt->id, $dueAt->getTimestamp());
            $selectedSubscriptions[] = $subscription;
        }

        // A sell-out closes the run without the lock if selection takes too long. Cancel what was added since, or it would
        // be sent with the next restock.
        if (!RestockRun::find()->where(['id' => $run->id, 'availabilityKey' => $run->availabilityKey])->exists()) {
            if ($run->refresh()) {
                $run->eligibleCount = max((int)$run->eligibleCount, $waitingCount);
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
        $run->refresh();

        if ($selectedSubscriptions) {
            $this->trigger(self::EVENT_AFTER_SELECT_NOTIFICATION_RECIPIENTS, new RecipientSelectionEvent([
                'run' => $run,
                'variant' => $variant,
                'subscriptions' => $selectedSubscriptions,
            ]));
        }
    }
}
