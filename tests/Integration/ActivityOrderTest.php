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

it('keeps activity in order around a spring clock change', function() {
    $timeZone = Craft::$app->getTimeZone();
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $times = ['01:45', '02:10', '02:30', '02:50', '03:10', '03:30', '03:50', '04:15'];

    // Saved oldest last, so the order can't come from the row IDs. Clocks in Los Angeles go from 02:00 to 03:00 on
    // this date, so 02:10 and 03:10 UTC are the same moment when they're read as local times.
    foreach (array_reverse($times) as $time) {
        $subscription = $this->createSubscription($variant, str_replace(':', '', $time) . '@example.test');
        Db::update(Subscription::tableName(), ['dateCreated' => "2026-03-08 {$time}:00"], ['id' => $subscription->id]);
    }

    try {
        Craft::$app->setTimeZone('America/Los_Angeles');
        $pages = [activityPage(1, 4, (int)$variant->id), activityPage(2, 4, (int)$variant->id)];
    } finally {
        Craft::$app->setTimeZone($timeZone);
    }

    // The page boundary falls inside the affected hours.
    expect($pages)->toBe(array_chunk(array_map(
        fn(string $time) => 'Customer subscribed: ' . str_replace(':', '', $time) . '@example.test',
        array_reverse($times),
    ), 4));
});
