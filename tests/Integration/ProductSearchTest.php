<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use craft\helpers\Db;


uses(verbb\backinstock\tests\Integration\TestCase::class);

it('finds products by title or subscriber email once each, with their real totals', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $token = 'srch' . bin2hex(random_bytes(3));
    $plain = 'plain' . bin2hex(random_bytes(3));

    // Each variant gets requests with the given email prefixes and states. A title, when given, replaces the
    // product's title on every site.
    $variantWith = function(array $requests, ?string $productTitle = null): int {
        $variant = $this->createVariant();

        foreach ($requests as $prefix => $state) {
            $record = $this->createSubscription($variant, "$prefix@example.test");

            if ($state !== SubscriptionModel::STATE_ACTIVE) {
                Subscription::updateAll(['state' => $state, 'activeKey' => null], ['id' => $record->id]);
            }
        }

        if ($productTitle !== null) {
            Db::update('{{%elements_sites}}', ['title' => $productTitle], ['elementId' => $variant->getOwnerId()], updateTimestamp: false);
        }

        return (int)$variant->id;
    };

    $titleOnly = $variantWith(["$plain-a" => SubscriptionModel::STATE_NOTIFIED], "Gadget $token");
    $emailOnly = $variantWith([
        "$token-b" => SubscriptionModel::STATE_ACTIVE,
        "$token-c" => SubscriptionModel::STATE_ACTIVE,
        "$plain-d" => SubscriptionModel::STATE_ACTIVE,
    ]);
    // Matches by title and by two subscribers, so it could be counted more than once.
    $both = $variantWith([
        "$token-e" => SubscriptionModel::STATE_ACTIVE,
        "$token-f" => SubscriptionModel::STATE_NOTIFIED,
        "$plain-g" => SubscriptionModel::STATE_ACTIVE,
    ], "Widget $token");
    $neither = $variantWith(["$plain-h" => SubscriptionModel::STATE_ACTIVE]);

    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $productActivity = new ReflectionMethod($controller, '_productActivityData');
    // Each found variant's waiting count and matching subscriber count, plus the total the table pages by.
    $search = function(string $term, string $demand = 'all') use ($controller, $productActivity): array {
        $data = $productActivity->invoke($controller, $demand, $term, 0, 'waiting', 1);
        $rows = [];

        foreach ($data['products'] as $row) {
            $rows[$row['variantId']] = [$row['activeCount'], $row['matchingSubscriberCount']];
        }

        ksort($rows);

        return ['rows' => $rows, 'total' => $data['total']];
    };
    $expected = function(array $rows): array {
        ksort($rows);

        return ['rows' => $rows, 'total' => count($rows)];
    };

    expect($search($token))->toBe($expected([$titleOnly => [0, 0], $emailOnly => [3, 2], $both => [2, 2]]))
        ->and($search($token, 'active'))->toBe($expected([$emailOnly => [3, 2], $both => [2, 2]]))
        ->and($search($token, 'past'))->toBe($expected([$titleOnly => [0, 0]]))
        ->and($search("$token-b"))->toBe($expected([$emailOnly => [3, 1]]))
        ->and($search("$token-f"))->toBe($expected([$both => [2, 1]]))
        ->and($search("Widget $token"))->toBe($expected([$both => [2, 0]]))
        ->and($search("$plain-h"))->toBe($expected([$neither => [1, 1]]))
        ->and($search("$token-nobody"))->toBe($expected([]));
});
