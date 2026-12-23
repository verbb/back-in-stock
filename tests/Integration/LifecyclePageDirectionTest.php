<?php

use craft\web\View;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('lays out the confirm and cancel pages in the direction of their language', function(string $language, string $direction) {
    $variables = ['language' => $language, 'message' => 'Stop notifications?', 'homeUrl' => 'https://example.test/', 'siteName' => 'Example'];

    foreach ([true, false] as $needsConfirmation) {
        $html = Craft::$app->getView()->renderTemplate('craft-commerce-back-in-stock/lifecycle', $variables + ['needsConfirmation' => $needsConfirmation], View::TEMPLATE_MODE_CP);

        expect($html)->toContain("<html lang=\"$language\" dir=\"$direction\">");
    }
})->with([
    'Arabic' => ['ar', 'rtl'],
    'Arabic in Egypt' => ['ar-EG', 'rtl'],
    'Hebrew' => ['he', 'rtl'],
    'Persian' => ['fa', 'rtl'],
    'English' => ['en', 'ltr'],
    'German' => ['de-DE', 'ltr'],
]);
