<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Variant;
use craft\helpers\Db;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function subscriptionActivityFor(Variant $variant): array
{
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $activity = (new ReflectionMethod($controller, '_activityData'))->invoke($controller, 1, 50, (int)$variant->id, 'subscription');
    $events = [];

    foreach ($activity['entries'] as $entry) {
        $events[$entry['detail']][] = $entry['title'] . ' (' . $entry['state'] . ')';
    }

    return $events;
}

it('labels each request’s creation by how it started, not by its current state', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->sendConfirmation = false;
    $settings->pendingExpiry = 1;
    $settings->activeExpiry = 1;
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $variant = $this->createVariant();

    // Requests made while verification is required, queued the way the front-end form does.
    $settings->requireVerification = true;
    $pending = $this->createSubscription($variant, 'still-pending@example.test');
    $expiredPending = $this->createSubscription($variant, 'expired-pending@example.test');
    $cancelledPending = $this->createSubscription($variant, 'cancelled-pending@example.test');
    $verified = $this->createSubscription($variant, 'verified@example.test');

    foreach ([$pending, $expiredPending, $cancelledPending, $verified] as $subscription) {
        $subscriptions->queueVerification($subscription);
    }

    expect($subscriptions->verify((int)$verified->id, $subscriptions->prepareVerification($verified)))->toBeTrue()
        ->and($subscriptions->cancel($cancelledPending))->toBeTrue();

    // Requests made with verification off start active.
    $settings->requireVerification = false;
    $expiredActive = $this->createSubscription($variant, 'expired-active@example.test');
    $cancelledActive = $this->createSubscription($variant, 'cancelled-active@example.test');

    expect($subscriptions->cancel($cancelledActive))->toBeTrue();

    $twoDaysAgo = Db::prepareDateForDb((new DateTime())->modify('-2 days'));
    Subscription::updateAll(['dateUpdated' => $twoDaysAgo], ['id' => [$expiredPending->id, $expiredActive->id]]);
    $subscriptions->expireStale();

    expect(Subscription::findOne($expiredPending->id)->state)->toBe(SubscriptionModel::STATE_EXPIRED)
        ->and(Subscription::findOne($expiredActive->id)->state)->toBe(SubscriptionModel::STATE_EXPIRED);

    $events = subscriptionActivityFor($variant);

    expect($events['still-pending@example.test'])->toEqualCanonicalizing([
        'Confirmation requested (pendingVerification)',
    ])->and($events['expired-pending@example.test'])->toEqualCanonicalizing([
        'Confirmation requested (pendingVerification)',
        'Subscription expired (expired)',
    ])->and($events['cancelled-pending@example.test'])->toEqualCanonicalizing([
        'Confirmation requested (pendingVerification)',
        'Subscription cancelled (cancelled)',
    ])->and($events['verified@example.test'])->toEqualCanonicalizing([
        'Confirmation requested (pendingVerification)',
        'Subscription confirmed (active)',
    ])->and($events['expired-active@example.test'])->toEqualCanonicalizing([
        'Customer subscribed (active)',
        'Subscription expired (expired)',
    ])->and($events['cancelled-active@example.test'])->toEqualCanonicalizing([
        'Customer subscribed (active)',
        'Subscription cancelled (cancelled)',
    ]);
});
