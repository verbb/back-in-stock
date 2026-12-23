<?php
namespace verbb\backinstock\controllers;

use verbb\backinstock\BackInStock;
use verbb\backinstock\helpers\RecipientSelection;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use Craft;
use craft\db\FixedOrderExpression;
use craft\db\Query;
use craft\helpers\AdminTable;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use craft\i18n\Locale;
use craft\models\Site;
use craft\web\Controller;

use Collator;
use DateTime;
use yii\base\InvalidConfigException;
use yii\db\Expression;
use yii\web\BadRequestHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\models\ProductType;
use craft\commerce\Plugin as Commerce;

class DashboardController extends Controller
{
    // Constants
    // =========================================================================

    // ID columns are signed 32-bit integers. PostgreSQL rejects a value outside that range with a database error
    // instead of matching nothing, so request IDs outside it are treated as IDs that don't exist.
    private const MAX_ID = 2147483647;

    private const MIN_ID = -2147483648;

    private const PRODUCT_DETAIL_PAGE_SIZE = 50;

    private const PRODUCT_TABLE_PAGE_SIZE = 100;


    // Public Methods
    // =========================================================================

    public function bindActionParams($action, $params): array
    {
        $args = parent::bindActionParams($action, $params);

        // URL rules only check that route IDs are digits, and the table actions take theirs from the action URL's query,
        // where Yii accepts any integer, including negative ones.
        foreach (['variantId' => 'Product demand not found.', 'runId' => 'Run not found.'] as $name => $message) {
            $id = $this->actionParams[$name] ?? null;

            if (is_int($id) && ($id > self::MAX_ID || $id < self::MIN_ID)) {
                throw new NotFoundHttpException(Craft::t('craft-commerce-back-in-stock', $message));
            }
        }

        return $args;
    }

    public function actionOverview(): Response
    {
        $this->_requireDashboardAccess();

        // With no requests or restocks the Overview is a one page empty state. Restock runs outlive purged requests, so a
        // store that has had a restock keeps its normal Overview, but one whose only requests were removed by retention
        // before any restock sees this page again, which has nothing else to show.
        if (!Subscription::find()->exists() && !RestockRun::find()->exists()) {
            return $this->renderTemplate('craft-commerce-back-in-stock/overview', [
                'firstRun' => true,
            ]);
        }

        $reviewCounts = $this->_reviewCounts();
        $counts = $this->_dashboardCounts($reviewCounts);
        $reviewVariantIds = array_keys($reviewCounts);

        // A single affected variant opens its filtered Activity directly instead of a one-row product list.
        $reviewUrl = count($reviewVariantIds) === 1
            ? UrlHelper::cpUrl("back-in-stock/products/{$reviewVariantIds[0]}/activity", ['attention' => 1])
            : UrlHelper::cpUrl('back-in-stock/products', ['attention' => 1, 'sort' => 'recent']);

        return $this->renderTemplate('craft-commerce-back-in-stock/overview', [
            'counts' => $counts,
            'reviewUrl' => $reviewUrl,
            'products' => $this->_productRows(true, 0, 8),
            'activity' => $this->_activityData(1, 8, withTotals: false)['entries'],
        ]);
    }

    public function actionOverviewRedirect(): Response
    {
        $this->_requireDashboardAccess();

        // Craft's path param would route the target back here when the script name is omitted from URLs.
        return $this->redirect(UrlHelper::cpUrl('back-in-stock', $this->request->getQueryParamsWithoutPath()));
    }

    public function actionProducts(): Response
    {
        $this->_requireDashboardAccess();
        $demand = $this->request->getQueryParam('demand', 'all');
        $demand = in_array($demand, ['active', 'past', 'all'], true) ? $demand : 'all';
        $search = trim((string)$this->request->getQueryParam('search', ''));
        $typeId = max(0, (int)$this->request->getQueryParam('productType', 0));
        $sort = $this->request->getQueryParam('sort') === 'recent' ? 'recent' : 'waiting';
        $attention = (bool)$this->request->getQueryParam('attention');

        return $this->renderTemplate('craft-commerce-back-in-stock/products', [
            'demand' => $demand,
            'search' => $search,
            'productType' => $typeId,
            'sort' => $sort,
            'attention' => $attention,
            'productTypes' => \craft\commerce\Plugin::getInstance()->getProductTypes()->getAllProductTypes(),
        ]);
    }

    public function actionProductTable(): Response
    {
        $this->_requireDashboardAccess();
        $this->requireAcceptsJson();

        $page = $this->_getPositiveIntegerParam('page', 1);
        $pageSize = min($this->_getPositiveIntegerParam('per_page', self::PRODUCT_TABLE_PAGE_SIZE), self::PRODUCT_TABLE_PAGE_SIZE);
        $demand = $this->request->getParam('demand', 'all');
        $demand = in_array($demand, ['active', 'past', 'all'], true) ? $demand : 'all';
        $search = trim((string)$this->request->getParam('search', ''));
        $typeId = max(0, (int)$this->request->getParam('productType', 0));
        $attention = filter_var($this->request->getParam('attention', false), FILTER_VALIDATE_BOOLEAN);
        $defaultSort = $this->request->getParam('sortMode') === 'recent' ? 'recent' : 'waiting';
        [$sort, $sortDirection] = $this->_productTableSort($this->request->getParam('sort'), $defaultSort);
        $data = $this->_productActivityData($demand, $search, $typeId, $sort, $page, $pageSize, $attention, $sortDirection);
        $formatter = Craft::$app->getFormatter();
        $reviewCounts = $this->_reviewCounts(array_column($data['products'], 'variantId'));
        $stockLabels = $this->_stockLabels(array_column($data['products'], 'variant', 'variantId'));
        $tableData = [];

        foreach ($data['products'] as $product) {
            $variant = $product['variant'];
            $commerceProduct = $variant?->getOwner();
            $commerceProduct = $commerceProduct instanceof Product ? $commerceProduct : null;
            $productTitle = $commerceProduct?->title ?? $variant?->title ?? Craft::t('craft-commerce-back-in-stock', 'Variant #{id}', ['id' => $product['variantId']]);
            $title = $commerceProduct && $variant->title !== $commerceProduct->title ? "$productTitle → {$variant->title}" : $productTitle;
            $detailParams = $product['matchingSubscriberCount'] ? ['search' => $search] : ($product['activeCount'] ? [] : ['state' => 'all']);
            $latestRequest = $product['lastSubscriptionAt'] ? DateTimeHelper::toDateTime($product['lastSubscriptionAt']) : null;
            $review = $reviewCounts[$product['variantId']] ?? null;

            // Rows that need review open the filtered Activity, where the affected notification is listed.
            $url = $review && !$product['matchingSubscriberCount']
                ? UrlHelper::cpUrl("back-in-stock/products/{$product['variantId']}/activity", ['attention' => 1])
                : UrlHelper::cpUrl("back-in-stock/products/{$product['variantId']}", $detailParams);

            $tableData[] = [
                'id' => $product['variantId'],
                'title' => $title,
                'url' => $url,
                'review' => $review ? [
                    'label' => Craft::t('craft-commerce-back-in-stock', '{count, plural, =1{# needs review} other{# need review}}', ['count' => $review['failed'] + $review['unknown']]),
                    'status' => $review['failed'] ? 'red' : 'orange',
                ] : null,
                'productType' => $commerceProduct ? Craft::t('site', $commerceProduct->getType()->name) : '—',
                'sku' => $variant?->sku ?: '—',
                'stock' => $stockLabels[$product['variantId']],
                'waiting' => $product['activeCount'],
                'latestRequest' => $latestRequest ? $formatter->asDatetime($latestRequest, Locale::LENGTH_SHORT) : '—',
            ];
        }

        return $this->asJson([
            'pagination' => AdminTable::paginationLinks($data['page'], $data['total'], $data['pageSize']),
            'data' => $tableData,
        ]);
    }

    public function actionProduct(int $variantId): Response
    {
        return $this->_productDetailResponse($variantId, 'subscriptions');
    }

    public function actionProductActivity(int $variantId): Response
    {
        return $this->_productDetailResponse($variantId, 'activity');
    }

    public function actionSubscriptionTable(int $variantId): Response
    {
        $this->_requireDashboardAccess();
        $this->requireAcceptsJson();

        $this->_requireProductDetailVariant($variantId);

        $page = $this->_getPositiveIntegerParam('page', 1);
        $pageSize = min($this->_getPositiveIntegerParam('per_page', self::PRODUCT_DETAIL_PAGE_SIZE), self::PRODUCT_DETAIL_PAGE_SIZE);
        $search = trim((string)$this->request->getParam('search', ''));
        $state = $this->_subscriptionState($this->request->getParam('state'));
        $showSite = count(Craft::$app->getSites()->getAllSites()) > 1;
        [$sort, $sortDirection] = $this->_subscriptionTableSort($this->request->getParam('sort'), $showSite);
        $query = Subscription::find()->where(['variantId' => $variantId]);

        if ($state) {
            $query->andWhere(['state' => $state]);
        }

        if ($search !== '') {
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ILIKE' : 'LIKE';
            $query->andWhere([$like, 'email', '%' . str_replace(' ', '%', $search) . '%', false]);
        }

        $direction = $sortDirection === 'asc' ? SORT_ASC : SORT_DESC;
        $query->orderBy($sort === 'siteId' ? [$this->_siteNameOrder($direction), 'id' => SORT_ASC] : [$sort => $direction, 'id' => SORT_ASC]);
        $total = (int)$query->count();
        $pageCount = max(1, (int)ceil($total / $pageSize));
        $page = min($page, $pageCount);
        $subscriptions = $query
            ->offset(($page - 1) * $pageSize)
            ->limit($pageSize)
            ->all();
        $sites = $showSite ? Craft::$app->getSites()->getAllSites() : [];
        $sitesById = [];

        foreach ($sites as $site) {
            $sitesById[$site->id] = $site;
        }

        $formatter = Craft::$app->getFormatter();
        $canManage = Craft::$app->getUser()->checkPermission(BackInStock::PERMISSION_MANAGE_SUBSCRIPTIONS);
        $tableData = array_map(function(Subscription $subscription) use ($formatter, $showSite, $sitesById, $canManage) {
            $state = $this->_subscriptionStatePresentation($subscription->state);
            $subscribedAt = DateTimeHelper::toDateTime($subscription->dateCreated);
            $row = [
                'id' => $subscription->id,
                'subscriber' => $subscription->email ?: '—',
                'state' => $state,
                'subscribed' => $subscribedAt ? $formatter->asDatetime($subscribedAt, Locale::LENGTH_SHORT) : '—',
                'canCancel' => $canManage && in_array($subscription->state, SubscriptionModel::ACTIVE_STATES, true),
                'canErase' => $canManage && $subscription->email,
            ];

            if ($showSite) {
                $row['site'] = $sitesById[$subscription->siteId]->name ?? '—';
            }

            return $row;
        }, $subscriptions);

        return $this->asJson([
            'pagination' => AdminTable::paginationLinks($page, $total, $pageSize),
            'data' => $tableData,
        ]);
    }

    public function actionCancelSubscription(): Response
    {
        $subscription = $this->_requireManagedSubscription();

        // The table may be out of date, and cancelling a finished subscription would otherwise report success.
        if (!in_array($subscription->state, SubscriptionModel::ACTIVE_STATES, true)) {
            return $this->asFailure(Craft::t('craft-commerce-back-in-stock', 'This subscription is no longer waiting.'));
        }

        if (!BackInStock::$plugin->getSubscriptions()->cancel($subscription, Subscriptions::CANCEL_SOURCE_OPERATOR)) {
            return $this->asFailure(Craft::t('craft-commerce-back-in-stock', 'Couldn’t cancel the subscription.'));
        }

        return $this->asSuccess(Craft::t('craft-commerce-back-in-stock', 'Subscription cancelled.'));
    }

    public function actionEraseSubscriber(): Response
    {
        $subscription = $this->_requireManagedSubscription();
        $erased = BackInStock::$plugin->getSubscriptions()->eraseRecipient($subscription);

        return $this->asSuccess(Craft::t('craft-commerce-back-in-stock', 'Subscriber data erased from {count, plural, =1{# subscription} other{# subscriptions}}.', ['count' => $erased]));
    }

    public function actionRetryNotification(): Response
    {
        $run = $this->_requireManagedRun();
        $queued = BackInStock::$plugin->getDelivery()->retryFailed($run);

        // The page may be out of date, for example when a retry has already been queued from another tab.
        if (!$queued) {
            $this->setFailFlash(Craft::t('craft-commerce-back-in-stock', 'There are no failed notifications to retry.'));

            return $this->redirectToPostedUrl();
        }

        $this->setSuccessFlash(Craft::t('craft-commerce-back-in-stock', '{count, plural, =1{# notification} other{# notifications}} queued to send again.', ['count' => $queued]));

        return $this->redirectToPostedUrl();
    }

    public function actionMarkNotificationReviewed(): Response
    {
        $run = $this->_requireManagedRun();
        BackInStock::$plugin->getDelivery()->markReviewed($run);
        $this->setSuccessFlash(Craft::t('craft-commerce-back-in-stock', 'Notification marked as reviewed.'));

        return $this->redirectToPostedUrl();
    }

    public function actionActivityTable(int $variantId): Response
    {
        $this->_requireDashboardAccess();
        $this->requireAcceptsJson();

        $this->_requireProductDetailVariant($variantId);

        $page = $this->_getPositiveIntegerParam('page', 1);
        $pageSize = min($this->_getPositiveIntegerParam('per_page', self::PRODUCT_DETAIL_PAGE_SIZE), self::PRODUCT_DETAIL_PAGE_SIZE);
        $type = $this->request->getParam('type');
        $type = is_string($type) && in_array($type, ['subscription', 'notification'], true) ? $type : null;
        $attention = filter_var($this->request->getParam('attention', false), FILTER_VALIDATE_BOOLEAN);
        $activity = $this->_activityData($page, $pageSize, $variantId, $type, $attention);
        $formatter = Craft::$app->getFormatter();
        $tableData = [];

        foreach ($activity['entries'] as $index => $entry) {
            $occurredAt = DateTimeHelper::toDateTime($entry['occurredAt']);
            $tableData[] = [
                'id' => $entry['kind'] . '-' . $index . '-' . ($occurredAt?->getTimestamp() ?? 0),
                'event' => [
                    'label' => Craft::t('craft-commerce-back-in-stock', $entry['title']),
                    'status' => $this->_activityStatus($entry['state']),
                    'url' => $entry['url'],
                ],
                // The subscriber for lifecycle events, or the sending summary for a notification.
                'details' => $entry['detail'] ?: '—',
                'when' => $occurredAt ? $formatter->asDatetime($occurredAt, Locale::LENGTH_SHORT) : '—',
            ];
        }

        return $this->asJson([
            'pagination' => AdminTable::paginationLinks($activity['page'], $activity['total'], $pageSize),
            'data' => $tableData,
        ]);
    }

    public function actionNotifications(): Response
    {
        $this->_requireDashboardAccess();
        $search = trim((string)$this->request->getQueryParam('search'));
        $variantId = max(0, (int)$this->request->getQueryParam('variantId'));

        if ($variantId) {
            return $this->redirect(UrlHelper::cpUrl("back-in-stock/products/$variantId", [
                'search' => $search ?: null,
                'state' => $this->request->getQueryParam('state'),
            ]));
        }

        return $this->redirect(UrlHelper::cpUrl('back-in-stock/products', [
            'search' => $search ?: null,
            'demand' => $this->request->getQueryParam('state') === SubscriptionModel::STATE_ACTIVE ? 'active' : 'all',
        ]));
    }

    public function actionSubscriptions(): Response
    {
        return $this->actionNotifications();
    }

    public function actionActivity(): Response
    {
        $this->_requireDashboardAccess();
        $variantId = max(0, (int)$this->request->getQueryParam('variantId'));

        if ($variantId) {
            return $this->redirect(UrlHelper::cpUrl("back-in-stock/products/$variantId/activity", [
                'type' => $this->request->getQueryParam('type'),
                'attention' => $this->request->getQueryParam('attention'),
                'page' => $this->request->getQueryParam('page'),
            ]));
        }

        return $this->redirect(UrlHelper::cpUrl('back-in-stock/products', [
            'attention' => $this->request->getQueryParam('attention'),
            'sort' => 'recent',
        ]));
    }

    public function actionHistory(): Response
    {
        return $this->actionActivity();
    }

    public function actionActivityDetail(int $variantId, int $runId): Response
    {
        $this->_requireDashboardAccess();
        $run = RestockRun::findOne($runId);

        if (!$run || (int)$run->variantId !== $variantId) {
            throw new NotFoundHttpException(Craft::t('craft-commerce-back-in-stock', 'Run not found.'));
        }

        // A notify-everyone run has an attempt per waiting customer, so attempts are paged like the other detail tables.
        $attemptQuery = DeliveryAttempt::find()->where(['runId' => $runId]);
        $attemptTotal = (int)(clone $attemptQuery)->count();
        $pageSize = self::PRODUCT_DETAIL_PAGE_SIZE;
        $pageCount = max(1, (int)ceil($attemptTotal / $pageSize));
        $page = min($this->_getPositiveIntegerParam('page', 1), $pageCount);
        $attempts = (clone $attemptQuery)
            ->orderBy(['subscriptionId' => SORT_ASC, 'attemptNumber' => SORT_ASC])
            ->offset(($page - 1) * $pageSize)
            ->limit($pageSize)
            ->all();
        $subscriptionIds = array_values(array_unique(array_map(fn(DeliveryAttempt $attempt) => $attempt->subscriptionId, $attempts)));
        $subscriptions = Subscription::find()->where(['id' => $subscriptionIds])->indexBy('id')->all();
        $stock = $run->observedStock !== null ? (int)$run->observedStock : null;
        $pageUrl = fn(int $number) => UrlHelper::cpUrl("back-in-stock/products/$variantId/activity/$runId", $number > 1 ? ['page' => $number] : []);

        return $this->renderTemplate('craft-commerce-back-in-stock/activity-detail', [
            'run' => $this->_decorateRuns([$run])[0],
            'attempts' => $attempts,
            'attemptTotal' => $attemptTotal,
            // Shaped for Craft's own pagination include.
            'attemptPageInfo' => $pageCount > 1 ? [
                'first' => ($page - 1) * $pageSize + 1,
                'last' => ($page - 1) * $pageSize + count($attempts),
                'total' => $attemptTotal,
                'prevUrl' => $page > 1 ? $pageUrl($page - 1) : null,
                'nextUrl' => $page < $pageCount ? $pageUrl($page + 1) : null,
            ] : null,
            // Finished attempts show when they finished; waiting ones show when they are due.
            'attemptDates' => array_map(fn(DeliveryAttempt $attempt) => DateTimeHelper::toDateTime($attempt->completedAt ?: $attempt->dueAt), array_column($attempts, null, 'id')),
            'hasRetries' => (clone $attemptQuery)->andWhere(['>', 'attemptNumber', 1])->exists(),
            'isStockMatched' => $run->notificationPolicy === Settings::NOTIFICATION_POLICY_STOCK_MATCHED,
            'observedStock' => $stock,
            'selectionLimit' => $stock !== null ? max(0, $stock) * max(1, (int)$run->subscribersPerUnit) : null,
            'subscriptions' => $subscriptions,
            'canManageNotifications' => Craft::$app->getUser()->checkPermission(BackInStock::PERMISSION_MANAGE_NOTIFICATIONS),
            'retryableCount' => BackInStock::$plugin->getDelivery()->getRetryableAttemptCount($run),
            'needsReview' => BackInStock::$plugin->getDelivery()->needsReview($run),
            'removedCount' => $this->_removedRecipientCount($run),
        ]);
    }

    public function actionNotificationDetail(int $runId): Response
    {
        $this->_requireDashboardAccess();
        $run = RestockRun::findOne($runId);

        if (!$run) {
            throw new NotFoundHttpException(Craft::t('craft-commerce-back-in-stock', 'Run not found.'));
        }

        return $this->redirect(UrlHelper::cpUrl("back-in-stock/products/{$run->variantId}/activity/$runId", $this->request->getQueryParamsWithoutPath()));
    }

    public function actionHistoryDetail(int $runId): Response
    {
        return $this->actionNotificationDetail($runId);
    }


    // Private Methods
    // =========================================================================

    private function _productDetailResponse(int $variantId, string $selectedTab): Response
    {
        $this->_requireDashboardAccess();
        $variant = $this->_requireProductDetailVariant($variantId);
        $search = '';
        $state = null;
        $type = null;
        $attention = false;

        if ($selectedTab === 'subscriptions') {
            $search = trim((string)$this->request->getQueryParam('search'));
            $state = $this->_subscriptionState($this->request->getQueryParam('state', $search === '' ? SubscriptionModel::STATE_ACTIVE : null));
        } else {
            $type = (string)$this->request->getQueryParam('type');
            $type = in_array($type, ['subscription', 'notification'], true) ? $type : null;
            $attention = filter_var($this->request->getQueryParam('attention', false), FILTER_VALIDATE_BOOLEAN);
        }

        return $this->renderTemplate('craft-commerce-back-in-stock/product-detail', [
            'variantId' => $variantId,
            'variant' => $variant,
            'stock' => $this->_stockLabels([$variantId => $variant])[$variantId],
            'selectedTab' => $selectedTab,
            'state' => $state,
            'search' => $search,
            'type' => $type,
            'attention' => $attention,
            'showSite' => count(Craft::$app->getSites()->getAllSites()) > 1,
        ]);
    }

    private function _requireProductDetailVariant(int $variantId): ?Variant
    {
        $variant = $this->_variantsById([$variantId])[$variantId] ?? null;
        $hasSubscriptions = Subscription::find()->where(['variantId' => $variantId])->exists();
        $hasHistory = RestockRun::find()->where(['variantId' => $variantId])->exists();

        if (!$variant && !$hasSubscriptions && !$hasHistory) {
            throw new NotFoundHttpException(Craft::t('craft-commerce-back-in-stock', 'Product demand not found.'));
        }

        return $variant;
    }

    private function _requireDashboardAccess(): void
    {
        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-craft-commerce-back-in-stock');
    }

    private function _requireManagedSubscription(): Subscription
    {
        $this->_requireDashboardAccess();
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(BackInStock::PERMISSION_MANAGE_SUBSCRIPTIONS);

        $subscriptionId = $this->_getPositiveIntegerParam('subscriptionId', 0);
        $subscription = $subscriptionId <= self::MAX_ID ? BackInStock::$plugin->getSubscriptions()->getById($subscriptionId) : null;

        if (!$subscription) {
            throw new NotFoundHttpException(Craft::t('craft-commerce-back-in-stock', 'Subscription not found.'));
        }

        return $subscription;
    }

    private function _requireManagedRun(): RestockRun
    {
        $this->_requireDashboardAccess();
        $this->requirePostRequest();
        $this->requirePermission(BackInStock::PERMISSION_MANAGE_NOTIFICATIONS);

        $runId = $this->_getPositiveIntegerParam('runId', 0);
        $run = $runId <= self::MAX_ID ? RestockRun::findOne($runId) : null;

        if (!$run) {
            throw new NotFoundHttpException(Craft::t('craft-commerce-back-in-stock', 'Run not found.'));
        }

        return $run;
    }

    private function _getPositiveIntegerParam(string $name, int $default): int
    {
        $value = $this->request->getParam($name, $default);

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9][0-9]*$/D', $value)) {
            $integer = filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1],
            ]);

            if ($integer !== false) {
                return $integer;
            }
        }

        throw new BadRequestHttpException("The $name parameter must be a positive integer.");
    }

    private function _productTableSort(mixed $sort, string $default): array
    {
        if (!$sort) {
            return [$default, 'desc'];
        }

        if (!is_array($sort) || !isset($sort[0]) || !is_array($sort[0])) {
            throw new BadRequestHttpException('The sort parameter is invalid.');
        }

        $sortField = $sort[0]['sortField'] ?? null;
        $direction = strtolower((string)($sort[0]['direction'] ?? ''));
        $sortFields = [
            'title' => 'title',
            'productType' => 'productType',
            'sku' => 'sku',
            'waiting' => 'waiting',
            'latestRequest' => 'recent',
        ];

        if (!is_string($sortField) || !isset($sortFields[$sortField]) || !in_array($direction, ['asc', 'desc'], true)) {
            throw new BadRequestHttpException('The sort parameter is invalid.');
        }

        return [$sortFields[$sortField], $direction];
    }

    private function _productTypeNameOrder(int $direction): FixedOrderExpression
    {
        // The table shows translated names, which the database doesn't have.
        $names = array_map(fn(ProductType $type) => Craft::t('site', $type->name), array_column(Commerce::getInstance()->getProductTypes()->getAllProductTypes(), null, 'id'));
        (new Collator(Craft::$app->language))->asort($names);
        $typeIds = array_keys($direction === SORT_DESC ? array_reverse($names, true) : $names);

        // An empty list isn't valid SQL, and a store can have no product types yet.
        return new FixedOrderExpression('commerceProduct.typeId', $typeIds ?: [0], Craft::$app->getDb());
    }

    private function _subscriptionTableSort(mixed $sort, bool $showSite): array
    {
        if (!$sort) {
            return ['dateCreated', 'desc'];
        }

        if (!is_array($sort) || !isset($sort[0]) || !is_array($sort[0])) {
            throw new BadRequestHttpException('The sort parameter is invalid.');
        }

        $sortField = $sort[0]['sortField'] ?? null;
        $direction = strtolower((string)($sort[0]['direction'] ?? ''));
        $sortFields = [
            'subscriber' => 'email',
            'state' => 'state',
            'subscribed' => 'dateCreated',
        ];

        if ($showSite) {
            $sortFields['site'] = 'siteId';
        }

        if (!is_string($sortField) || !isset($sortFields[$sortField]) || !in_array($direction, ['asc', 'desc'], true)) {
            throw new BadRequestHttpException('The sort parameter is invalid.');
        }

        return [$sortFields[$sortField], $direction];
    }

    private function _siteNameOrder(int $direction): FixedOrderExpression
    {
        // A site's name can be an environment variable, so the database can't sort by the name the table shows. Craft's
        // entry index sorts sections by name in the same way.
        $sites = Craft::$app->getSites()->getAllSites();
        $collator = new Collator(Craft::$app->language);
        usort($sites, fn(Site $a, Site $b) => $collator->compare($a->getName(), $b->getName()));

        if ($direction === SORT_DESC) {
            $sites = array_reverse($sites);
        }

        return new FixedOrderExpression('siteId', array_map(fn(Site $site) => $site->id, $sites), Craft::$app->getDb());
    }

    private function _subscriptionState(mixed $state): ?string
    {
        return is_string($state) && in_array($state, [
            SubscriptionModel::STATE_PENDING_VERIFICATION,
            SubscriptionModel::STATE_ACTIVE,
            SubscriptionModel::STATE_NOTIFIED,
            SubscriptionModel::STATE_CANCELLED,
            SubscriptionModel::STATE_EXPIRED,
        ], true) ? $state : null;
    }

    private function _subscriptionStatePresentation(string $state): array
    {
        return match ($state) {
            SubscriptionModel::STATE_PENDING_VERIFICATION => ['label' => Craft::t('craft-commerce-back-in-stock', 'Pending verification'), 'status' => 'orange'],
            SubscriptionModel::STATE_ACTIVE => ['label' => Craft::t('craft-commerce-back-in-stock', 'Active'), 'status' => 'green'],
            SubscriptionModel::STATE_NOTIFIED => ['label' => Craft::t('craft-commerce-back-in-stock', 'Notified'), 'status' => 'blue'],
            SubscriptionModel::STATE_CANCELLED => ['label' => Craft::t('craft-commerce-back-in-stock', 'Cancelled'), 'status' => 'gray'],
            SubscriptionModel::STATE_EXPIRED => ['label' => Craft::t('craft-commerce-back-in-stock', 'Expired'), 'status' => 'gray'],
            default => ['label' => $state, 'status' => 'gray'],
        };
    }

    private function _activityStatus(string $state): string
    {
        return match ($state) {
            'attention' => 'red',
            SubscriptionModel::STATE_PENDING_VERIFICATION, 'unconfirmed' => 'orange',
            SubscriptionModel::STATE_ACTIVE => 'green',
            SubscriptionModel::STATE_NOTIFIED, 'open', 'completed' => 'blue',
            default => 'gray',
        };
    }

    private function _productActivityData(string $demand, string $search, int $typeId, string $sort, int $page, int $pageSize = 100, bool $attention = false, string $sortDirection = 'desc'): array
    {
        $totalQuery = (new Query())
            ->select(new Expression('COUNT(DISTINCT [[variantId]])'))
            ->from(Subscription::tableName());
        $demandQuery = (new Query())
            ->select([
                'variantId',
                'totalCount' => new Expression('COUNT([[id]])'),
                'activeCount' => new Expression('SUM(CASE WHEN [[state]] = :active THEN 1 ELSE 0 END)', [':active' => SubscriptionModel::STATE_ACTIVE]),
                'oldestActiveAt' => new Expression('MIN(CASE WHEN [[state]] = :oldestActive THEN [[dateCreated]] END)', [':oldestActive' => SubscriptionModel::STATE_ACTIVE]),
                'lastSubscriptionAt' => new Expression('MAX([[dateCreated]])'),
                'lastNotifiedAt' => new Expression('MAX([[notifiedAt]])'),
            ])
            ->from(Subscription::tableName())
            ->groupBy(['variantId']);

        if ($demand === 'active') {
            $totalQuery->where(['state' => SubscriptionModel::STATE_ACTIVE]);
            $activeVariantQuery = (new Query())
                ->select(['variantId'])
                ->from(Subscription::tableName())
                ->where(['state' => SubscriptionModel::STATE_ACTIVE]);
            $demandQuery->andWhere(['in', 'variantId', $activeVariantQuery]);
        }

        if ($demand === 'past') {
            // List each variant once. PostgreSQL only hashes this list while its estimated rows fit in memory. With a row for
            // every active request, a large store passes that and rescans the list for each request, which takes minutes.
            $activeVariants = (new Query())->select('variantId')->distinct()->from(Subscription::tableName())->where(['state' => SubscriptionModel::STATE_ACTIVE]);
            $totalQuery->andWhere(['not in', 'variantId', $activeVariants]);
            $demandQuery->andWhere(['not in', 'variantId', $activeVariants]);
        }

        // Resolve product identity, subscriber-email and review-state matches to
        // variant IDs before aggregation so each result retains its real totals.
        if ($typeId) {
            $matchingTypeVariants = (new Query())
                ->select('v.id')->distinct()
                ->from(['v' => '{{%commerce_variants}}'])
                ->innerJoin(['p' => '{{%commerce_products}}'], '[[p.id]] = [[v.primaryOwnerId]]')
                // No product type can have a larger ID, so it matches nothing like any other unknown type.
                ->where($typeId <= self::MAX_ID ? ['p.typeId' => $typeId] : '0 = 1');
            $totalQuery->andWhere(['in', 'variantId', $matchingTypeVariants]);
            $demandQuery->andWhere(['in', 'variantId', $matchingTypeVariants]);
        }

        if ($search !== '') {
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ILIKE' : 'LIKE';
            // A title can match on any site. Checking each element's titles separately keeps this linear, where joining
            // the variant's and product's titles for every site multiplied the rows by the site count twice.
            $titleMatches = fn(string $elementColumn) => ['exists', (new Query())
                ->from(['es' => '{{%elements_sites}}'])
                ->where("[[es.elementId]] = $elementColumn")
                ->andWhere([$like, 'es.title', $search])];
            $matchingCommerceVariants = (new Query())
                ->select('v.id')
                ->from(['v' => '{{%commerce_variants}}'])
                ->innerJoin(['p' => '{{%commerce_products}}'], '[[p.id]] = [[v.primaryOwnerId]]')
                ->innerJoin(['purchasable' => '{{%commerce_purchasables}}'], '[[purchasable.id]] = [[v.id]]')
                ->where(['or', [$like, 'purchasable.sku', $search], $titleMatches('[[v.id]]'), $titleMatches('[[p.id]]')]);
            // List each variant once. PostgreSQL only hashes this list while its estimated rows fit in memory. With a row for
            // every matching request, a large store passes that and rescans the list for each request, which takes minutes.
            $matchingSubscriberVariants = (new Query())
                ->select('variantId')->distinct()
                ->from(Subscription::tableName())
                ->where([$like, 'email', $search]);
            $searchCondition = ['or', ['in', 'variantId', $matchingCommerceVariants], ['in', 'variantId', $matchingSubscriberVariants]];
            $totalQuery->andWhere($searchCondition);
            $demandQuery->andWhere($searchCondition);
        }

        if ($attention) {
            $matchingReviewVariants = (new Query())
                ->select('variantId')
                ->from(RestockRun::tableName())
                ->where(['or', ['>', 'failedCount', 0], ['>', 'unknownCount', 0]])
                ->andWhere(['reviewedAt' => null])
                ->andWhere($this->_recentProblemCondition());
            $totalQuery->andWhere(['in', 'variantId', $matchingReviewVariants]);
            $demandQuery->andWhere(['in', 'variantId', $matchingReviewVariants]);
        }

        $direction = $sortDirection === 'asc' ? SORT_ASC : SORT_DESC;
        [$identitySiteId, $fallbackSiteId] = $this->_identitySiteIds();
        $orderedQuery = (new Query())
            ->select(['demand.*'])
            ->from(['demand' => $demandQuery])
            ->leftJoin(['commerceVariant' => '{{%commerce_variants}}'], '[[commerceVariant.id]] = [[demand.variantId]]')
            ->leftJoin(['purchasable' => '{{%commerce_purchasables}}'], '[[purchasable.id]] = [[commerceVariant.id]]')
            ->leftJoin(['commerceProduct' => '{{%commerce_products}}'], '[[commerceProduct.id]] = [[commerceVariant.primaryOwnerId]]')
            ->leftJoin(['variantSite' => '{{%elements_sites}}'], '[[variantSite.elementId]] = [[commerceVariant.id]] AND [[variantSite.siteId]] = :identitySiteId', [':identitySiteId' => $identitySiteId])
            ->leftJoin(['productSite' => '{{%elements_sites}}'], '[[productSite.elementId]] = [[commerceProduct.id]] AND [[productSite.siteId]] = :identitySiteId', [':identitySiteId' => $identitySiteId])
            ->leftJoin(['fallbackVariantSite' => '{{%elements_sites}}'], '[[fallbackVariantSite.elementId]] = [[commerceVariant.id]] AND [[fallbackVariantSite.siteId]] = :fallbackSiteId', [':fallbackSiteId' => $fallbackSiteId])
            ->leftJoin(['fallbackProductSite' => '{{%elements_sites}}'], '[[fallbackProductSite.elementId]] = [[commerceProduct.id]] AND [[fallbackProductSite.siteId]] = :fallbackSiteId', [':fallbackSiteId' => $fallbackSiteId]);

        // Sort by the same site's titles that _variantsById() shows. For a variant on neither of those sites, that's the
        // first of its others, and its product's title comes from there too. The database only looks them up for those
        // variants, so other lists don't pay for it.
        $siteIds = implode(', ', Craft::$app->getSites()->getAllSiteIds());
        $otherSiteTitle = fn(string $elementId) => "(SELECT [[shownTitle.title]] FROM {{%elements_sites}} {{shownSite}} INNER JOIN {{%elements_sites}} {{shownTitle}} ON [[shownTitle.elementId]] = $elementId AND [[shownTitle.siteId]] = [[shownSite.siteId]] WHERE [[shownSite.elementId]] = [[commerceVariant.id]] AND [[shownSite.siteId]] IN ($siteIds) ORDER BY [[shownSite.id]] LIMIT 1)";
        $productTitle = "COALESCE([[productSite.title]], [[fallbackProductSite.title]], {$otherSiteTitle('[[commerceProduct.id]]')})";
        $variantTitle = "COALESCE([[variantSite.title]], [[fallbackVariantSite.title]], {$otherSiteTitle('[[commerceVariant.id]]')})";
        $titleDirection = $direction === SORT_ASC ? 'ASC' : 'DESC';

        $orderedQuery->orderBy(match ($sort) {
            'title' => [new Expression("$productTitle $titleDirection"), new Expression("$variantTitle $titleDirection"), 'demand.variantId' => SORT_ASC],
            'productType' => [$this->_productTypeNameOrder($direction), new Expression("$productTitle ASC"), new Expression("$variantTitle ASC"), 'demand.variantId' => SORT_ASC],
            'sku' => ['purchasable.sku' => $direction, 'demand.variantId' => SORT_ASC],
            'recent' => ['demand.lastSubscriptionAt' => $direction, 'demand.variantId' => SORT_ASC],
            default => ['demand.activeCount' => $direction, 'demand.lastSubscriptionAt' => SORT_DESC, 'demand.variantId' => SORT_ASC],
        });

        $total = (int)$totalQuery->scalar();
        $pageSize = max(1, $pageSize);
        $pageCount = max(1, (int)ceil($total / $pageSize));
        $page = min(max(1, $page), $pageCount);
        $demandRows = $orderedQuery
            ->offset(($page - 1) * $pageSize)
            ->limit($pageSize)
            ->all();
        $variantIds = array_map(fn(array $row) => (int)$row['variantId'], $demandRows);
        $variants = $this->_variantsById($variantIds);
        $matchingSubscriberCounts = [];

        if ($search !== '' && $variantIds) {
            $like = Craft::$app->getDb()->getIsPgsql() ? 'ILIKE' : 'LIKE';
            $matchingSubscriberRows = (new Query())
                ->select(['variantId', 'count' => new Expression('COUNT([[id]])')])
                ->from(Subscription::tableName())
                ->where(['variantId' => $variantIds])
                ->andWhere([$like, 'email', $search])
                ->groupBy(['variantId'])
                ->all();
            $matchingSubscriberCounts = array_column($matchingSubscriberRows, 'count', 'variantId');
        }

        $products = array_map(function(array $row) use ($variants, $matchingSubscriberCounts) {
            $variantId = (int)$row['variantId'];

            return [
                'variantId' => $variantId,
                'variant' => $variants[$variantId] ?? null,
                'activeCount' => (int)$row['activeCount'],
                'matchingSubscriberCount' => (int)($matchingSubscriberCounts[$variantId] ?? 0),
                'lastSubscriptionAt' => $row['lastSubscriptionAt'],
            ];
        }, $demandRows);

        return [
            'products' => $products,
            'page' => $page,
            'pageCount' => $pageCount,
            'pageSize' => $pageSize,
            'total' => $total,
        ];
    }

    private function _dashboardCounts(?array $reviewCounts = null): array
    {
        // Run counters hold each subscriber's latest outcome, and match what the attention filter on Products shows.
        $reviewCounts ??= $this->_reviewCounts();
        $failed = array_sum(array_column($reviewCounts, 'failed'));
        $unknown = array_sum(array_column($reviewCounts, 'unknown'));

        return [
            'products' => (int)(new Query())
                ->select(new Expression('COUNT(DISTINCT [[variantId]])'))
                ->from(Subscription::tableName())
                ->where(['state' => SubscriptionModel::STATE_ACTIVE])
                ->scalar(),
            'active' => (int)Subscription::find()->where(['state' => SubscriptionModel::STATE_ACTIVE])->count(),
            'pending' => (int)Subscription::find()->where(['state' => SubscriptionModel::STATE_PENDING_VERIFICATION])->count(),
            'attention' => $failed + $unknown,
            'failed' => $failed,
            'unknown' => $unknown,
        ];
    }

    /**
     * Returns failed and unconfirmed counts per variant for notifications with a problem recorded in the last 30 days,
     * matching the Overview alert and the Products review filter. Limit to `$variantIds` for one table page.
     */
    private function _reviewCounts(?array $variantIds = null): array
    {
        if ($variantIds === []) {
            return [];
        }

        $query = (new Query())
            ->select([
                'variantId',
                'failed' => new Expression('SUM([[failedCount]])'),
                'unknown' => new Expression('SUM([[unknownCount]])'),
            ])
            ->from(RestockRun::tableName())
            ->where(['or', ['>', 'failedCount', 0], ['>', 'unknownCount', 0]])
            ->andWhere(['reviewedAt' => null])
            ->andWhere($this->_recentProblemCondition())
            ->groupBy(['variantId']);

        if ($variantIds !== null) {
            $query->andWhere(['variantId' => $variantIds]);
        }

        $counts = [];

        foreach ($query->all() as $row) {
            $counts[(int)$row['variantId']] = ['failed' => (int)$row['failed'], 'unknown' => (int)$row['unknown']];
        }

        return $counts;
    }

    /**
     * Limits a runs query to notifications with a failed or unconfirmed send recorded in the last 30 days. A run stays
     * open while its variant stays in stock, so when it opened says nothing about how recent its problems are.
     */
    private function _recentProblemCondition(): array
    {
        $cutoff = Db::prepareDateForDb((new DateTime())->modify('-30 days'));
        $problemAttempts = DeliveryAttempt::find()
            ->select('runId')
            ->where(['status' => [DeliveryAttemptModel::STATUS_FAILED, DeliveryAttemptModel::STATUS_UNKNOWN]]);

        return ['or',
            ['in', 'id', (clone $problemAttempts)->andWhere(['>=', 'completedAt', $cutoff])],
            // Retention removes an ended run's failed attempts with their subscribers and keeps its counts. Recording a
            // problem updates the run, so with no attempts left to date them, its last update stands in for them.
            ['and', ['>=', 'dateUpdated', $cutoff], ['not in', 'id', $problemAttempts]],
        ];
    }

    private function _stockLabel(?Variant $variant): string
    {
        if (!$variant) {
            return '—';
        }

        // A misconfigured stock field is already logged by the stock check, so the table only shows it as unknown.
        try {
            $stock = BackInStock::$plugin->getService()->getVariantStock($variant);
        } catch (InvalidConfigException) {
            return '—';
        }

        return $stock === null ? Craft::t('craft-commerce-back-in-stock', 'Unlimited') : Craft::$app->getFormatter()->asInteger($stock);
    }

    /**
     * Commerce keeps stock per store, so on multi-store installs each figure is labelled with its store, for the stores
     * where people are waiting (or, once nobody is, where they asked or were notified). Each store's figure is read from
     * the variant on one of that store's sites, as the restock check reads it. Single-store installs keep the plain figure.
     */
    private function _stockLabels(array $variantsById): array
    {
        $labels = array_map(fn(?Variant $variant) => $this->_stockLabel($variant), $variantsById);
        $stores = Commerce::getInstance()->getStores();

        if (!$variantsById || $stores->getAllStores()->count() < 2) {
            return $labels;
        }

        $storeIdsByVariant = $this->_demandStoreIds(array_keys($variantsById));

        foreach ($variantsById as $variantId => $variant) {
            if (!isset($storeIdsByVariant[$variantId]) && $variant) {
                $storeIdsByVariant[$variantId] = [$variant->getStore()->id];
            }
        }

        // Load each store's copy of every variant that needs it with one query per store.
        $variantIdsByStore = [];

        foreach ($storeIdsByVariant as $variantId => $storeIds) {
            foreach ($storeIds as $storeId) {
                $variantIdsByStore[$storeId][] = $variantId;
            }
        }

        $storeVariants = [];

        foreach ($stores->getAllStores() as $store) {
            $siteIds = $stores->getAllSitesForStore($store)->filter()->pluck('id')->all();

            if (!isset($variantIdsByStore[$store->id]) || !$siteIds) {
                continue;
            }

            $storeVariants[$store->id] = Variant::find()
                ->id($variantIdsByStore[$store->id])
                ->siteId($siteIds)
                ->unique()
                ->status(null)
                ->indexBy('id')
                ->all();
        }

        foreach ($storeIdsByVariant as $variantId => $storeIds) {
            $storeLabels = [];

            // Follow the stores' own order so a variant's stores always read the same way.
            foreach ($stores->getAllStores() as $store) {
                if (in_array($store->id, $storeIds, true)) {
                    $storeLabels[] = Craft::t('craft-commerce-back-in-stock', '{store}: {stock}', [
                        'store' => $store->getName(),
                        'stock' => $this->_stockLabel($storeVariants[$store->id][$variantId] ?? null),
                    ]);
                }
            }

            if ($storeLabels) {
                $labels[$variantId] = implode(', ', $storeLabels);
            }
        }

        return $labels;
    }

    /**
     * Returns the stores whose stock matters for each variant: those with waiting subscribers, else any store with
     * subscriptions, else any store with notification history.
     */
    private function _demandStoreIds(array $variantIds): array
    {
        $rows = (new Query())
            ->select([
                'variantId',
                'storeId',
                'waiting' => new Expression('MAX(CASE WHEN [[state]] = :active THEN 1 ELSE 0 END)', [':active' => SubscriptionModel::STATE_ACTIVE]),
            ])
            ->from(Subscription::tableName())
            ->where(['variantId' => $variantIds])
            ->andWhere(['not', ['storeId' => null]])
            ->groupBy(['variantId', 'storeId'])
            ->all();
        $waitingStoreIds = [];
        $storeIds = [];

        foreach ($rows as $row) {
            $storeIds[(int)$row['variantId']][] = (int)$row['storeId'];

            if ((int)$row['waiting']) {
                $waitingStoreIds[(int)$row['variantId']][] = (int)$row['storeId'];
            }
        }

        $storeIds = $waitingStoreIds + $storeIds;
        $historyVariantIds = array_values(array_diff($variantIds, array_keys($storeIds)));

        if ($historyVariantIds) {
            $runs = (new Query())
                ->select(['variantId', 'storeId'])
                ->distinct()
                ->from(RestockRun::tableName())
                ->where(['variantId' => $historyVariantIds])
                ->all();

            foreach ($runs as $run) {
                $storeIds[(int)$run['variantId']][] = (int)$run['storeId'];
            }
        }

        return $storeIds;
    }

    private function _productRows(bool $activeOnly, int $offset, int $limit): array
    {
        $query = (new Query())
            ->select([
                'variantId',
                'totalCount' => new Expression('COUNT([[id]])'),
                'activeCount' => new Expression('SUM(CASE WHEN [[state]] = :active THEN 1 ELSE 0 END)', [':active' => SubscriptionModel::STATE_ACTIVE]),
                'oldestActiveAt' => new Expression('MIN(CASE WHEN [[state]] = :oldestActive THEN [[dateCreated]] END)', [':oldestActive' => SubscriptionModel::STATE_ACTIVE]),
                'lastSubscriptionAt' => new Expression('MAX([[dateCreated]])'),
                'lastNotifiedAt' => new Expression('MAX([[notifiedAt]])'),
            ])
            ->from(Subscription::tableName())
            ->groupBy(['variantId'])
            ->orderBy(['activeCount' => SORT_DESC, 'lastSubscriptionAt' => SORT_DESC])
            ->offset($offset)
            ->limit($limit);

        if ($activeOnly) {
            $activeVariantQuery = (new Query())
                ->select(['variantId'])
                ->from(Subscription::tableName())
                ->where(['state' => SubscriptionModel::STATE_ACTIVE]);
            $query->andWhere(['in', 'variantId', $activeVariantQuery]);
        }

        $rows = $query->all();
        $variantIds = array_map(fn(array $row) => (int)$row['variantId'], $rows);
        $variants = $this->_variantsById($variantIds);

        return array_map(fn(array $row) => [
            'variantId' => (int)$row['variantId'],
            'variant' => $variants[(int)$row['variantId']] ?? null,
            'totalCount' => (int)$row['totalCount'],
            'activeCount' => (int)$row['activeCount'],
            'oldestActiveAt' => $row['oldestActiveAt'],
            'lastSubscriptionAt' => $row['lastSubscriptionAt'],
            'lastNotifiedAt' => $row['lastNotifiedAt'],
        ], $rows);
    }

    /**
     * Without totals, only the first page is available. The totals count every subscription several times over, so the
     * Overview, which shows only the newest entries, leaves them out.
     */
    private function _activityData(int $page, int $pageSize, int $variantId = 0, ?string $type = null, bool $attention = false, bool $withTotals = true): array
    {
        // Each subscription becomes one entry per timestamp below, so the newest page*pageSize events can only come from
        // the page*pageSize subscriptions with the newest event. dateUpdated can't stand in for that, because saves that
        // add no event (erasing subscriber data, resending a verification link) also move it. COALESCE keeps GREATEST
        // portable, as MySQL returns NULL when any argument is NULL.
        $latestEvent = 'GREATEST([[dateCreated]], ' . implode(', ', array_map(
            fn(string $timestamp) => "COALESCE([[{$timestamp}]], [[dateCreated]])",
            ['verifiedAt', 'notifiedAt', 'cancelledAt', 'expiredAt'],
        )) . ')';
        $subscriptionQuery = Subscription::find()->orderBy([new Expression("{$latestEvent} DESC"), 'id' => SORT_DESC]);
        $runQuery = RestockRun::find()->orderBy(['openedAt' => SORT_DESC]);

        if ($variantId) {
            $subscriptionQuery->andWhere(['variantId' => $variantId]);
            $runQuery->andWhere(['variantId' => $variantId]);
        }

        if ($attention) {
            $runQuery
                ->andWhere(['or', ['>', 'failedCount', 0], ['>', 'unknownCount', 0]])
                ->andWhere(['reviewedAt' => null])
                ->andWhere($this->_recentProblemCondition());
        }

        $includeSubscriptions = !$attention && $type !== 'notification';
        $includeRuns = $type !== 'subscription';
        $total = null;
        $pageCount = 1;

        if (!$withTotals) {
            $page = 1;
        } else {
            $subscriptionTotal = $includeSubscriptions ? (int)$subscriptionQuery->count() : 0;

            if ($includeSubscriptions) {
                foreach (['verifiedAt', 'notifiedAt', 'cancelledAt', 'expiredAt'] as $timestamp) {
                    $subscriptionTotal += (int)(clone $subscriptionQuery)->andWhere(['not', [$timestamp => null]])->count();
                }
            }

            $runTotal = $includeRuns ? (int)$runQuery->count() : 0;
            $total = $subscriptionTotal + $runTotal;
            $pageCount = max(1, (int)ceil($total / $pageSize));
            $page = min(max(1, $page), $pageCount);
        }

        $fetchLimit = $page * $pageSize;
        $subscriptions = $includeSubscriptions ? $subscriptionQuery->limit($fetchLimit)->all() : [];
        $runs = $includeRuns ? $runQuery->limit($fetchLimit)->all() : [];
        $variantIds = array_values(array_unique(array_merge(
            array_map(fn(Subscription $subscription) => $subscription->variantId, $subscriptions),
            array_map(fn(RestockRun $run) => $run->variantId, $runs),
        )));
        $variants = $this->_variantsById($variantIds);
        $entries = [];

        foreach ($subscriptions as $subscription) {
            // The creation event describes how the request started, which its current state stops showing once a
            // confirmation request is verified, expires or is cancelled. Only requests made while verification was
            // required can be pending, have a verified time or hold the verification window reserved when they're made.
            $requestedConfirmation = $subscription->state === SubscriptionModel::STATE_PENDING_VERIFICATION
                || $subscription->verifiedAt
                || $subscription->verificationExpiresAt;

            $subscriptionEvents = [[
                'title' => $requestedConfirmation ? 'Confirmation requested' : 'Customer subscribed',
                'state' => $requestedConfirmation ? SubscriptionModel::STATE_PENDING_VERIFICATION : SubscriptionModel::STATE_ACTIVE,
                'occurredAt' => $subscription->dateCreated,
            ]];

            foreach ([
                'verifiedAt' => ['Subscription confirmed', SubscriptionModel::STATE_ACTIVE],
                'notifiedAt' => ['Notification sent', SubscriptionModel::STATE_NOTIFIED],
                'cancelledAt' => ['Subscription cancelled', SubscriptionModel::STATE_CANCELLED],
                'expiredAt' => ['Subscription expired', SubscriptionModel::STATE_EXPIRED],
            ] as $timestamp => [$title, $state]) {
                if ($subscription->$timestamp) {
                    $subscriptionEvents[] = [
                        'title' => $title,
                        'state' => $state,
                        'occurredAt' => $subscription->$timestamp,
                    ];
                }
            }

            foreach ($subscriptionEvents as $subscriptionEvent) {
                $entries[] = [
                    'kind' => 'subscription',
                    'title' => $subscriptionEvent['title'],
                    'detail' => $subscription->email,
                    'state' => $subscriptionEvent['state'],
                    'variantId' => $subscription->variantId,
                    'variant' => $variants[$subscription->variantId] ?? null,
                    'occurredAt' => $subscriptionEvent['occurredAt'],
                    'url' => null,
                ];
            }
        }

        foreach ($runs as $run) {
            $presentation = $this->_notificationActivityPresentation($run);
            $entries[] = [
                'kind' => 'notification',
                'title' => $presentation['title'],
                'detail' => Craft::t('craft-commerce-back-in-stock', '{sent} sent · {selected} of {eligible} selected', [
                    'sent' => $run->sentCount,
                    'selected' => $run->selectedCount,
                    'eligible' => $run->eligibleCount,
                ]),
                'state' => $presentation['state'],
                'variantId' => $run->variantId,
                'variant' => $variants[$run->variantId] ?? null,
                'occurredAt' => $run->openedAt,
                'url' => UrlHelper::cpUrl("back-in-stock/products/{$run->variantId}/activity/{$run->id}"),
            ];
        }

        // Stored dates share one format, so they sort as text, in the same order as the queries above. strtotime() would
        // read them as system time, where the hour skipped by a spring clock change counts as the hour after it.
        usort($entries, fn(array $a, array $b) => strcmp((string)$b['occurredAt'], (string)$a['occurredAt']));

        // Stored dates are UTC strings, which Twig's date filters would read as system time.
        $pageEntries = array_map(function(array $entry) {
            $entry['occurredAt'] = DateTimeHelper::toDateTime($entry['occurredAt']);

            return $entry;
        }, array_slice($entries, ($page - 1) * $pageSize, $pageSize));

        return [
            'entries' => $pageEntries,
            'page' => $page,
            'pageCount' => $pageCount,
            'total' => $total,
        ];
    }

    private function _notificationActivityPresentation(RestockRun $run): array
    {
        // Selection completion is not delivery completion. Only confirmed hand-offs
        // earn a sent label; ambiguous results remain warnings rather than failures.
        // A reviewed notification keeps its factual title but no longer asks for attention.
        $reviewed = (bool)$run->reviewedAt;

        if ($run->failedCount && $run->unknownCount) {
            return [
                'title' => $reviewed ? 'Some notifications failed to send or were unconfirmed' : 'Notifications need review',
                'state' => $reviewed ? 'reviewed' : 'attention',
            ];
        }

        if ($run->failedCount) {
            return [
                'title' => $run->sentCount ? 'Some notifications failed to send' : 'Notifications failed to send',
                'state' => $reviewed ? 'reviewed' : 'attention',
            ];
        }

        if ($run->unknownCount) {
            return ['title' => 'Notification sending unconfirmed', 'state' => $reviewed ? 'reviewed' : 'unconfirmed'];
        }

        $finishedCount = (int)$run->sentCount + (int)$run->cancelledCount;

        if ((int)$run->selectedCount > $finishedCount) {
            $isSending = DeliveryAttempt::find()
                ->where(['runId' => $run->id, 'status' => [DeliveryAttemptModel::STATUS_PENDING, DeliveryAttemptModel::STATUS_PROCESSING]])
                ->exists();

            if ($isSending) {
                return ['title' => 'Notifications in progress', 'state' => 'open'];
            }

            // Deleting a subscription removes a send that was still waiting, so there can be nothing left to finish.
            return ['title' => $run->sentCount ? 'Notification sending finished' : 'Notification sending stopped', 'state' => 'closed'];
        }

        if ($run->cancelledCount) {
            return ['title' => $run->sentCount ? 'Notification sending finished' : 'Notifications cancelled', 'state' => 'closed'];
        }

        if ($run->sentCount) {
            return ['title' => 'Notifications sent', 'state' => 'completed'];
        }

        // Nobody was selected. If the stock allowed at least one, everyone waiting is on a site where the product is off.
        $stockAllowsSelection = RecipientSelection::selectionLimit($run->notificationPolicy, $run->observedStock !== null, (int)$run->observedStock, (int)$run->subscribersPerUnit, 1, 0) > 0;

        if (!(int)$run->eligibleCount || $stockAllowsSelection) {
            return ['title' => 'No subscribers to notify', 'state' => 'closed'];
        }

        return ['title' => $run->status === 'closed' ? 'Notification sending stopped' : 'Waiting for available stock', 'state' => 'closed'];
    }

    /**
     * Deleting a subscription (normally by Completed History Retention) also deletes its delivery attempts, while the
     * notification keeps its counts. Each selected subscriber has one first attempt, so the difference is how many
     * selected subscribers' details are gone.
     */
    private function _removedRecipientCount(RestockRun $run): int
    {
        $remaining = (int)DeliveryAttempt::find()->where(['runId' => $run->id, 'attemptNumber' => 1])->count();

        return max(0, (int)$run->selectedCount - $remaining);
    }

    private function _decorateSubscriptions(array $subscriptions): array
    {
        $variantIds = array_values(array_unique(array_map(fn(Subscription $subscription) => $subscription->variantId, $subscriptions)));
        $variants = $this->_variantsById($variantIds);

        return array_map(function(Subscription $subscription) use ($variants) {
            $subscription->populateRelation('variant', $variants[$subscription->variantId] ?? null);

            return $subscription;
        }, $subscriptions);
    }

    private function _decorateRuns(array $runs): array
    {
        $variantIds = array_values(array_unique(array_map(fn(RestockRun $run) => $run->variantId, $runs)));
        $variants = $this->_variantsById($variantIds);

        return array_map(function(RestockRun $run) use ($variants) {
            $presentation = $this->_notificationActivityPresentation($run);

            return [
                'record' => $run,
                'variant' => $variants[$run->variantId] ?? null,
                'title' => $presentation['title'],
                'state' => $presentation['state'],
                'openedAt' => DateTimeHelper::toDateTime($run->openedAt),
                'finishedAt' => DateTimeHelper::toDateTime($run->closedAt ?: $run->lastEvaluatedAt),
                'reviewedAt' => DateTimeHelper::toDateTime($run->reviewedAt),
            ];
        }, $runs);
    }

    /**
     * Variants are loaded from any site, so demand for a product that isn't on the current site still has a title.
     * Each variant is loaded once, from the CP's current site, or the primary site when it isn't on the current one.
     */
    private function _variantsById(array $variantIds): array
    {
        return $variantIds ? Variant::find()
            ->id($variantIds)
            ->site('*')
            ->unique()
            ->preferSites($this->_identitySiteIds())
            ->status(null)
            ->with(['owner'])
            ->indexBy('id')
            ->all() : [];
    }

    /**
     * The sites whose product and variant titles the CP shows and sorts by, in order of preference.
     */
    private function _identitySiteIds(): array
    {
        $sites = Craft::$app->getSites();

        return [$sites->getCurrentSite()->id, $sites->getPrimarySite()->id];
    }
}
