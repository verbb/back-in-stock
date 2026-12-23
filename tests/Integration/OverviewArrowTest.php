<?php

use craft\web\View;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('points the Overview’s link arrows away from their text in both directions', function(string $language, string $icon, string $wrongIcon) {
    $view = Craft::$app->getView();
    $locale = Craft::$app->getLocale();
    Craft::$app->set('locale', Craft::$app->getI18n()->getLocaleById($language));

    try {
        // Together these show all four links. The layout is left out, because it needs a control panel request.
        $html = '';

        foreach ([true, false] as $hasProducts) {
            $html .= $view->renderTemplate('craft-commerce-back-in-stock/overview', [
                'parentLayout' => $view->getTwig()->createTemplate('{% block content %}{% endblock %}'),
                'counts' => ['products' => 1, 'active' => 1, 'pending' => 0, 'attention' => 1, 'failed' => 1, 'unknown' => 0],
                'reviewUrl' => 'https://example.test/review',
                'products' => $hasProducts ? [['variantId' => 1, 'variant' => null, 'activeCount' => 1]] : [],
                'activity' => [['title' => 'Customer subscribed', 'state' => 'active', 'url' => null, 'variantId' => 1, 'variant' => null, 'occurredAt' => new DateTime()]],
            ], View::TEMPLATE_MODE_CP);
        }
    } finally {
        Craft::$app->set('locale', $locale);
    }

    foreach (['Review notifications', 'View all waiting products', 'View past requests', 'View recently requested products'] as $text) {
        expect($html)->toContain("$text<pk-icon slot=\"end\" icon=\"$icon\">");
    }

    expect($html)->not->toContain("icon=\"$wrongIcon\"");
})->with([
    'English' => ['en-US', 'arrow-right', 'arrow-left'],
    'Arabic' => ['ar', 'arrow-left', 'arrow-right'],
    'Hebrew' => ['he', 'arrow-left', 'arrow-right'],
]);
