<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\BaseController;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use craft\web\Request;
use craft\web\Response;

use yii\base\InlineAction;
use yii\web\NotFoundHttpException;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Opens a verification link as a JSON web request and returns the response data.
 */
function openVerificationLink(string $id, string $token): array
{
    $app = Craft::$app;
    $consoleRequest = $app->getRequest();
    $request = Craft::createObject(Request::class);
    $request->setQueryParams(['id' => $id, 'verificationToken' => $token]);
    $request->getHeaders()->set('Accept', 'application/json');

    try {
        $app->set('request', $request);
        $controller = new BaseController('base', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]);

        return $controller->actionVerify()->data;
    } finally {
        $app->set('request', $consoleRequest);
    }
}

// PostgreSQL rejects these IDs with a database error, while MySQL matches nothing, so they run on both drivers.
it('answers a verification link whose ID is beyond the ID column as an invalid link', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'out-of-range-verify@example.test');
    $token = BackInStock::$plugin->getSubscriptions()->prepareVerification($subscription);
    $invalid = ['success' => false, 'message' => 'This verification link is invalid or has expired.'];

    expect(openVerificationLink('2147483648', $token))->toBe($invalid)
        ->and(openVerificationLink('3000000000', $token))->toBe($invalid)
        ->and(openVerificationLink('99999999999999999999', $token))->toBe($invalid)
        ->and(openVerificationLink((string)$subscription->id, $token))->toBe(['success' => true, 'message' => 'Your back-in-stock notification is confirmed.'])
        ->and(Subscription::findOne($subscription->id)->state)->toBe(SubscriptionModel::STATE_ACTIVE);
});

it('treats control panel route IDs outside the ID columns as not found', function() {
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $product = new InlineAction('product', $controller, 'actionProduct');
    $detail = new InlineAction('activity-detail', $controller, 'actionActivityDetail');
    $overview = new InlineAction('overview', $controller, 'actionOverview');

    expect(fn() => $controller->bindActionParams($product, ['variantId' => '2147483648']))->toThrow(NotFoundHttpException::class)
        ->and(fn() => $controller->bindActionParams($product, ['variantId' => '-3000000000']))->toThrow(NotFoundHttpException::class)
        ->and(fn() => $controller->bindActionParams($detail, ['variantId' => '5', 'runId' => '3000000000']))->toThrow(NotFoundHttpException::class)
        ->and($controller->bindActionParams($product, ['variantId' => '2147483647']))->toBe([2147483647])
        ->and($controller->bindActionParams($detail, ['variantId' => '5', 'runId' => '7']))->toBe([5, 7])
        // Only IDs an action takes are checked, so a stray query param doesn't turn another page into a 404.
        ->and($controller->bindActionParams($overview, ['variantId' => '3000000000']))->toBe([]);
});

it('matches no products when the product type filter is outside the ID column', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'out-of-range-type@example.test');
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $total = fn(int $typeId): int => (new ReflectionMethod($controller, '_productActivityData'))->invoke($controller, 'all', '', $typeId, 'waiting', 1)['total'];

    expect($total((int)$variant->getOwner()->typeId))->toBe(1)
        ->and($total(999999))->toBe(0)
        ->and($total(3000000000))->toBe(0);
});
