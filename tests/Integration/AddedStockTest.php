<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\migrations\m261224_000000_used_places;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Service;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Number;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Site;
use craft\web\View;

use Symfony\Component\Mailer\Transport;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->stockThreshold = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    $this->createWaiting = function(int $count, ?Variant $variant = null): Variant {
        $variant ??= $this->createVariant();

        for ($i = 1; $i <= $count; $i++) {
            $this->createSubscription($variant, "added-stock-$i@example.test");
        }

        return $variant;
    };

    // Each quantity is checked in turn, and the result is how many customers had been selected by then.
    $this->selectedAfter = function(Variant $variant, array $quantities): array {
        return array_map(function(int $quantity) use ($variant): int {
            Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, $quantity);
            $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

            return $run ? (int)$run->selectedCount : 0;
        }, $quantities);
    };
});

it('notifies the next customers when stock is added before the variant sells out', function(int $perUnit, array $quantities, array $selected) {
    BackInStock::$plugin->getSettings()->subscribersPerUnit = $perUnit;
    $variant = ($this->createWaiting)(12);

    expect(($this->selectedAfter)($variant, $quantities))->toBe($selected)
        ->and((int)RestockRun::find()->where(['variantId' => $variant->id])->count())->toBe(1);
})->with([
    'four sell, then four arrive' => [1, [5, 1, 5], [5, 5, 9]],
    'sold one at a time' => [1, [5, 4, 3, 2, 1, 5], [5, 5, 5, 5, 5, 9]],
    'more arrive than sold' => [1, [5, 3, 10], [5, 5, 12]],
    'none sell' => [1, [5, 8], [5, 8]],
    'topped up without ever selling out' => [1, [3, 1, 3, 1, 3, 1, 3], [3, 3, 5, 5, 7, 7, 9]],
    'arrives in parts' => [1, [5, 1, 3, 5], [5, 5, 7, 9]],
    'two customers for each unit' => [2, [3, 1, 3], [6, 6, 10]],
]);

it('selects nobody else while stock is unchanged or falling', function() {
    $variant = ($this->createWaiting)(12);

    expect(($this->selectedAfter)($variant, [5, 5, 4, 4, 1, 1, 5, 5, 3, 3]))->toBe([5, 5, 5, 5, 5, 5, 9, 9, 9, 9]);
    BackInStock::$plugin->getAvailability()->reconcile();

    $run = RestockRun::findOne(['variantId' => $variant->id]);
    expect((int)$run->selectedCount)->toBe(9)
        ->and((int)DeliveryAttempt::find()->where(['runId' => $run->id])->count())->toBe(9);
});

it('starts counting again after the variant sells out', function() {
    $variant = ($this->createWaiting)(12);

    expect(($this->selectedAfter)($variant, [5, 1, 3, 0]))->toBe([5, 5, 7, 0]);

    // Nothing was sent, so all twelve are still waiting for the next restock.
    expect(($this->selectedAfter)($variant, [2]))->toBe([2])
        ->and((int)RestockRun::findOne(['availabilityKey' => RestockRunModel::createAvailabilityKey((int)$variant->id, (int)$variant->storeId)])->usedPlaces)->toBe(0);
});

it('refills only what the stock allows once everyone selected has given up their place', function() {
    $variant = ($this->createWaiting)(12);
    expect(($this->selectedAfter)($variant, [5, 1, 5]))->toBe([5, 5, 9]);

    // Disabling the product cancels every send, as none had gone out yet.
    $run = RestockRun::findOne(['variantId' => $variant->id]);
    $product = $variant->getOwner();
    $product->enabled = false;
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();

    foreach (DeliveryAttempt::find()->select('id')->where(['runId' => $run->id])->column() as $attemptId) {
        BackInStock::$plugin->getDelivery()->deliver((int)$attemptId);
    }

    expect((int)DeliveryAttempt::find()->where(['runId' => $run->id, 'errorCode' => 'variant-unavailable'])->count())->toBe(9);
    $product->enabled = true;
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();
    ($this->selectedAfter)($variant, [5]);

    expect((int)DeliveryAttempt::find()->where(['runId' => $run->id, 'status' => DeliveryAttemptModel::STATUS_PENDING])->count())->toBe(5);
});

it('fills one released place after stock was added', function() {
    $variant = ($this->createWaiting)(12);
    expect(($this->selectedAfter)($variant, [5, 1, 5]))->toBe([5, 5, 9]);
    $run = RestockRun::findOne(['variantId' => $variant->id]);
    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_CANCELLED, 'errorCode' => 'subscription-inactive'], ['id' => DeliveryAttempt::find()->where(['runId' => $run->id])->max('[[id]]')]);
    Subscription::updateAll(['state' => SubscriptionModel::STATE_CANCELLED], ['id' => DeliveryAttempt::find()->select('subscriptionId')->where(['runId' => $run->id, 'status' => DeliveryAttemptModel::STATUS_CANCELLED])]);

    expect(($this->selectedAfter)($variant, [5, 5]))->toBe([10, 10]);
});

it('notifies everyone once when stock rises under Notify All, or stops being tracked', function() {
    BackInStock::$plugin->getSettings()->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    expect(($this->selectedAfter)(($this->createWaiting)(6), [2, 1, 4]))->toBe([6, 6, 6]);

    BackInStock::$plugin->getSettings()->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $variant = ($this->createWaiting)(6);
    expect(($this->selectedAfter)($variant, [2, 1]))->toBe([2, 2]);

    foreach ([false, true] as $tracked) {
        $variant->inventoryTracked = $tracked;
        expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
        expect((int)$run->selectedCount)->toBe(6);
    }
});

it('uses the stock read inside the selection lock, so a late evaluation doesn’t look like added stock', function() {
    $variant = ($this->createWaiting)(12);
    ($this->selectedAfter)($variant, [5]);
    $availability = BackInStock::$plugin->getAvailability();
    $plugin = BackInStock::$plugin;
    $original = $plugin->getService();

    // This evaluation reads 5, then four units sell and another evaluation sees 1 before it gets the lock.
    $service = new class extends Service {
        public $afterFirstRead = null;

        public function getLiveVariant(int $variantId, int $siteId): ?Variant
        {
            $variant = parent::getLiveVariant($variantId, $siteId);

            if ($callback = $this->afterFirstRead) {
                $this->afterFirstRead = null;
                $variant?->getStock();
                $callback();
            }

            return $variant;
        }
    };
    $service->afterFirstRead = fn() => ($this->selectedAfter)($variant, [1]);
    $plugin->set('service', $service);

    try {
        $run = $availability->evaluate((int)$variant->id, (int)$variant->siteId);
    } finally {
        $plugin->set('service', $original);
    }

    expect((int)$run->observedStock)->toBe(1)
        ->and((int)$run->selectedCount)->toBe(5);
});

it('closes the restock when the variant sells out while an evaluation waits for the lock', function() {
    $variant = ($this->createWaiting)(3);
    $plugin = BackInStock::$plugin;
    $original = $plugin->getService();
    $service = new class extends Service {
        public $beforeSecondRead = null;
        private int $_reads = 0;

        public function getLiveVariant(int $variantId, int $siteId): ?Variant
        {
            if (++$this->_reads === 2) {
                ($this->beforeSecondRead)();
            }

            return parent::getLiveVariant($variantId, $siteId);
        }
    };
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 2);
    $service->beforeSecondRead = fn() => Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    $plugin->set('service', $service);

    try {
        $run = $plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    } finally {
        $plugin->set('service', $original);
    }

    $stored = RestockRun::findOne(['variantId' => $variant->id]);
    expect($run)->toBeNull()
        ->and($stored->availabilityKey)->toBeNull()
        ->and((int)$stored->selectedCount)->toBe(0);
});

it('doesn’t treat sites with different custom stock as stock being added', function() {
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();
    $otherSite = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Added Stock Site',
        'handle' => 'addedStockSite' . bin2hex(random_bytes(4)),
        'language' => $primarySite->language,
        'hasUrls' => false,
        'primary' => false,
        'enabled' => true,
    ]);
    expect($sites->saveSite($otherSite))->toBeTrue();
    Craft::$app->getIsMultiSite(true);
    Craft::$app->getIsMultiSite(true, true);
    (new ReflectionProperty(Commerce::getInstance()->getStores(), '_allSiteStores'))->setValue(Commerce::getInstance()->getStores(), null);

    $field = new Number([
        'name' => 'Site Stock',
        'handle' => 'siteStock' . bin2hex(random_bytes(4)),
        'decimals' => 0,
        'translationMethod' => Number::TRANSLATION_METHOD_SITE,
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $layout = new FieldLayout(['type' => Variant::class]);
    $tab = new FieldLayoutTab(['name' => 'Inventory']);
    $tab->setLayout($layout);
    $tab->setElements([new CustomField($field)]);
    $layout->setTabs([$tab]);
    $variant = $this->createVariant(0, $layout, [$otherSite->id]);
    $settings = BackInStock::$plugin->getSettings();
    $settings->stockFieldHandle = $field->handle;
    ($this->createWaiting)(12, $variant);

    $setStock = function(int $siteId, int $stock) use ($variant, $field): void {
        $siteVariant = Variant::find()->id($variant->id)->siteId($siteId)->status(null)->one();
        $siteVariant->setFieldValue($field->handle, $stock);
        expect(Craft::$app->getElements()->saveElement($siteVariant))->toBeTrue();
    };
    $evaluateBoth = function() use ($variant, $primarySite, $otherSite): int {
        foreach ([1, 2, 3] as $ignored) {
            foreach ([$primarySite->id, $otherSite->id] as $siteId) {
                $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$siteId);
            }
        }

        return (int)$run->selectedCount;
    };

    $setStock($primarySite->id, 2);
    $setStock($otherSite->id, 5);
    expect($evaluateBoth())->toBe(5);

    // Three units sell on the site with the most, then two arrive.
    $setStock($otherSite->id, 2);
    expect($evaluateBoth())->toBe(5);
    $setStock($otherSite->id, 4);
    expect($evaluateBoth())->toBe(7);
});

it('explains on the notification page that stock was added', function() {
    $variant = ($this->createWaiting)(12);
    ($this->selectedAfter)($variant, [5, 1, 5]);
    $run = RestockRun::findOne(['variantId' => $variant->id]);
    $source = file_get_contents(BackInStock::$plugin->getBasePath() . '/templates/history-detail.html');
    preg_match('/\{% if not isStockMatched %\}.*?\{% else %\}.*?\{% endif %\}/s', $source, $match);
    $render = fn(array $record): string => trim(Craft::$app->getView()->renderString($match[0] . '{{ selectionDescription }}', [
        'record' => $record,
        'isStockMatched' => true,
        'isEveryoneSelected' => false,
        'observedStock' => (int)$run->observedStock,
        'selectionLimit' => (int)$run->observedStock,
    ], View::TEMPLATE_MODE_CP));

    expect($render($run->toArray()))->toBe('5 units were in stock at the last check. More subscribers could be selected as stock was added during this restock.')
        ->and($render(['usedPlaces' => 0] + $run->toArray()))->toContain('which allows up to 5 subscribers');
});

it('leaves the used places column alone when the migration runs on a new install', function() {
    $migration = new m261224_000000_used_places(['db' => Craft::$app->getDb(), 'compact' => true]);

    expect(Craft::$app->getDb()->columnExists(RestockRun::tableName(), 'usedPlaces'))->toBeTrue()
        ->and($migration->safeUp())->toBeTrue();
});
