<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\SubscriptionEvent;
use verbb\backinstock\models\Log;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use craft\helpers\StringHelper;
use craft\models\Site;

use craft\commerce\elements\Variant;

use yii\base\Event;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('finds the existing request when a listener changes what identifies a new one', function(string $attribute) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();
    $otherSite = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Other site',
        'handle' => 'otherSite' . StringHelper::randomString(6),
        'language' => $primarySite->language,
        'primary' => false,
        'hasUrls' => false,
    ]);
    expect($sites->saveSite($otherSite))->toBeTrue();
    $changes = ['email' => 'name@example.test', 'siteId' => $otherSite->id, 'locale' => 'en'];
    $calls = 0;
    $handler = function(SubscriptionEvent $event) use ($attribute, $changes, &$calls): void {
        $calls++;
        $event->subscription->$attribute = $changes[$attribute];
    };
    $signUp = function(Variant $variant): Log {
        $log = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => 'en-GB']);
        $log->setEmail('name+shoes@example.test');
        BackInStock::$plugin->getLogs()->saveLog($log);

        return $log;
    };
    Event::on(Subscriptions::class, Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);

    try {
        $variant = $this->createVariant(0, null, [$otherSite->id]);
        $first = $signUp($variant);
        $second = $signUp($variant);

        expect($first->id)->not->toBeNull()
            ->and(Subscription::findOne($first->id)->$attribute)->toEqual($changes[$attribute])
            ->and($second->id)->toBeNull()
            ->and($second->getHasOnlyDuplicateError())->toBeTrue()
            ->and($second->getDuplicateId())->toBe((int)$first->id)
            ->and($calls)->toBe(2)
            // The response still describes what the customer posted.
            ->and([$second->getEmail(), $second->siteId, $second->locale])->toBe(['name+shoes@example.test', $variant->siteId, 'en-GB']);
    } finally {
        Event::off(Subscriptions::class, Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);

        // Keeps the in-memory site list in step with the database once the test transaction rolls back.
        $sites->deleteSite($otherSite);
    }
})->with(['email', 'siteId', 'locale']);
