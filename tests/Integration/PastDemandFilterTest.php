<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;


uses(verbb\backinstock\tests\Integration\TestCase::class);

it('lists only variants with no active request under past demand, with their real totals', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $token = 'pastdemand' . bin2hex(random_bytes(3));

    // Each variant gets requests in the given states, created active and then moved to their state.
    $variantWith = function(string $name, array $states) use ($token): int {
        $variant = $this->createVariant();

        foreach ($states as $number => $state) {
            $record = $this->createSubscription($variant, "$token-$name-$number@example.test");

            if ($state !== SubscriptionModel::STATE_ACTIVE) {
                Subscription::updateAll(['state' => $state, 'activeKey' => null], ['id' => $record->id]);
            }
        }

        return (int)$variant->id;
    };

    $pastOnly = $variantWith('past-only', [SubscriptionModel::STATE_NOTIFIED, SubscriptionModel::STATE_EXPIRED, SubscriptionModel::STATE_CANCELLED]);
    $pendingOnly = $variantWith('pending-only', [SubscriptionModel::STATE_PENDING_VERIFICATION]);
    $mixed = $variantWith('mixed', [SubscriptionModel::STATE_NOTIFIED, SubscriptionModel::STATE_ACTIVE, SubscriptionModel::STATE_EXPIRED]);
    $activeOnly = $variantWith('active-only', [SubscriptionModel::STATE_ACTIVE, SubscriptionModel::STATE_ACTIVE]);
    $ours = [$pastOnly, $pendingOnly, $mixed, $activeOnly];

    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $productActivity = new ReflectionMethod($controller, '_productActivityData');
    // Only this test's variants, by ID, so other data in the database doesn't affect the result.
    $found = function(string $demand, string $search = '') use ($controller, $productActivity, $ours): array {
        $data = $productActivity->invoke($controller, $demand, $search, 0, 'waiting', 1, 1000);
        $rows = array_filter($data['products'], fn(array $row) => in_array($row['variantId'], $ours, true));
        $counts = array_column($rows, 'activeCount', 'variantId');
        ksort($counts);

        return $counts;
    };
    $expected = function(array $counts): array {
        ksort($counts);

        return $counts;
    };

    expect($found('past'))->toBe($expected([$pastOnly => 0, $pendingOnly => 0]))
        ->and($found('active'))->toBe($expected([$mixed => 1, $activeOnly => 2]))
        ->and($found('all'))->toBe($expected([$pastOnly => 0, $pendingOnly => 0, $mixed => 1, $activeOnly => 2]));

    // The filter applies alongside a subscriber search, and the total counts the same variants as the page.
    expect($found('past', "$token-past-only"))->toBe([$pastOnly => 0])
        ->and($found('past', "$token-mixed"))->toBe([])
        ->and($productActivity->invoke($controller, 'past', $token, 0, 'waiting', 1)['total'])->toBe(2);

    // Once the last active request is answered, the variant moves to past demand.
    Subscription::updateAll(['state' => SubscriptionModel::STATE_NOTIFIED, 'activeKey' => null], ['like', 'email', "$token-mixed-%", false]);

    expect($found('past'))->toBe($expected([$pastOnly => 0, $pendingOnly => 0, $mixed => 0]));
});
