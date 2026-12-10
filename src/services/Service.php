<?php
namespace verbb\backinstock\services;

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionMessageEvent;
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
use craft\helpers\Template;
use craft\helpers\UrlHelper;
use craft\mail\Message;
use craft\models\Site;
use craft\web\twig\Environment;

use yii\base\InvalidConfigException;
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

    private const REGISTRATION_ATTEMPT_LIMIT = 10;
    private const REGISTRATION_ATTEMPT_WINDOW = 300;
    private const REGISTRATION_RATE_LIMIT_CACHE_PREFIX = 'back-in-stock:registration-rate-limit:';
    private const REGISTRATION_RATE_LIMIT_MUTEX_PREFIX = 'back-in-stock:registration-rate-limit-lock:';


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

        // ERP and catalogue syncs save every variant per site, so skip those nobody depends on.
        if (!$variant->id || !$this->_hasAvailabilityDemand($variant->id)) {
            return false;
        }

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

        Craft::$app->getQueue()->push(new EvaluateAvailability([
            'variantId' => $variant->id,
            'siteId' => $variant->siteId,
            'soldOutRunId' => $soldOutRunId ? (int)$soldOutRunId : null,
        ]));

        return true;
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
            return !$variant::hasInventory() || !$variant->inventoryTracked ? null : $variant->getStock();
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
        return Variant::find()
            ->id($variantId)
            ->siteId($siteId)
            ->productStatus(Product::STATUS_LIVE)
            ->one();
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
        $variant = $site ? $this->getLiveVariant($subscription->variantId, $site->id) : null;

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
                $originalLanguage = Craft::$app->language;
                $originalTwig = null;

                try {
                    $sites->setCurrentSite($site);
                    Craft::$app->language = $subscription->locale ?: $site->language;
                    $view->setTemplateMode(str_contains($templatePath, 'craft-commerce-back-in-stock/emails') ? $view::TEMPLATE_MODE_CP : $view::TEMPLATE_MODE_SITE);
                    $originalTwig = $this->_useSiteTwig($site, $originalSite);
                    $renderedTemplate = BackInStock::$plugin->getTemplates()->renderSandboxedString($templatePath, $variables);

                    if (!$view->doesTemplateExist($renderedTemplate)) {
                        return ['status' => 'failed', 'code' => 'template-missing', 'message' => "Email template does not exist at $renderedTemplate."];
                    }

                    // As in 4.1, the saved subject is a translation key, so site translation files can localise it. The
                    // subscriber's language is already current.
                    $translatedSubject = Craft::t('craft-commerce-back-in-stock', (string)$subject, ['variant' => $variant]);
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
                    Craft::$app->language = $originalLanguage;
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
            $message->setTo($subscription->email);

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

            if (!$event->isValid) {
                return ['status' => 'cancelled', 'code' => 'send-cancelled', 'message' => 'Message delivery was cancelled by an event listener.'];
            }
        } catch (Throwable $e) {
            return $this->_messageNotAttempted($e);
        }

        try {
            if (!Craft::$app->getMailer()->send($message)) {
                return ['status' => 'failed', 'code' => 'mailer-rejected', 'message' => $message->error?->getMessage() ?? 'The mailer did not accept the message.'];
            }

            return ['status' => 'sent', 'code' => null, 'message' => null];
        } catch (TwigError $e) {
            // Craft renders System Messages inside send(), before anything reaches the transport.
            return $this->_messageNotAttempted($e);
        } catch (Throwable $e) {
            BackInStock::error($e->getMessage());

            return ['status' => 'unknown', 'code' => 'mailer-exception', 'message' => mb_substr($e->getMessage(), 0, 1024)];
        }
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
        $originalLanguage = Craft::$app->language;

        // 4.1's template getters fell back to the bundled template, and 4.1-era code passes their result here. Since 4.2
        // they return null for "use the System Message", which this legacy path can't send, so keep the 4.1 fallback.
        $templatePath = $templatePath ?: 'craft-commerce-back-in-stock/emails/notification';

        $site = $log->siteId ? $sites->getSiteById($log->siteId) : null;

        if (!$log->variantId || !$site) {
            $error = Craft::t('craft-commerce-back-in-stock', 'Could not find Variant for Back In Stock Notification email.');

            BackInStock::error($error);

            return false;
        }

        $variant = $this->getLiveVariant($log->variantId, $site->id);

        if (!$variant) {
            $error = Craft::t('craft-commerce-back-in-stock', 'Could not find Variant for Back In Stock Notification email.');

            BackInStock::error($error);

            return false;
        }

        $sites->setCurrentSite($site);
        Craft::$app->language = $log->locale ?: $site->language;
        $originalTwig = null;

        try {
            if (str_contains((string)$templatePath, 'craft-commerce-back-in-stock/emails')) {
                $view->setTemplateMode($view::TEMPLATE_MODE_CP);
            } else {
                $view->setTemplateMode($view::TEMPLATE_MODE_SITE);
            }

            $originalTwig = $this->_useSiteTwig($site, $originalSite);

            // Make sure that the subject is correct for the preheader text.
            $subject = Craft::t('craft-commerce-back-in-stock', $subject, [
                'variant' => $variant,
            ]);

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

            $newEmail->setTo($log->email);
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
            Craft::$app->language = $originalLanguage;
        }
    }


    // Private Methods
    // =========================================================================

    /**
     * Inventory events aren't tied to a site, and the current site says nothing about which stores the change affects.
     * Every completed order moves stock, so this also queues nothing unless a subscriber or an open run depends on the result.
     */
    private function _queueDemandEvaluations(int $variantId, bool $observeSellOut = false): bool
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

            $storeSiteIds = $stores->getAllSitesForStore($store)->pluck('id')->all();
            array_push($siteIds, ...$storeSiteIds);

            // A sell-out has to reach the job, because stock can come back before the queue runs and the job would
            // then reuse the old restock, whose places are already used up.
            if ($observeSellOut && $storeSiteIds) {
                $variant = Variant::find()->id($variantId)->siteId($storeSiteIds)->status(null)->one();

                if ($variant && !$this->isVariantInStock($variant)) {
                    $soldOutRunIds[(int)$storeId] = (int)$runId;
                }
            }
        }

        $siteIds = array_unique(array_map('intval', $siteIds));

        foreach ($siteIds as $siteId) {
            Craft::$app->getQueue()->push(new EvaluateAvailability([
                'variantId' => $variantId,
                'siteId' => $siteId,
                'soldOutRunId' => $soldOutRunIds[$stores->getStoreBySiteId($siteId)?->id] ?? null,
            ]));
        }

        return $siteIds !== [];
    }

    private function _hasAvailabilityDemand(int $variantId): bool
    {
        return Subscription::find()->where(['variantId' => $variantId, 'state' => SubscriptionModel::STATE_ACTIVE])->exists()
            || RestockRun::find()->where(['variantId' => $variantId])->andWhere(['not', ['availabilityKey' => null]])->exists();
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
     * Twig resolves globals such as `currentSite`, `siteName` and `siteUrl` once per environment, so rendering for
     * another site in the same process (the web queue runner handles every site's jobs in one request) would reuse the
     * first site's values, or leave this site's behind for the next email. Like Craft's own mailer, a site switch gets
     * a fresh environment for the current template mode. Returns the environment to restore, if one was replaced.
     */
    private function _useSiteTwig(Site $site, Site $originalSite): ?Environment
    {
        $view = Craft::$app->getView();

        // View::setTwig() arrived in Craft 5.6, and earlier releases keep the shared environment as before.
        if ($site->id === $originalSite->id || !method_exists($view, 'setTwig')) {
            return null;
        }

        $originalTwig = $view->getTwig();
        $view->setTwig($view->createTwig());

        return $originalTwig;
    }

    private function _messageNotAttempted(Throwable $exception): array
    {
        BackInStock::error($exception->getMessage());

        // No mail left the system, so this is a definite failure that can be retried once the template is fixed.
        return ['status' => 'failed', 'code' => 'render-failed', 'message' => mb_substr($exception->getMessage(), 0, 1024)];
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
}
