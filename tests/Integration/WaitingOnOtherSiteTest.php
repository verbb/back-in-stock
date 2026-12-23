<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Product;
use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\models\Site;
use craft\web\View;

use Symfony\Component\Mailer\Transport;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();

    // A second site in the primary site's group, which Commerce assigns to the primary store.
    $this->otherSite = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Waiting Site',
        'handle' => 'waitingSite' . bin2hex(random_bytes(4)),
        'language' => $primarySite->language,
        'hasUrls' => false,
        'primary' => false,
        'enabled' => true,
    ]);
    expect($sites->saveSite($this->otherSite))->toBeTrue();

    // Craft checks once per process whether there's more than one site, and element queries ignore their site if there isn't.
    Craft::$app->getIsMultiSite(true, true);

    $this->setOtherSite = function(Variant $variant, bool $enabled): void {
        $product = Product::find()->id($variant->primaryOwnerId)->siteId($this->otherSite->id)->status(null)->one();
        $product->setEnabledForSite($enabled);
        expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();
    };

    // A variant with people waiting on both sites, whose product is then turned off for the second one.
    $this->createWaiting = function(int $onPrimarySite, int $onOtherSite): Variant {
        $variant = $this->createVariant(0, null, [$this->otherSite->id]);
        $otherVariant = Variant::find()->id($variant->id)->siteId($this->otherSite->id)->status(null)->one();

        foreach ([[$variant, $onPrimarySite], [$otherVariant, $onOtherSite]] as [$siteVariant, $count]) {
            for ($i = 0; $i < $count; $i++) {
                $subscription = $this->createSubscription($siteVariant, "waiting-$siteVariant->siteId-$i@example.test");
                expect((int)$subscription->siteId)->toBe((int)$siteVariant->siteId);
            }
        }

        ($this->setOtherSite)($variant, false);

        return $variant;
    };

    $this->restock = function(Variant $variant, ?int $stock): RestockRun {
        if ($stock === null) {
            $variant->inventoryTracked = false;
            expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();
        } else {
            Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, $stock);
        }

        return ($this->evaluate)($variant);
    };

    $this->evaluate = function(Variant $variant): RestockRun {
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

        foreach (DeliveryAttempt::find()->where(['runId' => $run->id, 'status' => 'pending'])->all() as $attempt) {
            BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id);
        }

        $run->refresh();

        return $run;
    };

    $this->title = function(RestockRun $run): string {
        $controller = new DashboardController('dashboard', BackInStock::$plugin);

        return (new ReflectionMethod($controller, '_notificationActivityPresentation'))->invoke($controller, $run)['title'];
    };

    // The summary on the notification's page, without Craft's own layout, which needs a control panel request.
    $this->summary = function(RestockRun $run): string {
        $controller = new DashboardController('dashboard', BackInStock::$plugin);
        $view = Craft::$app->getView();
        $html = $view->renderTemplate('craft-commerce-back-in-stock/activity-detail', [
            'parentLayout' => $view->getTwig()->createTemplate('{% block content %}{% endblock %}'),
            'bareContent' => true,
            'run' => (new ReflectionMethod($controller, '_decorateRuns'))->invoke($controller, [$run])[0],
            'attempts' => [],
            'attemptTotal' => 0,
            'attemptPageInfo' => null,
            'attemptDates' => [],
            'hasRetries' => false,
            'isStockMatched' => $run->notificationPolicy === Settings::NOTIFICATION_POLICY_STOCK_MATCHED,
            'observedStock' => $run->observedStock,
            'selectionLimit' => $run->observedStock,
            'subscriptions' => [],
            'canManageNotifications' => false,
            'retryableCount' => 0,
            'needsReview' => false,
            'removedCount' => 0,
        ], View::TEMPLATE_MODE_CP);
        preg_match('/<h2>Notification Summary<\/h2>\s*<p>(.*?)<\/p>/s', $html, $matches);

        return trim(html_entity_decode($matches[1]));
    };
});

afterEach(function() {
    // Keeps the in-memory site list in step with the database once the test transaction rolls back.
    Craft::$app->getSites()->deleteSite($this->otherSite);
});

it('counts people waiting on a site where the product is off, without saying they were selected', function(string $policy, ?int $stock, string $summary) {
    BackInStock::$plugin->getSettings()->notificationPolicy = $policy;
    $variant = ($this->createWaiting)(1, 3);
    $run = ($this->restock)($variant, $stock);

    expect([(int)$run->eligibleCount, (int)$run->selectedCount, (int)$run->sentCount])->toBe([4, 1, 1])
        ->and(($this->title)($run))->toBe('Notifications sent')
        ->and(($this->summary)($run))->toStartWith($summary)
        ->and(($this->summary)($run))->not->toContain('veryone waiting was selected')
        ->and((int)Subscription::find()->where(['variantId' => $variant->id, 'state' => 'active'])->count())->toBe(3);

    // They're selected once the product is on for their site, and then the page can say so again.
    ($this->setOtherSite)($variant, true);
    $run = ($this->evaluate)($variant);

    expect([(int)$run->eligibleCount, (int)$run->selectedCount, (int)$run->sentCount])->toBe([4, 4, 4])
        ->and(str_contains(($this->summary)($run), 'veryone waiting was selected'))->toBe($policy === Settings::NOTIFICATION_POLICY_ALL || $stock === null);
})->with([
    'Notify all' => [Settings::NOTIFICATION_POLICY_ALL, 5, '4 subscribers were waiting when stock became available.'],
    'Match available stock' => [Settings::NOTIFICATION_POLICY_STOCK_MATCHED, 5, '4 subscribers were waiting when stock became available. 5 units were in stock'],
    'unlimited stock' => [Settings::NOTIFICATION_POLICY_STOCK_MATCHED, null, '4 subscribers were waiting when stock became available.'],
]);

it('says there was nobody to notify when everyone waiting is on a site where the product is off', function(string $policy) {
    BackInStock::$plugin->getSettings()->notificationPolicy = $policy;
    $variant = ($this->createWaiting)(0, 2);
    $run = ($this->restock)($variant, 5);

    expect([(int)$run->eligibleCount, (int)$run->selectedCount])->toBe([2, 0])
        ->and($run->status)->toBe(RestockRunModel::STATUS_COMPLETED)
        ->and(($this->title)($run))->toBe('No subscribers to notify')
        ->and(($this->summary)($run))->not->toContain('Everyone waiting was selected');

    // The heading is the same once the variant sells out again.
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $run->refresh();

    expect($run->status)->toBe(RestockRunModel::STATUS_CLOSED)
        ->and(($this->title)($run))->toBe('No subscribers to notify');
})->with([Settings::NOTIFICATION_POLICY_ALL, Settings::NOTIFICATION_POLICY_STOCK_MATCHED]);

it('still says when stock is what nobody was selected for', function() {
    // A Stock Threshold below 0 counts a variant with no units as available, which leaves no places to match.
    $run = new RestockRun([
        'status' => RestockRunModel::STATUS_EXHAUSTED,
        'notificationPolicy' => Settings::NOTIFICATION_POLICY_STOCK_MATCHED,
        'subscribersPerUnit' => 1,
        'observedStock' => 0,
        'eligibleCount' => 2,
        'selectedCount' => 0,
    ]);

    expect(($this->title)($run))->toBe('Waiting for available stock');

    $run->status = RestockRunModel::STATUS_CLOSED;

    expect(($this->title)($run))->toBe('Notification sending stopped');
});
