<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\commerce\services\ProductTypes;
use craft\elements\User;
use craft\web\Request;
use craft\web\Response;

use yii\i18n\MessageSource;
use yii\i18n\MissingTranslationEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Loads one page of the Products table, sorted by product type, as an admin control panel request.
 */
function productsByType(string $direction, int $page = 1): array
{
    $user = Craft::$app->getUser();
    $identity = $user->getIdentity();
    $request = Craft::createObject(['class' => Request::class, 'isCpRequest' => true]);
    $request->setQueryParams([
        'page' => (string)$page,
        'per_page' => '2',
        'sort' => [['sortField' => 'productType', 'direction' => $direction]],
    ]);
    $request->getHeaders()->set('Accept', 'application/json');

    try {
        $user->setIdentity(User::find()->admin()->status(null)->one());
        $controller = new DashboardController('dashboard', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]);

        return array_column($controller->actionProductTable()->data['data'], 'productType');
    } finally {
        $user->setIdentity($identity);
    }
}

it('translates product types in Products and sorts by the names shown, across pages', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;

    // By ID these are Zylinder, mango, Äpfel, and by the saved names mango, Zylinder, Äpfel.
    $translations = ['Middle Hats' => 'Zylinder', 'Alpha Fruit' => 'mango', 'Zebra Fruit' => 'Äpfel'];

    foreach (array_keys($translations) as $index => $name) {
        $variant = $this->createVariant();
        $type = $variant->getOwner()->getType();
        $type->name = $name;
        expect(Commerce::getInstance()->getProductTypes()->saveProductType($type))->toBeTrue();
        $this->createSubscription(Variant::find()->id($variant->id)->status(null)->one(), "product-type-$index@example.test");
    }

    // Stands in for a site translation file.
    $source = Craft::$app->getI18n()->getMessageSource('site');
    $translator = function(MissingTranslationEvent $event) use ($translations): void {
        if ($event->language === 'de-DE') {
            $event->translatedMessage = $translations[$event->message] ?? null;
        }
    };
    $source->on(MessageSource::EVENT_MISSING_TRANSLATION, $translator);
    $language = Craft::$app->language;

    try {
        Craft::$app->language = 'de-DE';

        expect([...productsByType('asc'), ...productsByType('asc', 2)])->toBe(['Äpfel', 'mango', 'Zylinder'])
            ->and([...productsByType('desc'), ...productsByType('desc', 2)])->toBe(['Zylinder', 'mango', 'Äpfel']);

        Craft::$app->language = $language;

        expect([...productsByType('asc'), ...productsByType('asc', 2)])->toBe(['Alpha Fruit', 'Middle Hats', 'Zebra Fruit']);
    } finally {
        Craft::$app->language = $language;
        $source->off(MessageSource::EVENT_MISSING_TRANSLATION, $translator);
    }
});

it('sorts Products by product type before the store has any', function() {
    $commerce = Commerce::getInstance();
    $productTypes = $commerce->getProductTypes();
    $commerce->set('productTypes', new class extends ProductTypes {
        public function getAllProductTypes(): array
        {
            return [];
        }
    });

    try {
        expect(productsByType('asc'))->toBe([]);
    } finally {
        $commerce->set('productTypes', $productTypes);
    }
});
