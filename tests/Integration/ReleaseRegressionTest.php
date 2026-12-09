<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\BaseController;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\migrations\m261001_000000_add_site_id;
use verbb\backinstock\migrations\m261003_000000_subscription_controls;
use verbb\backinstock\migrations\m261005_000000_subscription_lifecycle;
use verbb\backinstock\migrations\m261005_010000_canonical_active_identity;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\base\Element;
use craft\commerce\collections\InventoryMovementCollection;
use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\enums\InventoryTransactionType;
use craft\commerce\models\inventory\InventoryCommittedMovement;
use craft\commerce\Plugin as Commerce;
use craft\db\Query;
use craft\db\Table;
use craft\events\DefineUrlEvent;
use craft\helpers\Db;
use craft\helpers\FileHelper;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\models\Site;
use craft\services\Gc;
use craft\web\View;

use Symfony\Component\Mailer\Transport;

use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;
use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function commitStock(craft\commerce\elements\Variant $variant, int $quantity): void
{
    $level = $variant->getInventoryLevels()->first();
    $movement = new InventoryCommittedMovement();
    $movement->inventoryItemId = $level->inventoryItemId;
    $movement->fromInventoryLocation = $level->getInventoryLocation();
    $movement->toInventoryLocation = $level->getInventoryLocation();
    $movement->fromInventoryTransactionType = InventoryTransactionType::AVAILABLE;
    $movement->toInventoryTransactionType = InventoryTransactionType::COMMITTED;
    $movement->quantity = $quantity;

    Commerce::getInstance()->getInventory()->executeInventoryMovements(InventoryMovementCollection::make([$movement]));
}

function withMailResult(bool $accepted, callable $callback): void
{
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $handler = function(MailEvent $event) use ($accepted): void {
        $event->isValid = $accepted;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        $callback();
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }
}

function collectEvaluationJobs(callable $callback): array
{
    $jobs = [];
    $handler = function(PushEvent $event) use (&$jobs): void {
        if ($event->job instanceof EvaluateAvailability) {
            $jobs[] = $event->job;
        }
    };
    $queue = Craft::$app->getQueue();
    $queue->on(Queue::EVENT_AFTER_PUSH, $handler);

    try {
        $callback();
    } finally {
        $queue->off(Queue::EVENT_AFTER_PUSH, $handler);
    }

    return $jobs;
}

function openCancellationLink(Subscription $subscription): array
{
    // The suite runs as a console app, so give the controller a bare web request and response for one JSON GET.
    $app = Craft::$app;
    $originalRequest = $app->getRequest();
    $originalResponse = $app->getResponse();
    $request = new class() extends craft\web\Request {
        public function init(): void
        {
        }
    };
    $request->getHeaders()->set('Accept', 'application/json');
    $request->setBodyParams([]);
    $request->setQueryParams([
        'uid' => $subscription->uid,
        'cancellationToken' => BackInStock::$plugin->getSubscriptions()->createCancellationToken($subscription),
    ]);
    $app->set('request', $request);
    $app->set('response', new craft\web\Response());

    try {
        return (new BaseController('base', BackInStock::$plugin))->actionCancel()->data;
    } finally {
        $app->set('request', $originalRequest);
        $app->set('response', $originalResponse);
    }
}

it('never sends lifecycle links through the param Craft reserves for its own tokens', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'links@example.test');
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $token = $subscriptions->prepareVerification($subscription);
    $reserved = Craft::$app->getConfig()->getGeneral()->tokenParam;

    parse_str((string)parse_url($subscriptions->getVerificationUrl($subscription, $token), PHP_URL_QUERY), $verification);
    parse_str((string)parse_url($subscriptions->getCancellationUrl($subscription), PHP_URL_QUERY), $cancellation);

    expect($verification)->not->toHaveKey($reserved)
        ->and($verification['verificationToken'])->toBe($token)
        ->and($cancellation)->not->toHaveKey($reserved)
        ->and($subscriptions->validateCancellationToken($subscription, $cancellation['cancellationToken']))->toBeTrue();
});

it('records the next batch time from pending attempts on every supported database', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchSize = 1;
    $settings->batchDelay = 60;
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'batch-one@example.test');
    $this->createSubscription($variant, 'batch-two@example.test');

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($run->selectedCount)->toBe(2)
        ->and($run->nextBatchAt)->not->toBeNull();

    // Delivery recalculates the same value after each attempt, so both call sites need to run.
    $first = DeliveryAttempt::find()->where(['runId' => $run->id])->orderBy(['dueAt' => SORT_ASC])->one();
    $handler = fn($event) => $event->isValid = false;
    $service = BackInStock::$plugin->getService();
    $service->on(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);

    try {
        BackInStock::$plugin->getDelivery()->deliver((int)$first->id);
    } finally {
        $service->off(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);
    }

    $run->refresh();

    expect($run->nextBatchAt)->not->toBeNull();
});

it('closes a run when stock leaves through a movement so the next restock notifies waiting subscribers', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchSize = 100;
    $settings->batchDelay = 0;
    $settings->sendConfirmation = false;
    $settings->requireVerification = false;
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'first-in-line@example.test');
    $second = $this->createSubscription($variant, 'second-in-line@example.test');
    $availability = BackInStock::$plugin->getAvailability();
    $inventory = Commerce::getInstance()->getInventory();

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $firstRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($firstRun->selectedCount)->toBe(1);

    BackInStock::$plugin->getSubscriptions()->markNotified($first);

    $jobs = collectEvaluationJobs(fn() => commitStock($variant, 1));

    // One job per site in the store, so the count depends on how many sites the installation has.
    expect($jobs)->not->toBeEmpty()
        ->and(array_unique(array_map(fn(EvaluateAvailability $job) => $job->variantId, $jobs)))->toBe([$variant->id]);

    expect($availability->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();

    $firstRun->refresh();

    expect($firstRun->availabilityKey)->toBeNull();

    $inventory->updatePurchasableInventoryLevel($variant, 1);
    $secondRun = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($secondRun->id)->not->toBe($firstRun->id)
        ->and(DeliveryAttempt::find()->where(['runId' => $secondRun->id])->select('subscriptionId')->column())->toBe([$second->id]);
});

it('does not queue work for movements on variants nobody is waiting for', function() {
    $variant = $this->createVariant(5);

    expect(RestockRun::find()->where(['variantId' => $variant->id])->andWhere(['not', ['availabilityKey' => null]])->exists())->toBeFalse()
        ->and(collectEvaluationJobs(fn() => commitStock($variant, 1)))->toBe([]);
});

it('builds lifecycle links from the subscriber’s site', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'site-links@example.test');
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $actionTrigger = Craft::$app->getConfig()->getGeneral()->actionTrigger;

    expect($subscriptions->getCancellationUrl($subscription))->toBe(UrlHelper::siteUrl("$actionTrigger/craft-commerce-back-in-stock/base/cancel", [
        'uid' => $subscription->uid,
        'cancellationToken' => $subscriptions->createCancellationToken($subscription),
    ], null, $subscription->siteId));
});

it('builds headless lifecycle links from the control panel URL when a console worker sends them', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'headless-links@example.test');
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $token = $subscriptions->prepareVerification($subscription);
    $generalConfig = Craft::$app->getConfig()->getGeneral();
    $site = Craft::$app->getSites()->getPrimarySite();
    $request = Craft::$app->getRequest();
    $original = [$generalConfig->headlessMode, $generalConfig->baseCpUrl, $generalConfig->omitScriptNameInUrls, $site->getBaseUrl(false), Craft::getAlias('@web', false), $request->isWebAliasSetDynamically];
    $actionPath = "$generalConfig->cpTrigger/$generalConfig->actionTrigger/craft-commerce-back-in-stock/base";

    // The tests run in a console request, like a queue worker, with the site's base URL on the storefront.
    $generalConfig->headlessMode = true;
    $generalConfig->omitScriptNameInUrls = true;
    $site->setBaseUrl('https://shop.example.test/');

    try {
        $generalConfig->baseCpUrl = 'https://cms.example.test/';
        $verifyUrl = $subscriptions->getVerificationUrl($subscription, $token);
        $cancelUrl = $subscriptions->getCancellationUrl($subscription);
        parse_str((string)parse_url($verifyUrl, PHP_URL_QUERY), $verification);
        parse_str((string)parse_url($cancelUrl, PHP_URL_QUERY), $cancellation);

        expect(parse_url($verifyUrl, PHP_URL_HOST))->toBe('cms.example.test')
            ->and(parse_url($verifyUrl, PHP_URL_PATH))->toBe("/$actionPath/verify")
            ->and($verification)->toBe(['id' => (string)$subscription->id, 'verificationToken' => $token])
            ->and(parse_url($cancelUrl, PHP_URL_HOST))->toBe('cms.example.test')
            ->and(parse_url($cancelUrl, PHP_URL_PATH))->toBe("/$actionPath/cancel")
            ->and($subscriptions->validateCancellationToken($subscription, $cancellation['cancellationToken']))->toBeTrue();

        // Without a control panel URL Craft has no other host to use, so links stay as Craft's own action URLs.
        $generalConfig->baseCpUrl = null;

        expect($subscriptions->getVerificationUrl($subscription, $token))->toBe(UrlHelper::actionUrl('craft-commerce-back-in-stock/base/verify', [
            'id' => $subscription->id,
            'verificationToken' => $token,
        ]));

        // Without omitScriptNameInUrls, cpUrl() from console resolves against the site host, while actionUrl() uses an
        // explicitly set @web, which on a headless install is the Craft host, so those links must stay as they were.
        $generalConfig->baseCpUrl = 'https://cms.example.test/';
        $generalConfig->omitScriptNameInUrls = false;
        Craft::setAlias('@web', 'https://cms.example.test');
        $request->isWebAliasSetDynamically = false;
        $verifyUrl = $subscriptions->getVerificationUrl($subscription, $token);

        expect(parse_url($verifyUrl, PHP_URL_HOST))->toBe('cms.example.test')
            ->and($verifyUrl)->toBe(UrlHelper::actionUrl('craft-commerce-back-in-stock/base/verify', [
                'id' => $subscription->id,
                'verificationToken' => $token,
            ]));
    } finally {
        [$generalConfig->headlessMode, $generalConfig->baseCpUrl, $generalConfig->omitScriptNameInUrls] = $original;
        $site->setBaseUrl($original[3]);
        Craft::setAlias('@web', $original[4] === false ? null : $original[4]);
        $request->isWebAliasSetDynamically = $original[5];
    }
});

it('ignores drafts when syncing stock state', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'drafts@example.test');
    $service = BackInStock::$plugin->getService();

    expect(collectEvaluationJobs(fn() => $service->syncVariantStockState($variant)))->toHaveCount(1);

    $draft = Craft::$app->getDrafts()->createDraft($variant->getOwner());
    $variant->setOwner($draft);

    expect(collectEvaluationJobs(fn() => $service->syncVariantStockState($variant)))->toBe([]);
});

it('cancels only the affected attempt when a variant is unavailable on the subscriber’s site', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchSize = 1;
    $settings->batchDelay = 60;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'unavailable-one@example.test');
    $this->createSubscription($variant, 'unavailable-two@example.test');

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    $product = $variant->getOwner();
    $product->enabled = false;
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->orderBy(['id' => SORT_ASC])->all();
    BackInStock::$plugin->getDelivery()->deliver((int)$attempts[0]->id);

    $attempts[0]->refresh();
    $attempts[1]->refresh();
    $run->refresh();

    expect($attempts[0]->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
        ->and($attempts[0]->errorCode)->toBe('variant-unavailable')
        ->and($attempts[1]->status)->toBe(DeliveryAttemptModel::STATUS_PENDING)
        ->and($run->availabilityKey)->not->toBeNull();
});

it('queues inventory evaluations for the sites people are waiting on, not the current site', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'store@example.test');

    $jobs = collectEvaluationJobs(fn() => Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 3));

    expect(array_map(fn(EvaluateAvailability $job) => $job->siteId, $jobs))->toBe([(int)$variant->siteId]);
});

it('evaluates every site people are waiting on when the deprecated findInterestedEmails() is called', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $primarySite = Craft::$app->getSites()->getPrimarySite();

    // A bare site row satisfies the subscription's foreign key and rolls back with the test.
    Db::insert(Table::SITES, [
        'groupId' => $primarySite->groupId,
        'primary' => false,
        'enabled' => true,
        'handle' => 'legacyAdapter' . StringHelper::randomString(6),
        'name' => 'Legacy adapter site',
        'language' => 'fr',
        'hasUrls' => false,
        'sortOrder' => 99,
        'uid' => StringHelper::UUID(),
    ]);
    $otherSiteId = (int)Craft::$app->getDb()->getLastInsertID(Table::SITES);

    $this->createSubscription($variant, 'first-site@example.test');
    $otherSubscription = $this->createSubscription($variant, 'other-site@example.test');
    $otherSubscription->siteId = $otherSiteId;
    $otherSubscription->save(false);

    $jobs = collectEvaluationJobs(fn() => BackInStock::$plugin->getService()->findInterestedEmails((int)$variant->id));
    $siteIds = array_map(fn(EvaluateAvailability $job) => $job->siteId, $jobs);
    sort($siteIds);

    expect(array_unique(array_map(fn(EvaluateAvailability $job) => $job->variantId, $jobs)))->toBe([$variant->id])
        ->and($siteIds)->toBe([(int)$variant->siteId, $otherSiteId]);
});

it('keeps a run’s counts and stock-matched limit when purgeRequests is on', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->purgeRequests = true;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'purge-first@example.test');
    $this->createSubscription($variant, 'purge-second@example.test');
    $availability = BackInStock::$plugin->getAvailability();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempt = DeliveryAttempt::find()->where(['runId' => $run->id])->one();

    withMailResult(true, fn() => BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id));

    $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    $run->refresh();
    $first->refresh();

    expect($run->sentCount)->toBe(1)
        ->and($run->selectedCount)->toBe(1)
        ->and($first->email)->toBe('')
        ->and($first->state)->toBe(SubscriptionModel::STATE_NOTIFIED);
});

it('flags interrupted attempts and requeues lost ones', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'interrupted@example.test');
    $this->createSubscription($variant, 'lost@example.test');

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    [$interrupted, $lost] = DeliveryAttempt::find()->where(['runId' => $run->id])->orderBy(['id' => SORT_ASC])->all();
    $longAgo = Db::prepareDateForDb((new DateTime())->modify('-2 hours'));
    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_PROCESSING, 'claimedAt' => $longAgo], ['id' => $interrupted->id]);
    DeliveryAttempt::updateAll(['dueAt' => $longAgo], ['id' => $lost->id]);

    $recovered = BackInStock::$plugin->getDelivery()->recoverStalled();

    expect($recovered['interrupted'])->toBeGreaterThanOrEqual(1)
        ->and($recovered['requeued'])->toBeGreaterThanOrEqual(1);

    $interrupted->refresh();
    $lost->refresh();
    $run->refresh();

    expect($interrupted->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($interrupted->errorCode)->toBe('worker-interrupted')
        ->and($run->unknownCount)->toBe(1)
        ->and($lost->status)->toBe(DeliveryAttemptModel::STATUS_PENDING)
        ->and($lost->dueAt)->not->toBe($longAgo)
        ->and(BackInStock::$plugin->getDelivery()->recoverStalled())->toBe(['interrupted' => 0, 'requeued' => 0]);
});

it('only replaces a verification link that can no longer work, and marks failed sends as undelivered', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'pending@example.test');
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscriptions->queueVerification($subscription);

    expect($subscriptions->resendStaleVerification($subscription))->toBeFalse();

    $job = new SendSubscriptionMessage(['subscriptionId' => $subscription->id, 'messageKey' => 'back_in_stock_verification']);

    expect(fn() => withMailResult(false, fn() => $job->execute(Craft::$app->getQueue())))->toThrow(Exception::class);

    $subscription->refresh();

    expect($subscription->verificationExpiresAt)->toBeNull()
        ->and($subscriptions->resendStaleVerification($subscription))->toBeTrue();

    $subscription->refresh();
    $subscription->verificationExpiresAt = Db::prepareDateForDb((new DateTime())->modify('-1 hour'));

    expect($subscriptions->resendStaleVerification($subscription))->toBeTrue();
});

it('treats cancelling a finished subscription as done', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'finished@example.test');
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscriptions->markNotified($subscription);

    expect($subscriptions->cancel($subscription))->toBeTrue()
        ->and($subscription->state)->toBe(SubscriptionModel::STATE_NOTIFIED);
});

it('counts each waiting subscriber once across repeat evaluations', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();

    foreach (['one', 'two', 'three'] as $name) {
        $this->createSubscription($variant, "$name@example.test");
    }

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $availability = BackInStock::$plugin->getAvailability();
    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($run->eligibleCount)->toBe(3)
        ->and($run->selectedCount)->toBe(2)
        ->and($run->status)->toBe('exhausted');

    $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);

    expect($run->eligibleCount)->toBe(3)
        ->and($run->selectedCount)->toBe(2);
});

it('reports only each subscriber’s latest outcome on the Overview and returns real dates', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'alert@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempt = DeliveryAttempt::find()->where(['runId' => $run->id])->one();
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $counts = new ReflectionMethod($controller, '_dashboardCounts');
    $activity = new ReflectionMethod($controller, '_activityData');
    $before = $counts->invoke($controller);

    withMailResult(false, fn() => BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id));
    $retry = DeliveryAttempt::find()->where(['runId' => $run->id, 'attemptNumber' => 2])->one();
    withMailResult(true, fn() => BackInStock::$plugin->getDelivery()->deliver((int)$retry->id));
    $retry->refresh();

    expect($retry->status)->toBe(DeliveryAttemptModel::STATUS_SENT)
        ->and($counts->invoke($controller)['attention'])->toBe($before['attention'])
        ->and($activity->invoke($controller, 1, 8, (int)$variant->id)['entries'][0]['occurredAt'])->toBeInstanceOf(DateTimeInterface::class);

    // A final failure with no retry left is what the alert exists for.
    $settings->maximumAttempts = 1;
    $failing = $this->createVariant();
    $this->createSubscription($failing, 'alert-final@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($failing, 1);
    $failedRun = BackInStock::$plugin->getAvailability()->evaluate((int)$failing->id, (int)$failing->siteId);
    $failedAttempt = DeliveryAttempt::find()->where(['runId' => $failedRun->id])->one();
    withMailResult(false, fn() => BackInStock::$plugin->getDelivery()->deliver((int)$failedAttempt->id));

    expect($counts->invoke($controller)['failed'])->toBe($before['failed'] + 1);
});

it('reports template errors as a retryable failure', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'render@example.test');
    $service = BackInStock::$plugin->getService();
    $handler = function(): void {
        throw new Twig\Error\RuntimeError('Broken template');
    };
    $service->on(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);

    try {
        $result = $service->sendSubscriptionMessage($subscription, 'back_in_stock_available');
    } finally {
        $service->off(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);
    }

    expect($result['status'])->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($result['code'])->toBe('render-failed');
});

it('passes lifecycle links to the System Message as markup, so their query survives Markdown', function() {
    // The cancel link carries `uid` and `cancellationToken`. From Twig 3.31.1 (Craft 5.12.4) Craft escapes the HTML
    // body, and a plain string's `&` was then encoded again inside the Markdown link, which broke it.
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'links@example.test');
    $service = BackInStock::$plugin->getService();
    $sent = [];
    $handler = function(verbb\backinstock\events\SubscriptionMessageEvent $event) use (&$sent): void {
        $sent[] = $event->message;
    };
    $service->on(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);

    try {
        withMailResult(true, fn() => $service->sendSubscriptionMessage($subscription, 'back_in_stock_available'));
    } finally {
        $service->off(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);
    }

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->variables['cancelUrl'])->toBeInstanceOf(Twig\Markup::class)
        ->and((string)$sent[0]->variables['cancelUrl'])->toContain('&cancellationToken=');

    $html = (string)$sent[0]->getSymfonyEmail()->getHtmlBody();
    expect($html)->toContain('&amp;cancellationToken=')->not->toContain('&amp;amp;');
});

it('keeps the variant parameter in the availability System Message product link', function() {
    // Commerce adds `variant` to the product URL, so it follows an `&` when the product URL already has a query
    // string, such as `index.php?p=` on sites that don't omit the script name.
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'variant-link@example.test');
    $service = BackInStock::$plugin->getService();
    $sent = [];
    $urlHandler = function(DefineUrlEvent $event): void {
        $event->url = 'https://example.test/index.php?p=shoes/variant-link';
    };
    $sendHandler = function(verbb\backinstock\events\SubscriptionMessageEvent $event) use (&$sent): void {
        $sent[] = $event->message;
    };
    Event::on(Product::class, Element::EVENT_DEFINE_URL, $urlHandler);
    $service->on(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $sendHandler);

    try {
        withMailResult(true, fn() => $service->sendSubscriptionMessage($subscription, 'back_in_stock_available'));
    } finally {
        Event::off(Product::class, Element::EVENT_DEFINE_URL, $urlHandler);
        $service->off(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $sendHandler);
    }

    expect($sent)->toHaveCount(1);

    $email = $sent[0]->getSymfonyEmail();
    expect((string)$email->getHtmlBody())->toContain('href="https://example.test/index.php?p=shoes/variant-link&amp;variant=' . $variant->id . '"')
        ->not->toContain('&amp;amp;')
        ->and((string)$email->getTextBody())->toContain('(https://example.test/index.php?p=shoes/variant-link&variant=' . $variant->id . ')');
});

it('loads email templates set with an alias for a folder under the templates path', function() {
    // The settings fields suggest aliases, and `@templates` expands to a filesystem path the view can't load by name.
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $folder = 'bis-alias-' . StringHelper::randomString(6);
    $templatesPath = Craft::$app->getPath()->getSiteTemplatesPath();
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'alias@example.test');
    $service = BackInStock::$plugin->getService();
    $sent = [];
    $handler = function(verbb\backinstock\events\SubscriptionMessageEvent $event) use (&$sent): void {
        $sent[] = $event->message;
    };

    FileHelper::writeToFile("$templatesPath/$folder/available.twig", 'Alias template for {{ variant.title }}');
    $_SERVER['BIS_TEST_EMAIL_TEMPLATE'] = "@templates/$folder/available";
    $service->on(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);

    try {
        $settings->emailTemplate = "$folder/available";
        $plainTemplate = $settings->getEmailTemplate();
        $settings->confirmationEmailTemplate = '$BIS_TEST_EMAIL_TEMPLATE';
        $envTemplate = $settings->getConfirmationEmailTemplate();
        $settings->emailTemplate = "@templates/$folder/available";
        $aliasTemplate = $settings->getEmailTemplate();

        withMailResult(true, function() use ($service, $subscription, $settings, &$result): void {
            $result = $service->sendSubscriptionMessage($subscription, 'back_in_stock_available', $settings->getEmailTemplate(), $settings->emailSubject);
        });
    } finally {
        $service->off(verbb\backinstock\services\Service::EVENT_BEFORE_SEND_SUBSCRIPTION_MESSAGE, $handler);
        unset($_SERVER['BIS_TEST_EMAIL_TEMPLATE']);
        FileHelper::removeDirectory("$templatesPath/$folder");
    }

    expect($result)->toBe(['status' => DeliveryAttemptModel::STATUS_SENT, 'code' => null, 'message' => null])
        ->and($aliasTemplate)->toBe("$folder/available")
        ->and($envTemplate)->toBe("$folder/available")
        ->and($plainTemplate)->toBe("$folder/available")
        ->and($sent)->toHaveCount(1)
        ->and((string)$sent[0]->getSymfonyEmail()->getHtmlBody())->toContain('Alias template for ' . $variant->title);
});

it('renders the cancellation prompt with a form and results without one', function() {
    $view = Craft::$app->getView();
    $variables = ['language' => 'en', 'message' => 'Stop <now>?', 'homeUrl' => 'https://example.test/', 'siteName' => 'Example'];
    $prompt = $view->renderTemplate('craft-commerce-back-in-stock/lifecycle', $variables + ['needsConfirmation' => true], View::TEMPLATE_MODE_CP);
    $result = $view->renderTemplate('craft-commerce-back-in-stock/lifecycle', $variables + ['needsConfirmation' => false], View::TEMPLATE_MODE_CP);

    expect($prompt)->toContain('method="post"')
        ->and($prompt)->toContain('Stop &lt;now&gt;?')
        ->and($result)->not->toContain('<form');
});

it('expires requests by last update and also runs retention during garbage collection', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->activeExpiry = 30;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $legacy = $this->createSubscription($variant, 'legacy-age@example.test');
    $stale = $this->createSubscription($variant, 'stale@example.test');
    $old = Db::prepareDateForDb((new DateTime())->modify('-2 years'));
    Subscription::updateAll(['dateCreated' => $old], ['id' => $legacy->id]);
    Subscription::updateAll(['dateCreated' => $old, 'dateUpdated' => $old], ['id' => $stale->id]);

    Craft::$app->getGc()->trigger(Gc::EVENT_RUN);

    $legacy->refresh();
    $stale->refresh();

    expect($legacy->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and($stale->state)->toBe(SubscriptionModel::STATE_EXPIRED);
});

it('upgrades real 4.1 subscription rows and can resume after a failed attempt', function() {
    // A prefixed connection keeps this DDL away from the suite's installed schema and rollback transaction.
    $db = clone Craft::$app->getDb();
    $db->tablePrefix = 'bisup_';
    $projectConfig = Craft::$app->getProjectConfig();
    $policyPath = 'plugins.craft-commerce-back-in-stock.settings.notificationPolicy';
    $originalPolicy = $projectConfig->get($policyPath);
    $emailTemplatePath = 'plugins.craft-commerce-back-in-stock.settings.emailTemplate';
    $confirmationTemplatePath = 'plugins.craft-commerce-back-in-stock.settings.confirmationEmailTemplate';
    $tables = ['backinstock_delivery_attempts', 'backinstock_runs', 'backinstock_records', 'commerce_site_stores', 'commerce_variants', 'commerce_stores', 'users'];

    $dropTables = function() use ($db, $tables): void {
        foreach ($tables as $table) {
            if ($db->tableExists("{{%$table}}")) {
                $db->createCommand()->dropTable("{{%$table}}")->execute();
            }
        }
    };
    $dropTables();

    try {
        foreach (['users', 'commerce_stores', 'commerce_variants'] as $table) {
            $db->createCommand()->createTable("{{%$table}}", ['id' => 'pk'])->execute();
        }

        $db->createCommand()->createTable('{{%commerce_site_stores}}', ['siteId' => 'integer', 'storeId' => 'integer'])->execute();
        $db->createCommand()->createTable('{{%backinstock_records}}', [
            'id' => 'pk',
            'email' => "string(255) NOT NULL DEFAULT ''",
            'variantId' => 'integer',
            'siteId' => 'integer',
            'locale' => 'string(12)',
            'options' => 'text',
            'isNotified' => 'boolean',
            'pendingKey' => 'char(64)',
            'dateCreated' => 'datetime NOT NULL',
            'dateUpdated' => 'datetime NOT NULL',
            'uid' => 'char(36)',
        ])->execute();
        $db->createCommand()->insert('{{%commerce_stores}}', ['id' => 7])->execute();
        $db->createCommand()->insert('{{%commerce_site_stores}}', ['siteId' => 3, 'storeId' => 7])->execute();

        $now = '2024-01-01 00:00:00';
        $rows = [
            'waiting' => ['Mixed.Case@Example.test', false],
            'notified' => ['done@example.test', true],
            'blank-one' => ['', false],
            'blank-two' => ['', false],
        ];

        foreach ($rows as [$email, $isNotified]) {
            $db->createCommand()->insert('{{%backinstock_records}}', [
                'email' => $email,
                'variantId' => 11,
                'siteId' => 3,
                'locale' => 'en-US',
                'isNotified' => $isNotified,
                'pendingKey' => $isNotified ? null : Log::createPendingKey($email, 11, 3, 'en-US'),
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
        }

        // Run the migration twice: MySQL keeps the DDL from an interrupted attempt, so the retry starts mid-way.
        (new m261005_000000_subscription_lifecycle(['db' => $db]))->safeUp();
        (new m261005_000000_subscription_lifecycle(['db' => $db]))->safeUp();
        (new m261005_010000_canonical_active_identity(['db' => $db]))->safeUp();

        $migrated = (new Query())->from('{{%backinstock_records}}')->orderBy(['id' => SORT_ASC])->all($db);

        expect($migrated[0]['state'])->toBe(SubscriptionModel::STATE_ACTIVE)
            ->and($migrated[0]['activeKey'])->toBe(SubscriptionModel::createActiveKey('mixed.case@example.test', 11, 3, 7, 'en-US'))
            ->and($migrated[0]['recipientKey'])->toBe(SubscriptionModel::createRecipientKey('mixed.case@example.test'))
            ->and((int)$migrated[0]['storeId'])->toBe(7)
            ->and($migrated[1]['state'])->toBe(SubscriptionModel::STATE_NOTIFIED)
            ->and($migrated[1]['activeKey'])->toBeNull()
            ->and(substr($migrated[1]['notifiedAt'], 0, 10))->toBe('2024-01-01')
            ->and(substr($migrated[0]['dateCreated'], 0, 10))->toBe('2024-01-01')
            ->and(substr($migrated[0]['dateUpdated'], 0, 10))->not->toBe('2024-01-01')
            ->and($migrated[2]['state'])->toBe(SubscriptionModel::STATE_CANCELLED)
            ->and($migrated[2]['cancelSource'])->toBe('upgrade')
            ->and($migrated[3]['state'])->toBe(SubscriptionModel::STATE_CANCELLED)
            ->and($migrated[3]['activeKey'])->toBeNull()
            ->and($db->tableExists('{{%backinstock_runs}}'))->toBeTrue()
            ->and($db->tableExists('{{%backinstock_delivery_attempts}}'))->toBeTrue();

        if ($originalPolicy === null) {
            expect($projectConfig->get($policyPath))->toBe(Settings::NOTIFICATION_POLICY_ALL);
        }

        expect($projectConfig->get($emailTemplatePath))->toBe('craft-commerce-back-in-stock/emails/notification')
            ->and($projectConfig->get($confirmationTemplatePath))->toBe('craft-commerce-back-in-stock/emails/confirmation');
    } finally {
        $dropTables();
        $db->close();

        if ($originalPolicy === null) {
            $projectConfig->remove($policyPath);
        }

        $projectConfig->remove($emailTemplatePath);
        $projectConfig->remove($confirmationTemplatePath);
    }
});

it('upgrades 4.1 subscription rows that belong to a deleted site', function() {
    // A prefixed connection keeps this DDL away from the suite's installed schema and rollback transaction.
    $db = clone Craft::$app->getDb();
    $db->tablePrefix = 'bisds_';
    $projectConfig = Craft::$app->getProjectConfig();
    $policyPath = 'plugins.craft-commerce-back-in-stock.settings.notificationPolicy';
    $originalPolicy = $projectConfig->get($policyPath);
    $emailTemplatePath = 'plugins.craft-commerce-back-in-stock.settings.emailTemplate';
    $confirmationTemplatePath = 'plugins.craft-commerce-back-in-stock.settings.confirmationEmailTemplate';
    $tables = ['backinstock_delivery_attempts', 'backinstock_runs', 'backinstock_records', 'commerce_site_stores', 'commerce_variants', 'commerce_stores', 'users'];

    $dropTables = function() use ($db, $tables): void {
        foreach ($tables as $table) {
            if ($db->tableExists("{{%$table}}")) {
                $db->createCommand()->dropTable("{{%$table}}")->execute();
            }
        }
    };
    $dropTables();

    try {
        foreach (['users', 'commerce_variants'] as $table) {
            $db->createCommand()->createTable("{{%$table}}", ['id' => 'pk'])->execute();
        }

        $db->createCommand()->createTable('{{%commerce_stores}}', ['id' => 'pk', 'primary' => 'boolean NOT NULL'])->execute();
        $db->createCommand()->createTable('{{%commerce_site_stores}}', ['siteId' => 'integer', 'storeId' => 'integer'])->execute();
        $db->createCommand()->createTable('{{%backinstock_records}}', [
            'id' => 'pk',
            'email' => "string(255) NOT NULL DEFAULT ''",
            'variantId' => 'integer',
            'siteId' => 'integer',
            'locale' => 'string(12)',
            'options' => 'text',
            'isNotified' => 'boolean',
            'pendingKey' => 'char(64)',
            'dateCreated' => 'datetime NOT NULL',
            'dateUpdated' => 'datetime NOT NULL',
            'uid' => 'char(36)',
        ])->execute();
        $db->createCommand()->insert('{{%commerce_stores}}', ['id' => 5, 'primary' => true])->execute();
        $db->createCommand()->insert('{{%commerce_stores}}', ['id' => 7, 'primary' => false])->execute();

        // Site 4 was deleted: Commerce removes its store mapping straight away, but the soft-deleted site keeps
        // its requests until garbage collection removes the site.
        $db->createCommand()->insert('{{%commerce_site_stores}}', ['siteId' => 3, 'storeId' => 7])->execute();

        $now = '2024-01-01 00:00:00';
        $rows = [
            'live' => ['live@example.test', 3, false],
            'deleted-waiting' => ['waiting@example.test', 4, false],
            'deleted-notified' => ['done@example.test', 4, true],
        ];

        foreach ($rows as [$email, $siteId, $isNotified]) {
            $db->createCommand()->insert('{{%backinstock_records}}', [
                'email' => $email,
                'variantId' => 11,
                'siteId' => $siteId,
                'locale' => 'en-US',
                'isNotified' => $isNotified,
                'pendingKey' => $isNotified ? null : Log::createPendingKey($email, 11, $siteId, 'en-US'),
                'dateCreated' => $now,
                'dateUpdated' => $now,
                'uid' => StringHelper::UUID(),
            ])->execute();
        }

        (new m261005_000000_subscription_lifecycle(['db' => $db]))->safeUp();
        (new m261005_010000_canonical_active_identity(['db' => $db]))->safeUp();

        $migrated = (new Query())->from('{{%backinstock_records}}')->orderBy(['id' => SORT_ASC])->all($db);

        expect($migrated[0]['state'])->toBe(SubscriptionModel::STATE_ACTIVE)
            ->and((int)$migrated[0]['storeId'])->toBe(7)
            ->and($migrated[0]['activeKey'])->toBe(SubscriptionModel::createActiveKey('live@example.test', 11, 3, 7, 'en-US'))
            ->and($migrated[1]['state'])->toBe(SubscriptionModel::STATE_CANCELLED)
            ->and($migrated[1]['cancelSource'])->toBe('upgrade')
            ->and(substr($migrated[1]['cancelledAt'], 0, 10))->toBe('2024-01-01')
            ->and($migrated[1]['activeKey'])->toBeNull()
            ->and((int)$migrated[1]['storeId'])->toBe(5)
            ->and($migrated[2]['state'])->toBe(SubscriptionModel::STATE_NOTIFIED)
            ->and(substr($migrated[2]['notifiedAt'], 0, 10))->toBe('2024-01-01')
            ->and((int)$migrated[2]['storeId'])->toBe(5);
    } finally {
        $dropTables();
        $db->close();

        if ($originalPolicy === null) {
            $projectConfig->remove($policyPath);
        }

        $projectConfig->remove($emailTemplatePath);
        $projectConfig->remove($confirmationTemplatePath);
    }
});

it('keeps the legacy notification date when upgrading directly from 4.1.8 or earlier', function() {
    // A prefixed connection keeps this DDL away from the suite's installed schema and rollback transaction.
    $db = clone Craft::$app->getDb();
    $db->tablePrefix = 'bisold_';
    $primarySiteId = (int)Craft::$app->getSites()->getPrimarySite()->id;
    $projectConfig = Craft::$app->getProjectConfig();
    $configPaths = [
        'plugins.craft-commerce-back-in-stock.settings.notificationPolicy',
        'plugins.craft-commerce-back-in-stock.settings.emailTemplate',
        'plugins.craft-commerce-back-in-stock.settings.confirmationEmailTemplate',
    ];
    $originalConfig = array_combine($configPaths, array_map(fn(string $path) => $projectConfig->get($path), $configPaths));
    $tables = ['backinstock_delivery_attempts', 'backinstock_runs', 'backinstock_records', 'commerce_site_stores', 'commerce_variants', 'commerce_stores', 'users', 'sites'];

    $dropTables = function() use ($db, $tables): void {
        foreach ($tables as $table) {
            if ($db->tableExists("{{%$table}}")) {
                $db->createCommand()->dropTable("{{%$table}}")->execute();
            }
        }
    };
    $dropTables();

    try {
        foreach (['users', 'commerce_stores', 'commerce_variants', 'sites'] as $table) {
            $db->createCommand()->createTable("{{%$table}}", ['id' => 'pk'])->execute();
        }

        $db->createCommand()->createTable('{{%commerce_site_stores}}', ['siteId' => 'integer', 'storeId' => 'integer'])->execute();

        // The 4.1.8 shape has no siteId or pendingKey, so the 4.1.9 and 4.1.10 migrations run in the same update.
        $db->createCommand()->createTable('{{%backinstock_records}}', [
            'id' => 'pk',
            'email' => "string(255) NOT NULL DEFAULT ''",
            'variantId' => 'integer NOT NULL',
            'locale' => 'string(255)',
            'options' => 'text',
            'isNotified' => 'boolean DEFAULT 0',
            'dateCreated' => 'datetime NOT NULL',
            'dateUpdated' => 'datetime NOT NULL',
            'uid' => 'char(36)',
        ])->execute();
        $db->createCommand()->insert('{{%sites}}', ['id' => $primarySiteId])->execute();
        $db->createCommand()->insert('{{%commerce_stores}}', ['id' => 7])->execute();
        $db->createCommand()->insert('{{%commerce_site_stores}}', ['siteId' => $primarySiteId, 'storeId' => 7])->execute();

        // 4.1 saved the record when it sent the notification, so dateUpdated is the send date.
        $rows = [
            ['done@example.test', true, '2023-12-15 09:00:00', '2024-01-01 00:00:00'],
            ['waiting@example.test', false, '2024-02-01 00:00:00', '2024-02-01 00:00:00'],
        ];

        foreach ($rows as [$email, $isNotified, $dateCreated, $dateUpdated]) {
            $db->createCommand()->insert('{{%backinstock_records}}', [
                'email' => $email,
                'variantId' => 11,
                'locale' => 'en-US',
                'options' => '[]',
                'isNotified' => $isNotified,
                'dateCreated' => $dateCreated,
                'dateUpdated' => $dateUpdated,
                'uid' => StringHelper::UUID(),
            ])->execute();
        }

        (new m261001_000000_add_site_id(['db' => $db]))->safeUp();
        (new m261003_000000_subscription_controls(['db' => $db]))->safeUp();
        (new m261005_000000_subscription_lifecycle(['db' => $db]))->safeUp();
        (new m261005_010000_canonical_active_identity(['db' => $db]))->safeUp();

        $migrated = (new Query())->from('{{%backinstock_records}}')->orderBy(['id' => SORT_ASC])->all($db);

        // Expiry and retention still count from the upgrade, as m261005 resets dateUpdated.
        expect((int)$migrated[0]['siteId'])->toBe($primarySiteId)
            ->and($migrated[0]['state'])->toBe(SubscriptionModel::STATE_NOTIFIED)
            ->and(substr($migrated[0]['notifiedAt'], 0, 10))->toBe('2024-01-01')
            ->and(substr($migrated[0]['dateUpdated'], 0, 10))->not->toBe('2024-01-01')
            ->and($migrated[1]['state'])->toBe(SubscriptionModel::STATE_ACTIVE)
            ->and($migrated[1]['notifiedAt'])->toBeNull()
            ->and(substr($migrated[1]['dateUpdated'], 0, 10))->not->toBe('2024-02-01');
    } finally {
        $dropTables();
        $db->close();

        foreach ($originalConfig as $path => $value) {
            if ($value === null) {
                $projectConfig->remove($path);
            }
        }
    }
});

it('erases a person from every subscription while keeping run history', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $waitingVariant = $this->createVariant();
    $selectedVariant = $this->createVariant();
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $waiting = $this->createSubscription($waitingVariant, 'Erase.Me@example.test');
    $selected = $this->createSubscription($selectedVariant, 'erase.me@example.test');
    $other = $this->createSubscription($waitingVariant, 'keep@example.test');

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($selectedVariant, 5);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$selectedVariant->id, (int)$selectedVariant->siteId);
    $attempt = DeliveryAttempt::find()->where(['runId' => $run->id, 'subscriptionId' => $selected->id])->one();
    withMailResult(false, fn() => BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id));
    $attempt->refresh();
    $attempt->errorMessage = '550 mailbox erase.me@example.test rejected';
    $attempt->save(false);
    $retry = DeliveryAttempt::find()->where(['runId' => $run->id, 'attemptNumber' => 2])->one();

    $sources = [];
    $handler = function($event) use (&$sources): void {
        $sources[] = [$event->source, $event->subscription->email];
    };
    $subscriptions->on($subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $handler);

    try {
        $erased = $subscriptions->eraseRecipient($waiting);
    } finally {
        $subscriptions->off($subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $handler);
    }

    $blankKey = SubscriptionModel::createRecipientKey('');

    foreach ([$waiting, $selected] as $subscription) {
        $subscription->refresh();

        expect($subscription->state)->toBe(SubscriptionModel::STATE_CANCELLED)
            ->and($subscription->cancelSource)->toBe('operator')
            ->and($subscription->email)->toBe('')
            ->and($subscription->recipientKey)->toBe($blankKey)
            ->and($subscription->activeKey)->toBeNull();
    }

    $attempt->refresh();
    $other->refresh();

    // Listeners need to see who is leaving before the address is gone.
    expect($erased)->toBe(2)
        ->and($sources)->toHaveCount(2)
        ->and($sources[0][0])->toBe('operator')
        ->and($sources[0][1])->not->toBe('')
        ->and($attempt->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and($attempt->errorCode)->not->toBeNull()
        ->and($attempt->errorMessage)->toBeNull()
        ->and($other->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and($other->email)->toBe('keep@example.test');

    // The retry already queued must not reach a mailer with no address.
    $sent = 0;
    $mailer = Craft::$app->getMailer();
    $counter = function() use (&$sent): void {
        $sent++;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $counter);

    try {
        BackInStock::$plugin->getDelivery()->deliver((int)$retry->id);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $counter);
    }

    $retry->refresh();

    expect($sent)->toBe(0)
        ->and($retry->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED);

    // Erased rows share a blank key, which must not pull in other people's scrubbed rows.
    expect($subscriptions->eraseRecipient($waiting))->toBe(1);

    // Erasing doesn't block that person from asking again.
    $returning = $this->createSubscription($waitingVariant, 'erase.me@example.test');

    expect($returning->state)->toBe(SubscriptionModel::STATE_ACTIVE);
});

it('drops queued confirmation emails once a subscription has been cancelled', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription = $this->createSubscription($variant, 'queued@example.test');
    $job = new SendSubscriptionMessage([
        'subscriptionId' => $subscription->id,
        'messageKey' => 'back_in_stock_confirmation',
    ]);
    $sent = 0;
    $mailer = Craft::$app->getMailer();
    $counter = function() use (&$sent): void {
        $sent++;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $counter);

    try {
        withMailResult(true, fn() => $job->execute(Craft::$app->getQueue()));
        $sentWhileActive = $sent;

        $subscriptions->cancel($subscription, 'operator');
        withMailResult(true, fn() => $job->execute(Craft::$app->getQueue()));

        $subscriptions->eraseRecipient($subscription);
        withMailResult(true, fn() => $job->execute(Craft::$app->getQueue()));
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $counter);
    }

    expect($sentWhileActive)->toBe(1)
        ->and($sent)->toBe(1);
});

it('does not tell a customer notifications have stopped when an old cancellation link finds a finished request', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $notified = $this->createSubscription($variant, 'again@example.test');
    $subscriptions->markNotified($notified);
    $expired = $this->createSubscription($variant, 'again@example.test');
    $expired->state = SubscriptionModel::STATE_EXPIRED;
    $expired->activeKey = null;
    $expired->pendingKey = null;
    $expired->save(false);

    // The customer subscribed again after both finished, and that request is still waiting.
    $waiting = $this->createSubscription($variant, 'again@example.test');
    $notifiedPage = openCancellationLink($notified);
    $expiredPage = openCancellationLink($expired);
    $waiting->refresh();

    expect($notifiedPage['success'])->toBeTrue()
        ->and($notifiedPage['message'])->toBe('This back-in-stock notification has already been sent.')
        ->and($expiredPage['success'])->toBeTrue()
        ->and($expiredPage['message'])->toBe('This back-in-stock notification is no longer active.')
        ->and($waiting->state)->toBe(SubscriptionModel::STATE_ACTIVE);

    // A waiting request's own link still asks for confirmation before cancelling.
    $prompt = openCancellationLink($waiting);

    expect($prompt['requiresPost'] ?? false)->toBeTrue();
});

it('counts each variant and restock run once when reconciling subscribers on several sites of one store', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();

    // A second site in the primary site's group, which Commerce assigns to the primary store.
    $otherSite = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Reconcile Site',
        'handle' => 'reconcileSite' . bin2hex(random_bytes(4)),
        'language' => $primarySite->language,
        'hasUrls' => false,
        'primary' => false,
        'enabled' => true,
    ]);
    expect($sites->saveSite($otherSite))->toBeTrue();

    try {
        $variant = $this->createVariant(0, null, [$otherSite->id]);
        $otherSiteVariant = Variant::find()->id($variant->id)->siteId($otherSite->id)->status(null)->one();

        expect($otherSiteVariant)->not->toBeNull()
            ->and($otherSiteVariant->storeId)->toBe($variant->storeId);

        $this->createSubscription($variant, 'reconcile-primary@example.test');
        $this->createSubscription($otherSiteVariant, 'reconcile-other@example.test');
        $availability = BackInStock::$plugin->getAvailability();

        $outOfStock = $availability->reconcile();
        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
        $inStock = $availability->reconcile();

        expect(['outOfStock' => $outOfStock, 'inStock' => $inStock])->toBe([
            'outOfStock' => ['evaluated' => 1, 'runs' => 0],
            'inStock' => ['evaluated' => 1, 'runs' => 1],
        ]);

        // Both sites still share the store's single run, with one attempt per subscriber.
        $runs = RestockRun::find()->where(['variantId' => $variant->id])->all();

        expect($runs)->toHaveCount(1)
            ->and((int)DeliveryAttempt::find()->where(['runId' => $runs[0]->id])->count())->toBe(2);
    } finally {
        // Keeps the in-memory site list in step with the database once the test transaction rolls back.
        $sites->deleteSite($otherSite);
    }
});
