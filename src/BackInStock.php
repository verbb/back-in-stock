<?php
namespace verbb\backinstock;

use verbb\backinstock\base\PluginTrait;
use verbb\backinstock\events\SubscriptionEvent;
use verbb\backinstock\events\SubscriptionStateEvent;
use verbb\backinstock\migrations\m261221_000000_commerce_foreign_keys;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\EvaluateWaitingVariants;
use verbb\backinstock\services\Subscriptions;
use verbb\backinstock\variables\BackInStockVariable;

use Craft;
use craft\base\Element;
use craft\base\Plugin;
use craft\db\Query;
use craft\db\Table;
use craft\events\ConfigEvent;
use craft\events\ModelEvent;
use craft\events\PluginEvent;
use craft\events\RegisterEmailMessagesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\App;
use craft\helpers\Queue as QueueHelper;
use craft\helpers\UrlHelper;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use craft\services\Gc;
use craft\services\Plugins;
use craft\services\ProjectConfig;
use craft\services\SystemMessages;
use craft\services\UserPermissions;

use yii\base\Event;

use WeakMap;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\events\InventoryMovementEvent;
use craft\commerce\events\UpdateInventoryLevelEvent;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Inventory;

class BackInStock extends Plugin
{
    // Constants
    // =========================================================================

    public const PERMISSION_MANAGE_SUBSCRIPTIONS = 'backInStock-manageSubscriptions';
    public const PERMISSION_MANAGE_NOTIFICATIONS = 'backInStock-manageNotifications';


    // Properties
    // =========================================================================

    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;
    public string $schemaVersion = '1.5.5';


    // Traits
    // =========================================================================

    use PluginTrait;


    // Public Methods
    // =========================================================================

    public function init(): void
    {
        parent::init();

        self::$plugin = $this;

        if (Craft::$app->getRequest()->getIsConsoleRequest()) {
            $this->controllerNamespace = 'verbb\\backinstock\\console\\controllers';
        }

        $this->_registerVariables();
        $this->_registerCraftEventListeners();
        $this->_registerSystemMessages();
        $this->_registerPermissions();

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->_registerCpRoutes();
        }
    }

    public function getPluginName(): string
    {
        return Craft::t('craft-commerce-back-in-stock', $this->getSettings()->pluginName);
    }

    public function getCpNavItem(): ?array
    {
        // The setting only hides the navigation item. Craft registers the Access Back In Stock permission only for a
        // plugin with a section, and saving a user group without it on would drop every grant.
        if (!$this->getSettings()->hasCpSection) {
            return null;
        }

        $nav = parent::getCpNavItem();

        $nav['label'] = $this->getPluginName();
        $nav['url'] = 'back-in-stock';

        if (Craft::$app->getUser()->checkPermission('accessPlugin-craft-commerce-back-in-stock')) {
            $nav['subnav']['overview'] = [
                'label' => Craft::t('craft-commerce-back-in-stock', 'Overview'),
                'url' => 'back-in-stock',
            ];
            $nav['subnav']['products'] = [
                'label' => Craft::t('craft-commerce-back-in-stock', 'Products'),
                'url' => 'back-in-stock/products',
            ];
        }

        if (Craft::$app->getUser()->getIsAdmin() && Craft::$app->getConfig()->getGeneral()->allowAdminChanges) {
            $nav['subnav']['settings'] = [
                'label' => Craft::t('craft-commerce-back-in-stock', 'Settings'),
                'url' => 'back-in-stock/settings',
            ];
        }

        return $nav;
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('back-in-stock/settings'));
    }


    // Protected Methods
    // =========================================================================

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }


    // Private Methods
    // =========================================================================

    private function _registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['back-in-stock'] = 'craft-commerce-back-in-stock/dashboard/overview';
            $event->rules['back-in-stock/overview'] = 'craft-commerce-back-in-stock/dashboard/overview-redirect';
            $event->rules['back-in-stock/products'] = 'craft-commerce-back-in-stock/dashboard/products';
            $event->rules['back-in-stock/products/<variantId:\d+>/activity/<runId:\d+>'] = 'craft-commerce-back-in-stock/dashboard/activity-detail';
            $event->rules['back-in-stock/products/<variantId:\d+>/activity'] = 'craft-commerce-back-in-stock/dashboard/product-activity';
            $event->rules['back-in-stock/products/<variantId:\d+>'] = 'craft-commerce-back-in-stock/dashboard/product';
            $event->rules['back-in-stock/subscriptions'] = 'craft-commerce-back-in-stock/dashboard/subscriptions';
            $event->rules['back-in-stock/history'] = 'craft-commerce-back-in-stock/dashboard/history';
            $event->rules['back-in-stock/history/<runId:\\d+>'] = 'craft-commerce-back-in-stock/dashboard/history-detail';
            $event->rules['back-in-stock/notifications'] = 'craft-commerce-back-in-stock/dashboard/notifications';
            $event->rules['back-in-stock/notifications/activity'] = 'craft-commerce-back-in-stock/dashboard/activity';
            $event->rules['back-in-stock/notifications/activity/<runId:\\d+>'] = 'craft-commerce-back-in-stock/dashboard/notification-detail';
            $event->rules['back-in-stock/logs'] = 'craft-commerce-back-in-stock/dashboard/subscriptions';
            $event->rules['back-in-stock/settings'] = 'craft-commerce-back-in-stock/plugin/settings';
            $event->rules['back-in-stock/settings/<settingsNavItem:{handle}>'] = 'craft-commerce-back-in-stock/plugin/settings';
        });
    }

    private function _registerVariables(): void
    {
        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            $event->sender->set('backInStock', BackInStockVariable::class);
        });
    }

    private function _registerCraftEventListeners(): void
    {
        if (defined(Inventory::class . '::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL')) {
            Event::on(Inventory::class, Inventory::EVENT_AFTER_EXECUTE_UPDATE_INVENTORY_LEVEL, function(UpdateInventoryLevelEvent $event) {
                $this->getService()->checkInventoryLevel($event);
            });
        }

        // Completed orders and other stock moves reduce availability without an inventory-level event.
        if (defined(Inventory::class . '::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT')) {
            Event::on(Inventory::class, Inventory::EVENT_AFTER_EXECUTE_INVENTORY_MOVEMENT, function(InventoryMovementEvent $event) {
                $this->getService()->checkInventoryMovement($event);
            });
        }

        // Unlimited stock and some CP edits update the variant without an inventory-level event (Commerce 5).
        Event::on(Variant::class, Element::EVENT_AFTER_SAVE, function(ModelEvent $event) {
            if (!$event->sender instanceof Variant || !$event->sender->id) {
                return;
            }

            $this->getService()->syncVariantStockState($event->sender);
        });

        // Enabling or restoring a product doesn't save its variants, and stock may have arrived while it was hidden.
        Event::on(Product::class, Element::EVENT_AFTER_PROPAGATE, function(ModelEvent $event) {
            $this->getService()->queueProductEvaluations($event->sender);
        });

        Event::on(Product::class, Element::EVENT_AFTER_RESTORE, function(Event $event) {
            $this->getService()->queueProductEvaluations($event->sender);
        });

        // Restoring a variant on its own doesn't save it either. A variant restored with its product is left to the
        // product's restore, which queues every variant once they're all back. Only the database says which it is,
        // and the restore clears that, so it's read beforehand.
        $restoredWithProduct = new WeakMap();

        Event::on(Variant::class, Element::EVENT_BEFORE_RESTORE, function(ModelEvent $event) use ($restoredWithProduct) {
            $restoredWithProduct[$event->sender] = (bool)(new Query())
                ->select('deletedWithOwner')
                ->from(Table::ELEMENTS)
                ->where(['id' => $event->sender->id])
                ->scalar();
        });

        Event::on(Variant::class, Element::EVENT_AFTER_RESTORE, function(Event $event) use ($restoredWithProduct) {
            if (!($restoredWithProduct[$event->sender] ?? false)) {
                $this->getService()->queueRestoredVariantEvaluations($event->sender);
            }
        });

        // These settings decide whether a variant counts as available, and saving them changes no stock. Project config
        // covers a save in the control panel and settings applied on deploy, where nothing else runs.
        // Settings aren't in project config until they're first saved, which adds them instead.
        $evaluateOnAvailabilityChange = function(ConfigEvent $event) {
            $fileConfig = Craft::$app->getConfig()->getConfigFromFile($this->handle);
            $appConfig = Craft::$app->getPlugins()->pluginConfigs[$this->handle]['settings'] ?? [];
            $defaults = new Settings();
            $saved = [];
            $hasChanged = false;

            foreach (['stockThreshold' => 'intval', 'includeAvailableForPurchase' => 'boolval'] as $name => $cast) {
                // A setting in the plugin's config file or the app config stays in effect whatever is saved.
                if (array_key_exists($name, $fileConfig) || array_key_exists($name, $appConfig)) {
                    continue;
                }

                $saved[$name] = $cast($event->newValue[$name] ?? $defaults->$name);
                $hasChanged = $hasChanged || $cast($event->oldValue[$name] ?? $defaults->$name) !== $saved[$name];
            }

            if ($hasChanged) {
                // Goes ahead of other jobs, so a queue runner that's part way through a list of sends stops using the
                // old settings at its next job. Craft's queue runs lower priorities first, and the default is 1024.
                QueueHelper::push(new EvaluateWaitingVariants([
                    'settings' => $saved,
                    'savedAt' => microtime(true),
                ]), 900);
            }
        };
        Craft::$app->getProjectConfig()
            ->onAdd(ProjectConfig::PATH_PLUGINS . '.' . $this->handle . '.settings', $evaluateOnAvailabilityChange)
            ->onUpdate(ProjectConfig::PATH_PLUGINS . '.' . $this->handle . '.settings', $evaluateOnAvailabilityChange);

        // Subscribers on a disabled site wait without taking a place, and enabling the site changes no stock.
        Craft::$app->getProjectConfig()->onUpdate(ProjectConfig::PATH_SITES . '.{uid}', function(ConfigEvent $event) {
            if (!App::parseBooleanEnv($event->oldValue['enabled'] ?? true) && App::parseBooleanEnv($event->newValue['enabled'] ?? true)) {
                Craft::$app->getQueue()->push(new EvaluateWaitingVariants());
            }
        });

        // Installing Back in Stock before Commerce skips its foreign keys to Commerce, and nothing else adds them later.
        // An update that still has this migration to run adds them itself, once the tables it needs are up to date. Check
        // for this migration rather than any pending update, as a later update won't run it again.
        Event::on(Plugins::class, Plugins::EVENT_AFTER_INSTALL_PLUGIN, function(PluginEvent $event) {
            if ($event->plugin instanceof Commerce && $this->getMigrator()->hasRun('m261221_000000_commerce_foreign_keys')) {
                $migration = new m261221_000000_commerce_foreign_keys(['compact' => true]);
                $migration->up(true);
            }
        });

        // Keeps retention and stalled-delivery recovery working on sites that never schedule the reconcile command.
        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            $this->getDelivery()->recoverStalled();
            $this->getSubscriptions()->expireStale();
            $this->getSubscriptions()->purgeHistory();
        });

        // A restock while a request waited for verification was evaluated before that subscriber counted, and nothing
        // looks at the variant again until its stock changes, so a newly confirmed request needs its own evaluation.
        Event::on(Subscriptions::class, Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, function(SubscriptionStateEvent $event) {
            if ($event->newState !== SubscriptionModel::STATE_ACTIVE) {
                return;
            }

            $variant = $this->getService()->getLiveVariant($event->subscription->variantId, $event->subscription->siteId);

            if ($variant) {
                $this->getService()->queueVariantEvaluation($variant);
            }
        });

        Event::on(Subscriptions::class, Subscriptions::EVENT_AFTER_CREATE_SUBSCRIPTION, function(SubscriptionEvent $event) {
            $this->getService()->queueNewSubscriptionEvaluation($event->subscription);
        });
    }

    private function _registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => $this->getPluginName(),
                'permissions' => [
                    self::PERMISSION_MANAGE_SUBSCRIPTIONS => ['label' => Craft::t('craft-commerce-back-in-stock', 'Cancel subscriptions and erase subscriber data')],
                    self::PERMISSION_MANAGE_NOTIFICATIONS => ['label' => Craft::t('craft-commerce-back-in-stock', 'Retry failed notifications and mark notifications as reviewed')],
                ],
            ];
        });
    }

    private function _registerSystemMessages(): void
    {
        Event::on(SystemMessages::class, SystemMessages::EVENT_REGISTER_MESSAGES, function(RegisterEmailMessagesEvent $event) {
            $event->messages[] = [
                'key' => 'back_in_stock_confirmation',
                'heading' => Craft::t('craft-commerce-back-in-stock', 'When someone joins a back-in-stock list'),
                'subject' => Craft::t('craft-commerce-back-in-stock', 'You’re on the list for {{ variant.title }}'),
                'body' => $this->_systemMessageBody(Craft::t('craft-commerce-back-in-stock', "Thanks for your interest in {{ variant.title }}. We’ll let you know when it is available again.\n\n[Cancel this notification]({{ cancelUrl }})")),
            ];
            $event->messages[] = [
                'key' => 'back_in_stock_verification',
                'heading' => Craft::t('craft-commerce-back-in-stock', 'When someone needs to verify a back-in-stock subscription'),
                'subject' => Craft::t('craft-commerce-back-in-stock', 'Confirm your notification for {{ variant.title }}'),
                'body' => $this->_systemMessageBody(Craft::t('craft-commerce-back-in-stock', "Confirm that you want to hear when {{ variant.title }} is available again.\n\n[Confirm notification]({{ verifyUrl }})\n\nIf you did not make this request, you can ignore this email.")),
            ];
            // `variant.url` is a plain string, and its `&variant=` would be encoded twice in the HTML body, once by Craft's
            // escaping and again by Markdown, so it's output raw like the `cancelUrl` and `verifyUrl` markup.
            $event->messages[] = [
                'key' => 'back_in_stock_available',
                'heading' => Craft::t('craft-commerce-back-in-stock', 'When a subscribed product is available again'),
                'subject' => Craft::t('craft-commerce-back-in-stock', '{{ variant.title }} is back in stock'),
                'body' => $this->_systemMessageBody(Craft::t('craft-commerce-back-in-stock', "{{ variant.title }} is available again.\n\n{% if variant.url %}[View product]({{ variant.url|raw }})\n\n{% endif %}[Cancel this notification]({{ cancelUrl }})")),
            ];
        });
    }

    /**
     * Prints the variant's title so Markdown leaves it alone in the email's HTML. It's changed after translating, so a
     * site's own translations of these messages still match, and falls back for messages composed without the title.
     */
    private function _systemMessageBody(string $body): string
    {
        return str_replace('{{ variant.title }}', '{{ variantTitle ?? variant.title }}', $body);
    }
}
