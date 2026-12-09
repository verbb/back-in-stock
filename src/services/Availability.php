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
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use Craft;
use craft\base\Component;
use craft\helpers\Db;

use DateTime;
use Throwable;
use yii\db\ActiveQuery;
use yii\db\IntegrityException;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;

class Availability extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_AFTER_SELECT_NOTIFICATION_RECIPIENTS = 'afterSelectNotificationRecipients';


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

        $this->_selectRecipients($run, $variant, $stock);

        return $run;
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

        $evaluated = 0;
        $runs = 0;

        foreach ($targets as [$variantId, $siteId]) {
            $run = $this->evaluate($variantId, $siteId);
            $evaluated++;
            $runs += (int)($run !== null);
        }

        return ['evaluated' => $evaluated, 'runs' => $runs];
    }


    // Private Methods
    // =========================================================================

    private function _closeRun(string $availabilityKey): void
    {
        $now = Db::prepareDateForDb(new DateTime());

        foreach (RestockRun::find()->where(['availabilityKey' => $availabilityKey])->all() as $run) {
            $run->lastEvaluatedAt = $now;
            BackInStock::$plugin->getDelivery()->closeSoldOutRun($run);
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

        // Selected subscribers stay active until delivery, so exclude them or repeat evaluations count them twice.
        $eligibleQuery->andWhere(['not in', 'id', DeliveryAttempt::find()->select('subscriptionId')->where(['runId' => $run->id])]);
        $eligibleCount = (int)$eligibleQuery->count();
        $alreadySelected = (int)DeliveryAttempt::find()
            ->where(['runId' => $run->id, 'attemptNumber' => 1])
            ->count();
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

        foreach ($subscriptions as $index => $subscription) {
            $batch = intdiv($alreadySelected + $index, $settings->batchSize);
            $dueAt = (clone $now)->modify('+' . ($batch * $settings->batchDelay) . ' seconds');
            $attempt = new DeliveryAttempt([
                'runId' => $run->id,
                'subscriptionId' => $subscription->id,
                'attemptNumber' => 1,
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

        $run->selectedCount = (int)DeliveryAttempt::find()
            ->where(['runId' => $run->id, 'attemptNumber' => 1])
            ->count();
        $run->status = $run->selectedCount >= $eligibleCount + $alreadySelected ? RestockRunModel::STATUS_COMPLETED : RestockRunModel::STATUS_EXHAUSTED;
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
