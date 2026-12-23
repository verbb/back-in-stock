<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\queue\jobs\EvaluateWaitingVariants;
use verbb\backinstock\records\DeliveryAttempt;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\models\Site;

use Symfony\Component\Mailer\Transport;
use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Craft's multi-site flag and Commerce's site-to-store list last for the whole process, and saving a site doesn't
 * refresh them, so a test adding sites after others have run would still query as a single-site install.
 */
function refreshDisabledSiteCaches(): void
{
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);
    (new ReflectionProperty(Commerce::getInstance()->getStores(), '_allSiteStores'))->setValue(Commerce::getInstance()->getStores(), null);
}

function createDisabledSiteTestSite(): Site
{
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();

    // A second site in the primary site's group, which Commerce assigns to the primary store.
    $site = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Seasonal Site',
        'handle' => 'seasonalSite' . bin2hex(random_bytes(4)),
        'language' => $primarySite->language,
        'hasUrls' => false,
        'primary' => false,
        'enabled' => true,
    ]);
    expect($sites->saveSite($site))->toBeTrue();
    refreshDisabledSiteCaches();

    return $site;
}

function setDisabledSiteTestSiteEnabled(Site $site, bool $enabled): void
{
    $site->setEnabled($enabled);
    expect(Craft::$app->getSites()->saveSite($site))->toBeTrue();
}

function deleteDisabledSiteTestSite(Site $site): void
{
    // Keeps the in-memory site list in step with the database once the test transaction rolls back.
    Craft::$app->getSites()->deleteSite($site);
    refreshDisabledSiteCaches();
}

/**
 * Runs the callback as a guest site request, such as Craft's web queue runner, which sees enabled sites only.
 */
function asGuestSiteRequest(callable $callback): mixed
{
    $request = Craft::$app->getRequest();
    $request->setIsConsoleRequest(false);

    try {
        return $callback();
    } finally {
        $request->setIsConsoleRequest(null);
    }
}

function capturedJobs(string $class, callable $callback): array
{
    $jobs = [];
    $queue = Craft::$app->getQueue();
    $handler = function(PushEvent $event) use (&$jobs, $class): void {
        if ($event->job instanceof $class) {
            $jobs[] = $event->job;
        }
    };
    $queue->on(Queue::EVENT_BEFORE_PUSH, $handler);

    try {
        $callback();
    } finally {
        $queue->off(Queue::EVENT_BEFORE_PUSH, $handler);
    }

    return $jobs;
}

function useDisabledSiteSettings(): void
{
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->maximumAttempts = 3;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));
}

it('gives no stock-matched place to a subscriber whose site is disabled', function() {
    useDisabledSiteSettings();
    $site = createDisabledSiteTestSite();

    try {
        $variant = $this->createVariant(0, null, [$site->id]);
        $onDisabledSite = $this->createSubscription(Variant::find()->id($variant->id)->siteId($site->id)->one(), 'disabled-site-first@example.test');
        $onPrimarySite = $this->createSubscription($variant, 'disabled-site-second@example.test');
        setDisabledSiteTestSiteEnabled($site, false);

        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
        $selected = array_map('intval', DeliveryAttempt::find()->select('subscriptionId')->where(['runId' => $run->id])->column());

        // The storefront the first subscriber used isn't public, so the unit goes to the next one who can buy it.
        expect($selected)->toBe([(int)$onPrimarySite->id])
            // Both are still waiting, and the notification says so.
            ->and($run->refresh() && $run->eligibleCount === 2)->toBeTrue()
            ->and($onDisabledSite->refresh() && $onDisabledSite->state === 'active')->toBeTrue();
    } finally {
        deleteDisabledSiteTestSite($site);
    }
});

it('cancels a send to a subscriber whose site was disabled after they were selected, whichever runner delivers it', function(bool $guestRunner) {
    useDisabledSiteSettings();
    $site = createDisabledSiteTestSite();

    try {
        $variant = $this->createVariant(0, null, [$site->id]);
        $onDisabledSite = $this->createSubscription(Variant::find()->id($variant->id)->siteId($site->id)->one(), 'disabled-site-selected@example.test');
        $next = $this->createSubscription($variant, 'disabled-site-next@example.test');

        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
        $attempt = DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $onDisabledSite->id]);

        expect($attempt)->not->toBeNull();

        setDisabledSiteTestSiteEnabled($site, false);
        $deliver = fn() => BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id);
        $refills = capturedJobs(EvaluateAvailability::class, fn() => $guestRunner ? asGuestSiteRequest($deliver) : $deliver());
        $attempt->refresh();
        $onDisabledSite->refresh();

        // As for a product that isn't available on the subscriber's site, the place goes back to the waiting list.
        expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
            ->and($attempt->errorCode)->toBe('variant-unavailable')
            ->and($onDisabledSite->state)->toBe('active')
            ->and(array_map(fn(EvaluateAvailability $job) => $job->siteId, $refills))->toBe([(int)$variant->siteId]);

        $refills[0]->execute(Craft::$app->getQueue());

        expect(DeliveryAttempt::find()->where(['runId' => $run->id, 'subscriptionId' => $next->id])->exists())->toBeTrue();
    } finally {
        deleteDisabledSiteTestSite($site);
    }
})->with(['guest web runner' => true, 'console runner' => false]);

it('closes a sold-out run when every site in the store where the product is live is disabled, whichever way it is evaluated', function(string $evaluation) {
    useDisabledSiteSettings();
    $site = createDisabledSiteTestSite();

    try {
        $variant = $this->createVariant(0, null, [$site->id]);
        $onSite = Variant::find()->id($variant->id)->siteId($site->id)->one();
        $this->createSubscription($onSite, 'disabled-site-sold-out@example.test');

        // The product is only for sale on the second site, as for a seasonal storefront.
        $product = $variant->getOwner();
        $product->setEnabledForSite(false);
        expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

        $inventory = Commerce::getInstance()->getInventory();
        $availability = BackInStock::$plugin->getAvailability();
        $inventory->updatePurchasableInventoryLevel($variant, 1);
        $run = $availability->evaluate((int)$variant->id, (int)$site->id);

        expect($run?->availabilityKey)->not->toBeNull();

        // The sell-out's queued evaluation never runs here, so only a later evaluation can close the run.
        setDisabledSiteTestSiteEnabled($site, false);
        $inventory->updatePurchasableInventoryLevel($variant, 0);

        match ($evaluation) {
            'reconcile' => $availability->reconcile(),
            'guest web runner' => asGuestSiteRequest(fn() => $availability->evaluate((int)$variant->id, (int)$site->id)),
            'console runner' => $availability->evaluate((int)$variant->id, (int)$site->id),
        };

        $run->refresh();

        // Left open, the run would absorb the restock after the site is enabled again, with its places used up.
        expect($run->availabilityKey)->toBeNull()
            ->and($run->closedAt)->not->toBeNull();
    } finally {
        deleteDisabledSiteTestSite($site);
    }
})->with(['reconcile', 'guest web runner', 'console runner']);

it('checks availability again when a disabled site is enabled', function() {
    $site = createDisabledSiteTestSite();

    try {
        $queued = fn(bool $enabled) => count(capturedJobs(EvaluateWaitingVariants::class, fn() => setDisabledSiteTestSiteEnabled($site, $enabled)));

        expect($queued(false))->toBe(0)
            ->and($queued(true))->toBe(1)
            ->and($queued(true))->toBe(0);
    } finally {
        deleteDisabledSiteTestSite($site);
    }
});
