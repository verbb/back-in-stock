<?php
namespace verbb\backinstock\services;

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionMessageEvent;
use verbb\backinstock\helpers\TransportRecorder;
use verbb\backinstock\helpers\VariantTitle;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Inventory;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\SendEmailNotification;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\queue\jobs\EvaluateAvailability;

use Craft;
use craft\base\Component;
use craft\errors\InvalidFieldException;
use craft\helpers\App;
use craft\helpers\ElementHelper;
use craft\helpers\Json;
use craft\helpers\Queue as QueueHelper;
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use craft\mail\Mailer;
use craft\mail\Message;
use craft\models\Site;
use craft\web\twig\Environment;

use yii\base\BaseObject;
use yii\base\InvalidConfigException;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;
use yii\web\TooManyRequestsHttpException;

use Throwable;
use Twig\Error\Error as TwigError;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\events\InventoryMovementEvent;
use craft\commerce\events\UpdateInventoryLevelEvent;
use craft\commerce\Plugin as Commerce;

class Service extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE = 'beforeSendSubscriptionMessage';

    private const RECHECK_BATCH_SIZE = 1000;
    private const REGISTRATION_ATTEMPT_LIMIT = 10;
    private const REGISTRATION_ATTEMPT_WINDOW = 300;
    private const REGISTRATION_RATE_LIMIT_CACHE_PREFIX = 'back-in-stock:registration-rate-limit:';
    private const REGISTRATION_RATE_LIMIT_MUTEX_PREFIX = 'back-in-stock:registration-rate-limit-lock:';
    private const SOLD_OUT_EVALUATION_PRIORITY = 1000;


    // Properties
    // =========================================================================

    private ?array $_localeDefinitions = null;

    /**
     * Variants to look at again once the open transaction ends, by ID, each with the sites it's had a check queued for
     * since.
     */
    private array $_variantsToRecheck = [];


    // Public Methods
    // =========================================================================

    public function checkInventoryLevel(UpdateInventoryLevelEvent $event): bool
    {
        $variantId = $event->updateInventoryLevel->getInventoryItem()?->purchasableId;

        return $variantId && $this->_queueDemandEvaluations((int)$variantId, true);
    }

    public function checkInventoryMovement(InventoryMovementEvent $event): bool
    {
        $variantId = $event->inventoryMovement->getInventoryItem()?->purchasableId;

        return $variantId && $this->_queueDemandEvaluations((int)$variantId, true);
    }

    public function syncVariantStockState(Variant $variant): bool
    {
        // Unpublished edits can't change what a customer is able to buy.
        if (ElementHelper::isDraftOrRevision($variant)) {
            return false;
        }

        if (!$variant->id) {
            return false;
        }

        // ERP and catalogue syncs save every variant per site, so skip those nobody depends on.
        if (!$this->_hasAvailabilityDemand($variant->id)) {
            $this->_recheckAfterTransaction($variant->id);

            return false;
        }

        $this->_recheckAfterTransaction($variant->id, [$variant->siteId]);

        return $this->queueVariantEvaluation($variant);
    }

    public function queueVariantEvaluation(Variant $variant): bool
    {
        if (!$variant->id || !$variant->siteId) {
            return false;
        }

        // As with inventory changes, a sell-out seen in a saved custom stock field or availability has to reach the job.
        $soldOutRunId = null;
        $storeId = Commerce::getInstance()->getStores()->getStoreBySiteId($variant->siteId)?->id;

        if ($storeId && !$this->isVariantInStock($variant)) {
            $soldOutRunId = RestockRun::find()
                ->select('id')
                ->where(['availabilityKey' => RestockRunModel::createAvailabilityKey($variant->id, $storeId)])
                ->scalar() ?: null;
        }

        $this->_queueEvaluation($variant->id, $variant->siteId, $soldOutRunId ? (int)$soldOutRunId : null);

        return true;
    }

    /**
     * Stock can arrive after a request passes its own stock check and before it's stored, when the save that brought it
     * finds nobody waiting. The stock is read again once the request is committed, so one of the two sees the other.
     */
    public function queueNewSubscriptionEvaluation(Subscription $subscription): void
    {
        if ($subscription->state !== SubscriptionModel::STATE_ACTIVE) {
            return;
        }

        if (Craft::$app->getDb()->getTransaction()) {
            $this->_recheckAfterTransaction($subscription->variantId);

            return;
        }

        try {
            $variant = $this->getLiveVariant($subscription->variantId, $subscription->siteId);

            if ($variant && $this->isVariantInStock($variant)) {
                $this->queueVariantEvaluation($variant);
            }
        } catch (Throwable $e) {
            // The request is already saved, so the customer shouldn't be told that it failed.
            BackInStock::error($e->getMessage());
        }
    }

    /**
     * Enabling or restoring a product saves only the product, so stock that arrived while it wasn't live would
     * otherwise wait for the next stock change before anyone is notified.
     */
    public function queueProductEvaluations(Product $product): bool
    {
        if (!$product->id || ElementHelper::isDraftOrRevision($product)) {
            return false;
        }

        $queued = false;

        foreach (Variant::find()->productId($product->id)->site('*')->unique()->status(null)->ids() as $variantId) {
            $queued = $this->_queueDemandEvaluations((int)$variantId) || $queued;
        }

        return $queued;
    }

    /**
     * Restoring a variant on its own saves nothing, so stock that arrived while it was in the trash would otherwise
     * wait for the next stock change before anyone is notified.
     */
    public function queueRestoredVariantEvaluations(Variant $variant): bool
    {
        if (!$variant->id || ElementHelper::isDraftOrRevision($variant)) {
            return false;
        }

        return $this->_queueDemandEvaluations($variant->id);
    }

    /**
     * Evaluates every variant someone is waiting for or that has a restock under way, for changes that can make any of
     * them available or unavailable without a stock change. The jobs read stock when they run, so no sell-out is passed
     * on, as the settings in this request may not be the ones in effect yet.
     */
    public function queueWaitingEvaluations(): int
    {
        $variantIds = Subscription::find()
            ->select('variantId')
            ->distinct()
            ->where(['state' => SubscriptionModel::STATE_ACTIVE])
            ->union(RestockRun::find()->select('variantId')->where(['not', ['availabilityKey' => null]]))
            ->column();
        $queued = 0;

        foreach (array_unique(array_map('intval', $variantIds)) as $variantId) {
            $queued += (int)$this->_queueDemandEvaluations($variantId);
        }

        return $queued;
    }

    public function isVariantInStock(Variant $variant): bool
    {
        $settings = BackInStock::$plugin->getSettings();

        try {
            $stock = $this->getVariantStock($variant);
        } catch (InvalidConfigException $exception) {
            BackInStock::error($exception->getMessage());

            return false;
        }

        $hasStock = ($stock === null || $stock > $settings->stockThreshold);

        return ($hasStock && (!$settings->includeAvailableForPurchase || $variant->availableForPurchase));
    }

    /**
     * Returns whole available units, or null for unlimited native inventory.
     * A configured custom field remains authoritative even when Commerce allows backorders.
     */
    public function getVariantStock(Variant $variant): ?int
    {
        $handle = trim(BackInStock::$plugin->getSettings()->stockFieldHandle ?? '');

        if ($handle === '') {
            if (!$variant::hasInventory() || !$variant->inventoryTracked) {
                return null;
            }

            // Commerce leaves a trashed variant's inventory out of its stock, but a stock sync can still sell it out or
            // restock it while it's in the trash, and reading 0 would close a restock that still has stock.
            return $variant->trashed ? $this->_getTrashedVariantStock($variant) : $variant->getStock();
        }

        try {
            $value = $variant->getFieldValue($handle);
        } catch (InvalidFieldException $exception) {
            throw new InvalidConfigException("Stock field “{$handle}” is not available on variant {$variant->id}.", 0, $exception);
        }

        // Empty fields represent no stock; malformed values must never fall back to unlimited inventory.
        if ($value === null || $value === '') {
            return 0;
        }

        if (!is_numeric($value) || !is_finite((float)$value) || $value >= PHP_INT_MAX || $value < PHP_INT_MIN) {
            throw new InvalidConfigException("Stock field “{$handle}” must contain a finite numeric quantity on variant {$variant->id}.");
        }

        return (int)floor((float)$value);
    }

    public function getLiveVariant(int $variantId, int $siteId): ?Variant
    {
        return $this->_findLiveVariant($variantId, $siteId);
    }

    public function enforceRegistrationRateLimit(?string $email): void
    {
        $request = Craft::$app->getRequest();

        if ($request->getIsConsoleRequest()) {
            return;
        }

        // Behind a proxy every shopper shares REMOTE_ADDR, but forwarded headers can only be believed once the site
        // has named its proxies, and Craft's default of trusting any host would let a client choose its own bucket.
        $trustedHosts = Craft::$app->getConfig()->getGeneral()->trustedHosts;
        $trustsAnyHost = in_array('any', $trustedHosts, true) || isset($trustedHosts['any']);
        $peer = $trustsAnyHost ? $request->getRemoteIP() : $request->getUserIP();
        $identities = [
            hash('sha256', 'peer:' . ($peer ?: 'unknown')),
            hash('sha256', 'recipient:' . Log::normalizeRecipient($email)),
        ];
        $cacheKeys = array_map(fn(string $identity) => self::REGISTRATION_RATE_LIMIT_CACHE_PREFIX . $identity, $identities);
        $mutexKeys = array_map(fn(string $identity) => self::REGISTRATION_RATE_LIMIT_MUTEX_PREFIX . $identity, $identities);
        // A stable order prevents requests sharing only one identity from deadlocking each other.
        sort($mutexKeys, SORT_STRING);
        $acquiredMutexKeys = [];

        try {
            $mutex = Craft::$app->getMutex();

            foreach ($mutexKeys as $mutexKey) {
                if (!($mutex?->acquire($mutexKey, 0) ?? false)) {
                    $this->_rejectRegistrationAttempt(1);
                }

                $acquiredMutexKeys[] = $mutexKey;
            }

            $cache = Craft::$app->getCache();
            $now = time();
            $entries = [];
            $retryAfter = 0;

            foreach ($cacheKeys as $cacheKey) {
                $storedEntry = $cache->get($cacheKey);
                $isCurrentEntry = is_array($storedEntry) &&
                    isset($storedEntry['count'], $storedEntry['resetAt']) &&
                    (int)$storedEntry['resetAt'] > $now;
                $entry = $isCurrentEntry ? $storedEntry : [
                    'count' => 0,
                    'resetAt' => $now + self::REGISTRATION_ATTEMPT_WINDOW,
                ];
                $entries[$cacheKey] = $entry;

                if ((int)$entry['count'] >= self::REGISTRATION_ATTEMPT_LIMIT) {
                    $retryAfter = max($retryAfter, (int)$entry['resetAt'] - $now);
                }
            }

            if ($retryAfter > 0) {
                $this->_rejectRegistrationAttempt($retryAfter);
            }

            foreach ($entries as $cacheKey => $entry) {
                $entry['count'] = (int)$entry['count'] + 1;
                $duration = max(1, (int)$entry['resetAt'] - $now);

                if (!$cache->set($cacheKey, $entry, $duration) || $cache->get($cacheKey) !== $entry) {
                    $this->_rejectRegistrationAttempt(1);
                }
            }
        } catch (TooManyRequestsHttpException $e) {
            throw $e;
        } catch (Throwable) {
            $this->_rejectRegistrationAttempt(1);
        } finally {
            foreach (array_reverse($acquiredMutexKeys) as $mutexKey) {
                try {
                    $mutex?->release($mutexKey);
                } catch (Throwable) {
                    // The mutex will be released automatically when the request ends.
                }
            }
        }
    }

    /**
     * Callers in 4.1 used this after a stock change to notify everyone waiting on the variant, so it checks every site
     * and store with waiting subscribers, the same as a Commerce inventory event.
     *
     * @deprecated in 4.2.0. Use [[queueVariantEvaluation()]] instead.
     */
    public function findInterestedEmails(int $variantId): void
    {
        $this->_queueDemandEvaluations($variantId);
    }

    public function sendSubscriptionMessage(Subscription $subscription, string $messageKey, ?string $templatePath = null, ?string $subject = null, array $variables = []): array
    {
        $site = Craft::$app->getSites()->getSiteById($subscription->siteId);
        $variant = $site ? $this->_findLiveVariant($subscription->variantId, $site->id, false) : null;

        if (!$site || !$variant) {
            return ['status' => 'failed', 'code' => 'variant-unavailable', 'message' => 'The subscribed variant or site could not be loaded.'];
        }

        $variables += [
            'variant' => $variant,
            'subscription' => $subscription,
            'options' => is_string($subscription->options) ? Json::decodeIfJson($subscription->options) : $subscription->options,
            'cancelUrl' => BackInStock::$plugin->getSubscriptions()->getCancellationUrl($subscription),
        ];
        $message = null;

        try {
            if ($templatePath) {
                $view = Craft::$app->getView();
                $oldTemplateMode = $view->getTemplateMode();
                $sites = Craft::$app->getSites();
                $originalSite = $sites->getCurrentSite();
                $originalLanguage = $this->_getLanguageState();
                $originalTwig = null;

                try {
                    $sites->setCurrentSite($site);
                    $this->_useLanguage($subscription->locale ?: $site->language);
                    $view->setTemplateMode(str_contains($templatePath, 'craft-commerce-back-in-stock/emails') ? $view::TEMPLATE_MODE_CP : $view::TEMPLATE_MODE_SITE);
                    $originalTwig = $this->_useSiteTwig($site, $originalSite);
                    $renderedTemplate = BackInStock::$plugin->getTemplates()->renderSandboxedString($templatePath, $variables);

                    if (!$view->doesTemplateExist($renderedTemplate)) {
                        return ['status' => 'failed', 'code' => 'template-missing', 'message' => "Email template does not exist at $renderedTemplate."];
                    }

                    // As in 4.1, the saved subject is a translation key, so site translation files can localise it. The
                    // subscriber's language is already current.
                    $translatedSubject = $this->_translateSubject((string)$subject, $variant);
                    $renderedSubject = BackInStock::$plugin->getTemplates()->renderSandboxedString($translatedSubject, $variables);
                    $variables['subject'] = $renderedSubject;
                    $message = new Message();
                    $message->setSubject($renderedSubject);
                    $message->setHtmlBody($view->renderTemplate($renderedTemplate, $variables));
                } finally {
                    // setTwig() applies to the current template mode, so Twig goes back before the template mode does.
                    if ($originalTwig) {
                        $view->setTwig($originalTwig);
                    }

                    $view->setTemplateMode($oldTemplateMode);
                    $sites->setCurrentSite($originalSite);
                    $this->_restoreLanguage($originalLanguage);
                }
            } else {
                // Links go to the System Message as markup, as Craft passes its own. From Twig 3.31.1 (Craft 5.12.4)
                // Craft escapes the HTML body, and Markdown would then encode their `&` again and break them.
                foreach (['cancelUrl', 'verifyUrl'] as $key) {
                    if (is_string($variables[$key] ?? null)) {
                        $variables[$key] = Template::raw($variables[$key]);
                    }
                }

                $message = Craft::$app->getMailer()->composeFromKey($messageKey, $variables);
            }

            $message->siteId = $site->id;
            $message->language = $subscription->locale ?: $site->language;
            // Requests saved by earlier versions can still have invisible characters in their address.
            $message->setTo(Log::cleanEmail($subscription->email));

            if ($sender = $this->_getSender($site)) {
                $message->setFrom($sender);
            }

            $event = new SubscriptionMessageEvent([
                'subscription' => $subscription,
                'variant' => $variant,
                'message' => $message,
                'messageKey' => $messageKey,
            ]);
            $this->trigger(self::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $event);

            // Added after the event, so it's there even when a listener replaces all the System Message's variables.
            if ($message->key !== null) {
                $message->variables['variantTitle'] ??= new VariantTitle($message);
            }

            if (!$event->isValid) {
                return ['status' => 'cancelled', 'code' => 'send-cancelled', 'message' => 'Message delivery was cancelled by an event listener.'];
            }

            $mailer = Craft::$app->getMailer();
        } catch (Throwable $e) {
            return $this->_messageNotAttempted($e);
        }

        $recorder = TransportRecorder::start($mailer);
        $sendEvents = [];
        $isPastSend = false;
        $keepEvent = function(MailEvent $event) use ($message, &$sendEvents): void {
            if ($event->message === $message) {
                $sendEvents[] = $event;
            }
        };
        $markPastSend = function(MailEvent $event) use ($message, &$isPastSend): void {
            $isPastSend = $isPastSend || $event->message === $message;
        };

        if ($mailer instanceof BaseMailer) {
            // These run before any other listener. The first is read after the send, so it sees a cancellation by any of them,
            // and the second still runs when a later listener throws.
            $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $keepEvent, null, false);
            $mailer->on(BaseMailer::EVENT_AFTER_SEND, $markPastSend, null, false);
        }

        try {
            if ($mailer->send($message)) {
                return ['status' => 'sent', 'code' => null, 'message' => null];
            }

            $exception = $recorder?->getException() ?? $message->error;

            $isCancelled = $sendEvents && !array_filter($sendEvents, fn(MailEvent $event) => $event->isValid);

            // An event listener cancelled the message, so the transport was never given it.
            if ($isCancelled && !$recorder?->wasUsed()) {
                return ['status' => 'failed', 'code' => 'mailer-rejected', 'message' => $exception ? $this->_getErrorText($exception) : 'The mailer did not accept the message.'];
            }
        } catch (TwigError $e) {
            // Craft renders System Messages inside send(), before anything reaches the transport.
            if (!$isPastSend && !$recorder?->wasUsed()) {
                return $this->_messageNotAttempted($e);
            }

            // Anything rendered later belongs to an event listener, and the message may already have been accepted.
            $exception = $e;
        } catch (Throwable $e) {
            if (!$recorder?->wasUsed() && $this->_isBeforeTransport($e)) {
                return $this->_messageNotAttempted($e);
            }

            $exception = $e;
        } finally {
            $recorder?->stop();

            if ($mailer instanceof BaseMailer) {
                $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $keepEvent);
                $mailer->off(BaseMailer::EVENT_AFTER_SEND, $markPastSend);
            }
        }

        $errorText = $exception ? $this->_getErrorText($exception) : 'The mailer did not confirm that the message was sent.';
        BackInStock::error($errorText);

        if ($recorder?->hasDefinitelyFailed()) {
            return ['status' => 'failed', 'code' => 'mailer-rejected', 'message' => $errorText];
        }

        return ['status' => 'unknown', 'code' => 'mailer-exception', 'message' => $errorText];
    }

    /**
     * @deprecated in 4.2.0. Use [[sendSubscriptionMessage()]] instead.
     */
    public function sendMail(LogRecord $log, string $subject, ?string $templatePath = null): bool
    {
        $view = Craft::$app->getView();
        $oldTemplateMode = $view->getTemplateMode();
        $sites = Craft::$app->getSites();
        $originalSite = $sites->getCurrentSite();
        $originalLanguage = $this->_getLanguageState();

        // 4.1's template getters fell back to the bundled template, and 4.1-era code passes their result here. Since 4.2
        // they return null for "use the System Message", which this legacy path can't send, so keep the 4.1 fallback.
        $templatePath = $templatePath ?: 'craft-commerce-back-in-stock/emails/notification';

        $site = $log->siteId ? $sites->getSiteById($log->siteId) : null;

        if (!$log->variantId || !$site) {
            $error = Craft::t('craft-commerce-back-in-stock', 'Could not find Variant for Back In Stock Notification email.');

            BackInStock::error($error);

            return false;
        }

        $variant = $this->_findLiveVariant($log->variantId, $site->id, false);

        if (!$variant) {
            $error = Craft::t('craft-commerce-back-in-stock', 'Could not find Variant for Back In Stock Notification email.');

            BackInStock::error($error);

            return false;
        }

        $sites->setCurrentSite($site);
        $originalTwig = null;

        try {
            $this->_useLanguage($log->locale ?: $site->language);

            if (str_contains((string)$templatePath, 'craft-commerce-back-in-stock/emails')) {
                $view->setTemplateMode($view::TEMPLATE_MODE_CP);
            } else {
                $view->setTemplateMode($view::TEMPLATE_MODE_SITE);
            }

            $originalTwig = $this->_useSiteTwig($site, $originalSite);

            // Make sure that the subject is correct for the preheader text.
            $subject = $this->_translateSubject($subject, $variant);

            $subject = BackInStock::$plugin->getTemplates()->renderSandboxedString($subject, [
                'variant' => $variant,
            ]);

            // Template variables
            $renderVariables = [
                'subject' => $subject,
                'variant' => $variant,
            ];

            // Add the log options, if available.
            if ($log && is_string($log->options)) {
                $renderVariables['options'] = Json::decode($log->options);
            }

            $templatePath = BackInStock::$plugin->getTemplates()->renderSandboxedString($templatePath, $renderVariables);

            // Validate that the email template exists.
            if (!$view->doesTemplateExist($templatePath)) {
                $error = Craft::t('craft-commerce-back-in-stock', 'Email template does not exist at “{templatePath}”.', [
                    'templatePath' => $templatePath,
                ]);

                BackInStock::error($error);

                return false;
            }

            // Build the email.
            $newEmail = new Message();

            if ($sender = $this->_getSender($site)) {
                $newEmail->setFrom($sender);
            }

            $newEmail->setTo(Log::cleanEmail($log->email));
            $newEmail->setSubject($subject);
            $newEmail->setHtmlBody($view->renderTemplate($templatePath, $renderVariables));

            try {
                if (!Craft::$app->getMailer()->send($newEmail)) {
                    $error = Craft::t('craft-commerce-back-in-stock', 'Back In Stock email “{email}” could not be sent', [
                        'email' => $log->email,
                    ]);

                    BackInStock::error($error);

                    return false;
                }
            } catch (Throwable $e) {
                $error = Craft::t('craft-commerce-back-in-stock', 'Back In Stock email could not be sent. Error: {error} {file}:{line}', [
                    'error' => $e->getMessage(),
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);

                BackInStock::error($error);

                return false;
            }

            return true;
        } finally {
            // setTwig() applies to the current template mode, so Twig goes back before the template mode does.
            if ($originalTwig) {
                $view->setTwig($originalTwig);
            }

            $view->setTemplateMode($oldTemplateMode);
            $sites->setCurrentSite($originalSite);
            $this->_restoreLanguage($originalLanguage);
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Totals the available stock across the variant's store locations, as Commerce's own stock does for a live variant.
     */
    private function _getTrashedVariantStock(Variant $variant): int
    {
        if (!$variant->inventoryItemId) {
            return 0;
        }

        $commerce = Commerce::getInstance();
        $stock = 0;

        foreach ($commerce->getInventoryLocations()->getInventoryLocations($variant->getStore()->id) as $location) {
            $level = $commerce->getInventory()->getInventoryLevel($variant->inventoryItemId, $location, true);

            if ($level && $level->availableTotal > 0) {
                $stock += $level->availableTotal;
            }
        }

        return $stock;
    }

    /**
     * Inventory events aren't tied to a site, and the current site says nothing about which stores the change affects.
     * Every completed order moves stock, so this also queues nothing unless a subscriber or an open run depends on the result.
     */
    private function _queueDemandEvaluations(int $variantId, bool $observeSellOut = false, array $queuedSiteIds = []): bool
    {
        $siteIds = Subscription::find()
            ->select('siteId')
            ->distinct()
            ->where(['variantId' => $variantId, 'state' => SubscriptionModel::STATE_ACTIVE])
            ->column();
        $openRunIds = RestockRun::find()
            ->select(['id', 'storeId'])
            ->where(['variantId' => $variantId])
            ->andWhere(['not', ['availabilityKey' => null]])
            ->indexBy('storeId')
            ->column();
        $stores = Commerce::getInstance()->getStores();
        $soldOutRunIds = [];

        // A run with nobody left waiting still has to close when its store sells out.
        foreach ($openRunIds as $storeId => $runId) {
            $store = $stores->getStoreById((int)$storeId);

            if (!$store) {
                continue;
            }

            // A disabled site is a null in the list during a storefront request, and its ID would queue an evaluation of site 0.
            $storeSiteIds = $stores->getAllSitesForStore($store)->filter()->pluck('id')->all();
            array_push($siteIds, ...$storeSiteIds);

            // A sell-out has to reach the job, because stock can come back before the queue runs and the job would
            // then reuse the old restock, whose places are already used up. That applies to a trashed product too.
            if ($observeSellOut && $storeSiteIds) {
                $variant = Variant::find()->id($variantId)->siteId($storeSiteIds)->status(null)->trashed(null)->one();

                if ($variant && !$this->isVariantInStock($variant)) {
                    $soldOutRunIds[(int)$storeId] = (int)$runId;
                }
            }
        }

        $siteIds = array_diff(array_unique(array_map('intval', $siteIds)), $queuedSiteIds);
        $this->_recheckAfterTransaction($variantId, $siteIds);

        foreach ($siteIds as $siteId) {
            $this->_queueEvaluation($variantId, $siteId, $soldOutRunIds[$stores->getStoreBySiteId($siteId)?->id] ?? null);
        }

        return $siteIds !== [];
    }

    /**
     * The sold-out restock's sends are already queued, and a worker catching up would run them first and email under
     * it while the stock is back. Craft's queue runs lower priorities first, so the close comes before those sends.
     */
    private function _queueEvaluation(int $variantId, int $siteId, ?int $soldOutRunId): void
    {
        QueueHelper::push(new EvaluateAvailability([
            'variantId' => $variantId,
            'siteId' => $siteId,
            'soldOutRunId' => $soldOutRunId,
        ]), $soldOutRunId ? self::SOLD_OUT_EVALUATION_PRIORITY : null);
    }

    private function _hasAvailabilityDemand(int $variantId): bool
    {
        return Subscription::find()->where(['variantId' => $variantId, 'state' => SubscriptionModel::STATE_ACTIVE])->exists()
            || RestockRun::find()->where(['variantId' => $variantId])->andWhere(['not', ['availabilityKey' => null]])->exists();
    }

    /**
     * A customer can sign up or confirm their request while the variant is being saved. They still see the old stock, and
     * on MySQL the save can't see them however late it looks, so look again once it's committed. A check that's queued
     * during the save already covers its own site.
     */
    private function _recheckAfterTransaction(int $variantId, array $queuedSiteIds = []): void
    {
        $db = Craft::$app->getDb();

        if (!$db->getTransaction() || ($queuedSiteIds && !isset($this->_variantsToRecheck[$variantId]))) {
            return;
        }

        // One look covers every variant saved in the transaction.
        if (!$this->_variantsToRecheck) {
            $db->onAfterTransaction(fn() => $this->_recheckVariants());
        }

        $this->_variantsToRecheck[$variantId] = [...($this->_variantsToRecheck[$variantId] ?? []), ...$queuedSiteIds];
    }

    private function _recheckVariants(): void
    {
        $variants = $this->_variantsToRecheck;
        $this->_variantsToRecheck = [];

        try {
            // Reads outside a transaction can go to a replica, which may not have the newest requests yet.
            Craft::$app->getDb()->usePrimary(function() use ($variants) {
                foreach (array_chunk(array_keys($variants), self::RECHECK_BATCH_SIZE) as $batch) {
                    $variantIdsInDemand = Subscription::find()
                        ->select('variantId')
                        ->where(['variantId' => $batch, 'state' => SubscriptionModel::STATE_ACTIVE])
                        ->union(RestockRun::find()->select('variantId')->where(['variantId' => $batch])->andWhere(['not', ['availabilityKey' => null]]))
                        ->column();

                    foreach ($variantIdsInDemand as $variantId) {
                        $this->_queueDemandEvaluations((int)$variantId, true, $variants[$variantId]);
                    }
                }
            });
        } catch (Throwable $e) {
            // The variants are already saved, so an error here mustn't make the save look like it failed.
            BackInStock::error($e->getMessage());
        }
    }

    /**
     * Commerce's catalog prices are the signed-in user's unless a customer is set. During an email that's whoever's
     * browser runs the queue, so emails pass `false` for the price every customer gets.
     */
    private function _findLiveVariant(int $variantId, int $siteId, int|false|null $customerId = null): ?Variant
    {
        // A disabled site's storefront isn't public, so nothing on it can be bought. Craft only hides disabled sites from
        // guest requests, so check it here or the outcome would depend on which queue runner picked the job up.
        if (!Craft::$app->getSites()->getSiteById($siteId, true)?->getEnabled()) {
            return null;
        }

        return Variant::find()
            ->id($variantId)
            ->siteId($siteId)
            ->productStatus(Product::STATUS_LIVE)
            ->forCustomer($customerId)
            ->one();
    }

    /**
     * A sender set in the plugin wins. Without one, From stays empty so Craft's mailer applies its own sender, including
     * any Site Override for the message's site. A plugin address or name set on its own is completed from that site's
     * Craft sender, which the mailer can't do once a message already has a From.
     */
    private function _getSender(Site $site): ?array
    {
        $settings = BackInStock::$plugin->getSettings();
        $fromEmail = App::parseEnv($settings->fromEmail);
        $fromName = App::parseEnv($settings->fromName);

        if (!$fromEmail && !$fromName) {
            return null;
        }

        // Site Overrides live on Craft's mailer (Craft 5.6+). Anything they leave out comes from the global email settings.
        $mailSettings = App::mailSettings();
        $overrides = Craft::$app->getMailer()->siteOverrides[$site->uid] ?? [];
        $fromEmail = $fromEmail ?: App::parseEnv($overrides['fromEmail'] ?? $mailSettings->fromEmail);
        $fromName = $fromName ?: App::parseEnv($overrides['fromName'] ?? $mailSettings->fromName);

        return $fromEmail ? [$fromEmail => $fromName] : null;
    }

    /**
     * `{variant}` has always been replaced with the variant's title here, before Twig runs. The second placeholder is
     * `{{variant}}`, Twig written without spaces, which that replacement would otherwise break. The longer one wins.
     */
    private function _translateSubject(string $subject, Variant $variant): string
    {
        return Craft::t('craft-commerce-back-in-stock', $subject, [
            'variant' => $variant,
            '{variant}' => '{{ variant }}',
        ]);
    }

    /**
     * Twig resolves globals such as `currentSite`, `siteName` and `siteUrl` once per environment, so rendering for
     * another site in the same process (the web queue runner handles every site's jobs in one request) would reuse the
     * first site's values, or leave this site's behind for the next email. Like Craft's own mailer, a site switch gets
     * a fresh environment for the current template mode. So does a site that was already current when Craft's mailer
     * filled the shared environment while sending another site's message. Otherwise the shared environment stays, with
     * anything a module added to it. Returns the environment to restore, if one was replaced.
     */
    private function _useSiteTwig(Site $site, Site $originalSite): ?Environment
    {
        $view = Craft::$app->getView();

        // View::setTwig() arrived in Craft 5.6, and earlier releases keep the shared environment as before.
        if (!method_exists($view, 'setTwig')) {
            return null;
        }

        $originalTwig = $view->getTwig();

        if ($site->id === $originalSite->id && ($originalTwig->getGlobals()['currentSite'] ?? null)?->id === $site->id) {
            return null;
        }

        $view->setTwig($view->createTwig());

        return $originalTwig;
    }

    /**
     * Craft creates its locale, formatting locale and formatter once per process, and in the control panel the
     * formatting locale is the signed-in user's own. The web queue runner would keep formatting every customer's prices,
     * numbers and dates that way, so an email sets all three along with the language.
     */
    private function _useLanguage(string $language): void
    {
        $app = Craft::$app;
        $app->language = $language;
        $locale = $app->getI18n()->getLocaleById($language);
        $components = [
            'locale' => $locale,
            'formattingLocale' => $locale,
            'formatter' => fn() => Craft::$app->getFormattingLocale()->getFormatter(),
        ];

        foreach ($components as $id => $component) {
            $definition = $this->_localeDefinitions[$id] ?? null;

            // Creating them again from the app config keeps a project's own setup, and what a console worker sends. An
            // object is only what an earlier switch in this process left there, such as one of Commerce's emails.
            if ($definition && !$definition instanceof BaseObject && ($id !== 'formattingLocale' || !$app->getRequest()->getIsCpRequest())) {
                $component = $definition;
            }

            $app->set($id, $component);
        }
    }

    /**
     * Components that don't exist yet are kept as definitions, so they're still created when something first needs them.
     */
    private function _getLanguageState(): array
    {
        $app = Craft::$app;
        $definitions = array_intersect_key($app->getComponents(), array_flip(['locale', 'formattingLocale', 'formatter']));
        // Restoring a component replaces its definition, so the app config's own are remembered from the first email.
        $this->_localeDefinitions ??= $definitions;
        $components = [];

        foreach ($definitions as $id => $definition) {
            $components[$id] = $app->has($id, true) ? $app->get($id) : $definition;
        }

        return ['language' => $app->language, 'components' => $components];
    }

    private function _restoreLanguage(array $state): void
    {
        Craft::$app->language = $state['language'];
        Craft::$app->setComponents($state['components']);
    }

    private function _messageNotAttempted(Throwable $exception): array
    {
        BackInStock::error($exception->getMessage());

        // No mail left the system, so this is a definite failure that can be retried once the template or sender is fixed.
        return ['status' => 'failed', 'code' => 'render-failed', 'message' => $this->_getErrorText($exception)];
    }

    /**
     * A mail server or listener can answer in another encoding, and the database refuses text that isn't valid UTF-8,
     * which would leave the outcome unsaved. PHP 8.3 cleans it in mb_substr(), but PHP 8.2 doesn't.
     */
    private function _getErrorText(Throwable $exception): string
    {
        return mb_substr(mb_scrub($exception->getMessage(), 'UTF-8'), 0, 1024, 'UTF-8');
    }

    private function _rejectRegistrationAttempt(int $retryAfter): never
    {
        try {
            Craft::$app->getResponse()->getHeaders()->set('Retry-After', (string)max(1, $retryAfter));
        } catch (Throwable) {
            // Rate limiting remains fail-closed if response headers cannot be updated.
        }

        throw new TooManyRequestsHttpException(Craft::t('craft-commerce-back-in-stock', 'Too many notification requests. Please try again later.'));
    }

    /**
     * Craft's mailer finishes a message, such as adding the default sender, and runs its `beforeSend` listeners before it
     * uses the transport. An exception from either means nothing was sent. Another mailer class can send in its own way, and
     * later steps run once the message may have been accepted, so neither of those counts.
     */
    private function _isBeforeTransport(Throwable $exception): bool
    {
        $steps = [];

        // The trace starts where the exception was thrown, so this puts the mailer's own calls in the order they were made.
        foreach ($exception->getTrace() as $frame) {
            if ($frame['function'] === 'sendSubscriptionMessage') {
                break;
            }

            if (is_a($frame['class'] ?? '', BaseMailer::class, true)) {
                array_unshift($steps, [$frame['class'], $frame['function']]);
            }
        }

        if (($steps[0] ?? null) !== [Mailer::class, 'send']) {
            return false;
        }

        return ($steps[1] ?? null) !== [BaseMailer::class, 'send'] || ($steps[2][1] ?? null) === 'beforeSend';
    }
}
