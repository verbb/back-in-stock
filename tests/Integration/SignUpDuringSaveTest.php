<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\db\Connection;
use craft\db\Query;
use craft\db\Table;
use craft\fieldlayoutelements\CustomField;
use craft\fields\Number;
use craft\helpers\App;
use craft\helpers\Db;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;

use yii\base\Event;
use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Creates variants with a custom stock field at 0, and commits them. These tests are about what happens as a transaction
 * ends, so they can't run inside the test's own. Everything is deleted again afterwards.
 */
function withCommittedVariants(int $count, callable $createVariant, callable $work): void
{
    $lastJobId = (int)(new Query())->from(Table::QUEUE)->max('[[id]]');
    $field = new Number([
        'name' => 'Committed Stock',
        'handle' => 'committedStock' . bin2hex(random_bytes(4)),
        'decimals' => 0,
    ]);
    expect(Craft::$app->getFields()->saveField($field))->toBeTrue();
    $variants = [];

    for ($number = 0; $number < $count; $number++) {
        $layout = new FieldLayout(['type' => Variant::class]);
        $tab = new FieldLayoutTab(['name' => 'Inventory']);
        $tab->setLayout($layout);
        $tab->setElements([new CustomField($field)]);
        $layout->setTabs([$tab]);
        $variants[] = $createVariant($layout);
    }

    $db = Craft::$app->getDb();
    $db->getTransaction()->commit();

    try {
        BackInStock::$plugin->getSettings()->stockFieldHandle = $field->handle;
        $work($variants, $field->handle);
    } finally {
        while ($transaction = $db->getTransaction()) {
            $transaction->rollBack();
        }

        foreach ($variants as $variant) {
            $product = $variant->getOwner();
            Craft::$app->getElements()->deleteElement($product, true);
            Commerce::getInstance()->getProductTypes()->deleteProductTypeById($product->getType()->id);
        }

        Craft::$app->getFields()->deleteField($field);
        Db::delete(Table::QUEUE, ['>', 'id', $lastJobId]);
    }
}

/**
 * Collects the availability checks queued during $work, as variant and site IDs, without adding them to the queue.
 */
function checksQueuedDuring(callable $work): array
{
    $checks = [];
    $handler = function(PushEvent $event) use (&$checks): void {
        if ($event->job instanceof EvaluateAvailability) {
            $checks[] = [$event->job->variantId, $event->job->siteId];
            $event->handled = true;
        }
    };
    $queue = Craft::$app->getQueue();
    $queue->on(Queue::EVENT_BEFORE_PUSH, $handler);

    try {
        $work();
    } finally {
        $queue->off(Queue::EVENT_BEFORE_PUSH, $handler);
    }

    return $checks;
}

function saveCommittedStock(Variant $variant, string $handle, int $quantity): void
{
    $variant->setFieldValue($handle, $quantity);
    expect(Craft::$app->getElements()->saveElement($variant))->toBeTrue();
}

/**
 * Runs $callback once, when the next variant save has already looked for waiting customers and isn't committed yet.
 */
function beforeSaveCommits(callable $callback, callable $work): void
{
    $handler = function() use (&$handler, $callback): void {
        Event::off(Variant::class, Variant::EVENT_AFTER_PROPAGATE, $handler);
        expect(Craft::$app->getDb()->getTransaction())->not->toBeNull();
        $callback();
    };
    Event::on(Variant::class, Variant::EVENT_AFTER_PROPAGATE, $handler);

    try {
        $work();
    } finally {
        Event::off(Variant::class, Variant::EVENT_AFTER_PROPAGATE, $handler);
    }
}

/**
 * Stores a customer's request as another web request does, on its own connection.
 */
function storeRequestElsewhere(Variant $variant, string $email, ?int $pendingId = null): void
{
    /** @var Connection $connection */
    $connection = Craft::createObject(App::dbConfig());
    $connection->open();

    try {
        if ($pendingId) {
            Db::update(Subscription::tableName(), ['state' => SubscriptionModel::STATE_ACTIVE], ['id' => $pendingId], db: $connection);

            return;
        }

        if ($connection->getIsMysql()) {
            // The foreign key check waits for the variant's save, which can't finish until this returns.
            $connection->createCommand('SET SESSION foreign_key_checks = 0')->execute();
        }

        Db::insert(Subscription::tableName(), [
            'email' => $email,
            'variantId' => $variant->id,
            'siteId' => $variant->siteId,
            'storeId' => $variant->storeId,
            'locale' => Craft::$app->language,
            'state' => SubscriptionModel::STATE_ACTIVE,
            'recipientKey' => SubscriptionModel::createRecipientKey($email),
            'pendingKey' => hash('sha256', "pending-$email"),
            'activeKey' => hash('sha256', "active-$email"),
        ], $connection);
    } finally {
        $connection->close();
    }
}

function signUpFor(Variant $variant, string $email): Log
{
    $log = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $log->setEmail($email);
    BackInStock::$plugin->getLogs()->saveLog($log);

    return $log;
}

/**
 * Runs $callback once, when the next sign-up has passed its own stock check and isn't stored yet.
 */
function beforeRequestIsStored(callable $callback, callable $work): void
{
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $handler = function() use (&$handler, $subscriptions, $callback): void {
        $subscriptions->off(Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);
        $callback();
    };
    $subscriptions->on(Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);

    try {
        $work();
    } finally {
        $subscriptions->off(Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $handler);
    }
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->stockThreshold = 0;
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->batchDelay = 0;
});

it('notifies a customer who signs up while a save is bringing the variant back into stock', function() {
    withCommittedVariants(1, fn($layout) => $this->createVariant(0, $layout), function(array $variants, string $handle) {
        [$variant] = $variants;
        $checks = checksQueuedDuring(fn() => beforeSaveCommits(
            fn() => storeRequestElsewhere($variant, 'during-save@example.test'),
            fn() => saveCommittedStock($variant, $handle, 5),
        ));

        expect($checks)->toBe([[$variant->id, $variant->siteId]]);

        BackInStock::$plugin->getAvailability()->evaluate(...$checks[0]);
        $subscriptionId = Subscription::find()->select('id')->where(['variantId' => $variant->id]);

        expect((int)DeliveryAttempt::find()->where(['subscriptionId' => $subscriptionId])->count())->toBe(1);
    });
});

it('notifies a customer who confirms their request while a save is bringing the variant back into stock', function() {
    withCommittedVariants(1, fn($layout) => $this->createVariant(0, $layout), function(array $variants, string $handle) {
        BackInStock::$plugin->getSettings()->requireVerification = true;
        [$variant] = $variants;
        $log = signUpFor($variant, 'confirms-during-save@example.test');
        $checks = checksQueuedDuring(fn() => beforeSaveCommits(
            fn() => storeRequestElsewhere($variant, $log->getEmail(), (int)$log->id),
            fn() => saveCommittedStock($variant, $handle, 5),
        ));

        expect($checks)->toBe([[$variant->id, $variant->siteId]]);
    });
});

it('checks the stock again once a request is stored', function(bool $isRestocked, bool $requireVerification, int $count) {
    withCommittedVariants(1, fn($layout) => $this->createVariant(0, $layout), function(array $variants, string $handle) use ($isRestocked, $requireVerification, $count) {
        BackInStock::$plugin->getSettings()->requireVerification = $requireVerification;
        [$variant] = $variants;
        $log = null;
        $checks = checksQueuedDuring(function() use ($variant, $handle, $isRestocked, &$log): void {
            beforeRequestIsStored(
                fn() => saveCommittedStock($variant, $handle, $isRestocked ? 5 : 0),
                function() use ($variant, &$log): void {
                    $log = signUpFor($variant, 'stored-after-save@example.test');
                },
            );
        });

        expect($log->hasErrors())->toBeFalse()
            ->and($checks)->toBe(array_fill(0, $count, [$variant->id, $variant->siteId]));
    });
})->with([
    'back in stock' => [true, false, 1],
    'still out of stock' => [false, false, 0],
    'waiting for confirmation' => [true, true, 0],
]);

it('waits for the whole transaction, then queues one check for each variant someone is waiting for', function() {
    withCommittedVariants(3, fn($layout) => $this->createVariant(0, $layout), function(array $variants, string $handle) {
        [$first, $second, $third] = $variants;
        $transaction = Craft::$app->getDb()->beginTransaction();
        $during = checksQueuedDuring(function() use ($first, $second, $third, $handle): void {
            saveCommittedStock($first, $handle, 5);
            saveCommittedStock($second, $handle, 5);
            storeRequestElsewhere($first, 'first-variant@example.test');

            // This request is part of the same transaction as the save that restocks its variant.
            beforeRequestIsStored(fn() => saveCommittedStock($third, $handle, 5), fn() => signUpFor($third, 'third-variant@example.test'));
        });
        $after = checksQueuedDuring(fn() => $transaction->commit());
        sort($after);

        expect($during)->toBe([])
            ->and($after)->toBe([[$first->id, $first->siteId], [$third->id, $third->siteId]]);
    });
});

it('leaves nothing behind from a save that’s rolled back or that nobody is waiting for', function() {
    withCommittedVariants(2, fn($layout) => $this->createVariant(0, $layout), function(array $variants, string $handle) {
        [$first, $second] = $variants;
        $checks = checksQueuedDuring(function() use ($first, $second, $handle): void {
            $transaction = Craft::$app->getDb()->beginTransaction();
            saveCommittedStock($first, $handle, 5);
            $transaction->rollBack();
            storeRequestElsewhere($first, 'after-rollback@example.test');
            saveCommittedStock($second, $handle, 5);
        });

        expect($checks)->toBe([]);
    });
});

it('doesn’t queue a second check when one was queued during the save', function() {
    withCommittedVariants(1, fn($layout) => $this->createVariant(0, $layout), function(array $variants, string $handle) {
        [$variant] = $variants;
        $checks = checksQueuedDuring(function() use ($variant, $handle): void {
            $transaction = Craft::$app->getDb()->beginTransaction();
            saveCommittedStock($variant, $handle, 0);
            signUpFor($variant, 'between-saves@example.test');
            saveCommittedStock($variant, $handle, 5);
            $transaction->commit();
        });

        expect($checks)->toBe([[$variant->id, $variant->siteId]]);
    });
});

it('checks a request stored in its own longer transaction once that’s committed', function() {
    withCommittedVariants(1, fn($layout) => $this->createVariant(0, $layout), function(array $variants) {
        [$variant] = $variants;
        $transaction = Craft::$app->getDb()->beginTransaction();
        $during = checksQueuedDuring(fn() => signUpFor($variant, 'longer-transaction@example.test'));
        $after = checksQueuedDuring(fn() => $transaction->commit());

        // The stock can't be read reliably until then, so the queued check decides whether the variant is available.
        expect($during)->toBe([])
            ->and($after)->toBe([[$variant->id, $variant->siteId]]);
    });
});

it('doesn’t report a committed save or request as failed when its check can’t be queued', function() {
    withCommittedVariants(2, fn($layout) => $this->createVariant(0, $layout), function(array $variants, string $handle) {
        [$saved, $requested] = $variants;
        $log = null;
        $refused = 0;
        $handler = function(PushEvent $event) use (&$refused): void {
            if ($event->job instanceof EvaluateAvailability) {
                $refused++;

                throw new RuntimeException('The queue is unavailable.');
            }
        };
        $queue = Craft::$app->getQueue();
        $queue->on(Queue::EVENT_BEFORE_PUSH, $handler);

        try {
            beforeSaveCommits(
                fn() => storeRequestElsewhere($saved, 'save-succeeds@example.test'),
                fn() => saveCommittedStock($saved, $handle, 5),
            );
            beforeRequestIsStored(fn() => saveCommittedStock($requested, $handle, 5), function() use ($requested, &$log): void {
                $log = signUpFor($requested, 'request-succeeds@example.test');
            });
        } finally {
            $queue->off(Queue::EVENT_BEFORE_PUSH, $handler);
        }

        expect($refused)->toBe(2)
            ->and($log->id)->not->toBeNull()
            ->and($log->hasErrors())->toBeFalse();
    });
});
