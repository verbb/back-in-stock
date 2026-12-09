<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\records\Subscription;

use craft\helpers\Db;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * One customer notified long ago, then eight newer subscribers, then the old customer's data erased. Erasing a
 * finished subscription saves the row without adding an event, which is what moved it up the old selection.
 */
function seedActivityAfterErasure(callable $createVariant, callable $createSubscription): int
{
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $createVariant();
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $minutesAgo = fn(int $minutes) => Db::prepareDateForDb(new DateTime("-{$minutes} minutes"));

    $old = $createSubscription($variant, 'activity-old@example.test');
    $subscriptions->markNotified($old);
    Db::update(Subscription::tableName(), [
        'dateCreated' => $minutesAgo(100),
        'notifiedAt' => $minutesAgo(90),
        'dateUpdated' => $minutesAgo(90),
    ], ['id' => $old->id]);

    for ($i = 1; $i <= 8; $i++) {
        $subscription = $createSubscription($variant, "activity-n{$i}@example.test");
        Db::update(Subscription::tableName(), [
            'dateCreated' => $minutesAgo(80 - $i),
            'dateUpdated' => $minutesAgo(80 - $i),
        ], ['id' => $subscription->id]);
    }

    $old = Subscription::findOne($old->id);
    expect($subscriptions->eraseRecipient($old))->toBe(1);

    return (int)$variant->id;
}

function activityPage(int $page, int $pageSize, int $variantId = 0): array
{
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $activity = new ReflectionMethod($controller, '_activityData');

    return array_map(
        fn(array $entry) => $entry['title'] . ': ' . $entry['detail'],
        $activity->invoke($controller, $page, $pageSize, $variantId)['entries'],
    );
}

function expectedActivity(): array
{
    $events = [];

    for ($i = 8; $i >= 1; $i--) {
        $events[] = "Customer subscribed: activity-n{$i}@example.test";
    }

    return [...$events, 'Notification sent: ', 'Customer subscribed: '];
}

it('shows the newest events first after a save that adds no event', function() {
    $variantId = seedActivityAfterErasure(fn() => $this->createVariant(), fn($variant, string $email) => $this->createSubscription($variant, $email));

    expect(activityPage(1, 8, $variantId))->toBe(array_slice(expectedActivity(), 0, 8));
});

it('pages through activity without repeating or skipping events', function() {
    $variantId = seedActivityAfterErasure(fn() => $this->createVariant(), fn($variant, string $email) => $this->createSubscription($variant, $email));
    $pages = array_merge(activityPage(1, 4, $variantId), activityPage(2, 4, $variantId), activityPage(3, 4, $variantId));

    expect($pages)->toBe(expectedActivity());
});
