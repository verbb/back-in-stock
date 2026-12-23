<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\commerce\elements\Variant;
use craft\commerce\models\SiteStore;
use craft\commerce\models\Store;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\Stores;
use craft\models\Site;

use Symfony\Component\Mailer\Transport;

use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function storeChangeAttempts(RestockRun $run): array
{
    return DeliveryAttempt::find()->where(['runId' => $run->id])->orderBy(['id' => SORT_ASC])->all();
}

/**
 * Commerce keeps its site-to-store mappings for the rest of the request, so a test that changes them clears that copy.
 */
function forgetSiteStores(): void
{
    (new ReflectionProperty(Stores::class, '_allSiteStores'))->setValue(Commerce::getInstance()->getStores(), null);
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    $sites = Craft::$app->getSites();
    $stores = Commerce::getInstance()->getStores();
    $primarySite = $sites->getPrimarySite();
    $suffix = bin2hex(random_bytes(4));
    $createSite = function(string $handle) use ($sites, $primarySite, $suffix): Site {
        $site = new Site([
            'groupId' => $primarySite->groupId,
            'name' => $handle . ' ' . $suffix,
            'handle' => $handle . $suffix,
            'language' => $primarySite->language,
            'hasUrls' => false,
            'primary' => false,
            'enabled' => true,
        ]);
        expect($sites->saveSite($site))->toBeTrue();

        return $site;
    };

    // Commerce puts new sites in the primary store, and every store needs a site, so the other store gets its own.
    $this->movingSite = $createSite('movingSite');
    $this->otherStoreSite = $createSite('otherStoreSite');
    // Element queries only filter by site once Craft knows there's more than one, which it remembers per request.
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);
    $this->otherStore = new Store([
        'name' => 'Other Store ' . $suffix,
        'handle' => 'otherStore' . $suffix,
        'primary' => false,
        'currency' => 'USD',
    ]);
    expect($stores->saveStore($this->otherStore))->toBeTrue()
        ->and($stores->saveSiteStore(new SiteStore(['siteId' => $this->otherStoreSite->id, 'storeId' => $this->otherStore->id])))->toBeTrue();
    forgetSiteStores();

    $this->variant = $this->createVariant(0, null, [$this->movingSite->id, $this->otherStoreSite->id]);

    // Tracked in the other store too, which has no stock there.
    $otherStoreVariant = Variant::find()->id($this->variant->id)->siteId($this->otherStoreSite->id)->status(null)->one();
    $otherStoreVariant->inventoryTracked = true;
    expect(Craft::$app->getElements()->saveElement($otherStoreVariant))->toBeTrue();

    $this->moveSite = function() use ($stores): void {
        expect($stores->saveSiteStore(new SiteStore(['siteId' => $this->movingSite->id, 'storeId' => $this->otherStore->id])))->toBeTrue();
        forgetSiteStores();

        $movedVariant = BackInStock::$plugin->getService()->getLiveVariant((int)$this->variant->id, (int)$this->movingSite->id);
        expect($movedVariant->storeId)->toBe($this->otherStore->id)
            ->and(BackInStock::$plugin->getService()->isVariantInStock($movedVariant))->toBeFalse();
    };
});

afterEach(function() {
    // Keeps the in-memory sites and stores in step with the database once the test transaction rolls back. Deleting
    // the store first returns its sites to the primary store, so neither delete leaves a site without one.
    Commerce::getInstance()->getStores()->deleteStore($this->otherStore);
    forgetSiteStores();
    $sites = Craft::$app->getSites();
    $sites->deleteSite($this->movingSite);
    $sites->deleteSite($this->otherStoreSite);
    forgetSiteStores();
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);
});

it('leaves requests from a site that moved to another store out of its original store’s restocks', function() {
    BackInStock::$plugin->getSettings()->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $variant = $this->variant;
    $moved = $this->createSubscription(Variant::find()->id($variant->id)->siteId($this->movingSite->id)->status(null)->one(), 'store-moved@example.test');
    $staying = $this->createSubscription($variant, 'store-staying@example.test');
    ($this->moveSite)();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = storeChangeAttempts($run);

    // The moved request stays with the store it was made in, but isn't notified from it.
    expect((int)$moved->storeId)->toBe((int)$run->storeId)
        ->and(array_map(fn(DeliveryAttempt $attempt) => (int)$attempt->subscriptionId, $attempts))->toBe([(int)$staying->id])
        ->and($run->eligibleCount)->toBe(1);

    BackInStock::$plugin->getDelivery()->deliver((int)$attempts[0]->id);
    $run->refresh();
    $moved->refresh();

    expect($run->sentCount)->toBe(1)
        ->and($run->availabilityKey)->not->toBeNull()
        ->and($moved->state)->toBe(SubscriptionModel::STATE_ACTIVE);
});

it('releases the place of a send whose site moved to another store without closing the restock', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchSize = 1;
    $settings->batchDelay = 90;
    $variant = $this->variant;
    $moved = $this->createSubscription(Variant::find()->id($variant->id)->siteId($this->movingSite->id)->status(null)->one(), 'place-moved@example.test');
    $staying = $this->createSubscription($variant, 'place-staying@example.test');
    $next = $this->createSubscription($variant, 'place-next@example.test');
    $delivery = BackInStock::$plugin->getDelivery();

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attempts = DeliveryAttempt::find()->where(['runId' => $run->id])->indexBy('subscriptionId')->all();

    expect(array_keys($attempts))->toBe([(int)$moved->id, (int)$staying->id]);

    // The site moves to a store without stock while the first send is waiting for its batch.
    ($this->moveSite)();
    $jobs = [];
    $captureEvaluations = function(PushEvent $event) use (&$jobs): void {
        if ($event->job instanceof EvaluateAvailability) {
            $jobs[] = $event->job;
        }
    };
    Craft::$app->getQueue()->on(Queue::EVENT_BEFORE_PUSH, $captureEvaluations);

    try {
        $delivery->deliver((int)$attempts[$moved->id]->id);
    } finally {
        Craft::$app->getQueue()->off(Queue::EVENT_BEFORE_PUSH, $captureEvaluations);
    }

    $run->refresh();
    $attempts[$moved->id]->refresh();
    $attempts[$staying->id]->refresh();

    // The other store's stock says nothing about this restock, so it stays open and the next send still goes out.
    expect($attempts[$moved->id]->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
        ->and($attempts[$moved->id]->errorCode)->toBe('variant-unavailable')
        ->and($run->availabilityKey)->not->toBeNull()
        ->and($attempts[$staying->id]->status)->toBe(DeliveryAttemptModel::STATUS_PENDING)
        ->and($jobs)->toHaveCount(1);

    // The released place goes to the next customer waiting in this store.
    $jobs[0]->execute(Craft::$app->getQueue());
    $run->refresh();

    expect(array_map(fn(DeliveryAttempt $attempt) => [(int)$attempt->subscriptionId, (int)$attempt->attemptNumber], storeChangeAttempts($run)))->toBe([
        [(int)$moved->id, 1],
        [(int)$staying->id, 1],
        [(int)$next->id, 1],
    ]);

    $delivery->deliver((int)$attempts[$staying->id]->id);
    $run->refresh();

    expect($run->sentCount)->toBe(1)
        ->and($run->availabilityKey)->not->toBeNull();
});
