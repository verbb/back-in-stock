<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\DashboardController;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\SendEmailNotification;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;
use craft\models\Site;

use Symfony\Component\Mailer\Transport;
use yii\base\Event;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->maximumAttempts = 1;
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    // Opens a restock that selects everyone, and returns it with its variant and requests.
    $this->restock = function(int $recipients): array {
        $variant = $this->createVariant();
        $subscriptions = array_map(fn($number) => $this->createSubscription($variant, "removed-$number@example.test"), range(1, $recipients));
        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 10);

        return [BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId), $variant, $subscriptions];
    };
});

/**
 * Delivers the request's latest attempt, which the mailer refuses if it should fail. $duringSend runs as the email is sent.
 */
function deliverRequest(Subscription $subscription, bool $accepted = true, ?callable $duringSend = null): void
{
    $attemptId = DeliveryAttempt::find()->select('id')->where(['subscriptionId' => $subscription->id])->orderBy(['attemptNumber' => SORT_DESC])->scalar();
    $handler = function(MailEvent $event) use ($accepted, $duringSend): void {
        $event->isValid = $accepted;

        if ($duringSend) {
            $duringSend();
        }
    };
    $mailer = Craft::$app->getMailer();
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        BackInStock::$plugin->getDelivery()->deliver((int)$attemptId);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }
}

/**
 * Deletes requests the way a site's removal does, with a query that also deletes their attempts.
 */
function removeRequests(Subscription ...$subscriptions): void
{
    Subscription::deleteAll(['id' => array_map(fn(Subscription $subscription) => $subscription->id, $subscriptions)]);
}

function sellOutVariant(Variant $variant): void
{
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 0);
    BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
}

/**
 * The selected, sent, failed, cancelled and unconfirmed totals, with the notification's title and state in Activity.
 */
function notificationSummary(RestockRun $run): array
{
    $run->refresh();
    $controller = new DashboardController('dashboard', BackInStock::$plugin);
    $presentation = (new ReflectionMethod($controller, '_notificationActivityPresentation'))->invoke($controller, $run);

    return [
        ...array_map(intval(...), array_values($run->getAttributes(['selectedCount', 'sentCount', 'failedCount', 'cancelledCount', 'unknownCount']))),
        ...array_values($presentation),
    ];
}

it('keeps an open restock’s totals when a deleted site is purged', function() {
    $sites = Craft::$app->getSites();
    $primarySite = $sites->getPrimarySite();
    $otherSite = new Site([
        'groupId' => $primarySite->groupId,
        'name' => 'Removed Site',
        'handle' => 'removedSite' . bin2hex(random_bytes(4)),
        'language' => $primarySite->language,
        'hasUrls' => false,
        'primary' => false,
        'enabled' => true,
    ]);
    expect($sites->saveSite($otherSite))->toBeTrue();

    try {
        $variant = $this->createVariant(0, null, [$otherSite->id]);
        $subscriptions = array_map(fn($number) => $this->createSubscription($variant, "removed-$number@example.test"), range(1, 3));
        Subscription::updateAll(['siteId' => $otherSite->id], ['id' => [$subscriptions[1]->id, $subscriptions[2]->id]]);
        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 10);
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
        array_map(fn($subscription) => deliverRequest($subscription), $subscriptions);
    } finally {
        $sites->deleteSite($otherSite);
    }

    Db::delete('{{%sites}}', ['id' => $otherSite->id]);

    expect((int)Subscription::find()->where(['variantId' => $variant->id])->count())->toBe(1)
        ->and((int)DeliveryAttempt::find()->where(['runId' => $run->id])->count())->toBe(1);

    sellOutVariant($variant);

    expect($run->refresh())->toBeTrue()
        ->and($run->closedAt)->not->toBeNull()
        ->and(notificationSummary($run))->toBe([3, 3, 0, 0, 0, 'Notifications sent', 'completed']);
});

it('keeps each outcome when its request is removed before the restock sells out', function(string $outcome, array $expected) {
    [$run, $variant, $subscriptions] = ($this->restock)(2);

    if ($outcome === DeliveryAttemptModel::STATUS_CANCELLED) {
        BackInStock::$plugin->getSubscriptions()->cancel($subscriptions[0]);
    }

    if ($outcome === DeliveryAttemptModel::STATUS_UNKNOWN) {
        DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_PROCESSING, 'claimedAt' => '2026-01-01 00:00:00'], ['subscriptionId' => $subscriptions[0]->id]);
        BackInStock::$plugin->getDelivery()->recoverStalled();
    } else {
        deliverRequest($subscriptions[0], $outcome !== DeliveryAttemptModel::STATUS_FAILED);
    }

    deliverRequest($subscriptions[1]);
    removeRequests(...$subscriptions);
    sellOutVariant($variant);

    expect(notificationSummary($run))->toBe($expected);
})->with([
    ['sent', [2, 2, 0, 0, 0, 'Notifications sent', 'completed']],
    ['failed', [2, 1, 1, 0, 0, 'Some notifications failed to send', 'attention']],
    ['cancelled', [2, 1, 0, 1, 0, 'Notification sending finished', 'closed']],
    ['unknown', [2, 1, 0, 0, 1, 'Notification sending unconfirmed', 'unconfirmed']],
]);

it('keeps the totals when custom code or the deprecated job deletes a request', function(string $deletedBy) {
    [$run, $variant, $subscriptions] = ($this->restock)(3);
    deliverRequest($subscriptions[0]);
    deliverRequest($subscriptions[1]);

    if ($deletedBy === 'custom code') {
        deliverRequest($subscriptions[2]);
        $subscriptions[2]->delete();
        $expected = [3, 3, 0, 0, 0, 'Notifications sent', 'completed'];
    } else {
        // The job sends its own email and then deletes the request, so this send never gets to finish.
        BackInStock::$plugin->getSettings()->purgeRequests = true;
        (new SendEmailNotification([
            'logId' => (int)$subscriptions[2]->id,
            'confirmation' => false,
            'subject' => 'Back in stock',
            'template' => 'craft-commerce-back-in-stock/emails/notification',
        ]))->execute(Craft::$app->getQueue());
        $expected = [3, 2, 0, 0, 0, 'Notification sending finished', 'closed'];
    }

    expect(Subscription::findOne($subscriptions[2]->id))->toBeNull();

    sellOutVariant($variant);

    expect(notificationSummary($run))->toBe($expected);
})->with(['custom code', 'the deprecated job']);

it('adds sends that finish after other requests were removed', function() {
    [$run, $variant, $subscriptions] = ($this->restock)(5);
    $delivery = BackInStock::$plugin->getDelivery();
    deliverRequest($subscriptions[0]);
    deliverRequest($subscriptions[1], false);
    deliverRequest($subscriptions[2], false);
    removeRequests($subscriptions[0], $subscriptions[1]);

    deliverRequest($subscriptions[3]);
    expect(notificationSummary($run))->toBe([5, 2, 2, 0, 0, 'Some notifications failed to send', 'attention']);

    // Only the failure that's still there can be sent again.
    expect($delivery->retryFailed($run))->toBe(1)
        ->and(array_slice(notificationSummary($run), 0, 5))->toBe([5, 2, 1, 0, 0]);

    deliverRequest($subscriptions[2]);
    expect(array_slice(notificationSummary($run), 0, 5))->toBe([5, 3, 1, 0, 0]);

    // The last one is still waiting when the restock sells out.
    sellOutVariant($variant);
    expect(array_slice(notificationSummary($run), 0, 5))->toBe([5, 3, 1, 1, 0]);
});

it('corrects an unconfirmed send that finishes after another request was removed', function() {
    [$run, , $subscriptions] = ($this->restock)(2);
    deliverRequest($subscriptions[0]);

    // Recovery gives up on the send while it's under way, and the first request is removed before it finishes.
    deliverRequest($subscriptions[1], true, function() use ($run, $subscriptions): void {
        DeliveryAttempt::updateAll(['claimedAt' => '2026-01-01 00:00:00'], ['subscriptionId' => $subscriptions[1]->id]);
        BackInStock::$plugin->getDelivery()->recoverStalled();
        removeRequests($subscriptions[0]);
        expect(array_slice(notificationSummary($run), 0, 5))->toBe([2, 1, 0, 0, 1]);
    });

    expect(notificationSummary($run))->toBe([2, 2, 0, 0, 0, 'Notifications sent', 'completed']);
});

it('counts a send whose own request is removed while it’s under way', function(bool $accepted, array $expected) {
    // The failed one can't be tried again without its request.
    BackInStock::$plugin->getSettings()->maximumAttempts = 3;
    [$run, $variant, $subscriptions] = ($this->restock)(2);
    deliverRequest($subscriptions[0]);
    deliverRequest($subscriptions[1], $accepted, fn() => removeRequests($subscriptions[1]));
    sellOutVariant($variant);

    expect(notificationSummary($run))->toBe($expected);
})->with([
    'sent' => [true, [2, 2, 0, 0, 0, 'Notifications sent', 'completed']],
    'failed' => [false, [2, 1, 1, 0, 0, 'Some notifications failed to send', 'attention']],
]);

it('counts a send once when its request is removed as recovery reaches it', function(bool $isSending, array $expected) {
    [$run, , $subscriptions] = ($this->restock)(1);
    $delivery = BackInStock::$plugin->getDelivery();
    $recoverAndRemove = function() use ($delivery, $isSending, $subscriptions): void {
        DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_PROCESSING, 'claimedAt' => '2026-01-01 00:00:00'], ['subscriptionId' => $subscriptions[0]->id]);

        // Runs once recovery has found the send, and before it's marked as unconfirmed.
        $remove = function() use (&$remove, $delivery, $isSending, $subscriptions): void {
            Event::off(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_FIND, $remove);

            if (!$isSending) {
                $delivery->recoverStalled();
            }

            removeRequests($subscriptions[0]);
        };
        Event::on(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_FIND, $remove);
        $delivery->recoverStalled();
    };

    if ($isSending) {
        deliverRequest($subscriptions[0], true, $recoverAndRemove);
    } else {
        $recoverAndRemove();
    }

    expect(notificationSummary($run))->toBe($expected);
})->with([
    'a send that then finishes' => [true, [1, 1, 0, 0, 0, 'Notifications sent', 'completed']],
    'two recoveries at once' => [false, [1, 0, 0, 0, 1, 'Notification sending unconfirmed', 'unconfirmed']],
]);

it('stops saying a restock is in progress when the only sends left were removed', function(int $sent, string $title) {
    [$run, $variant, $subscriptions] = ($this->restock)(3);
    array_map(fn($subscription) => deliverRequest($subscription), array_slice($subscriptions, 0, $sent));

    expect(array_slice(notificationSummary($run), 5))->toBe(['Notifications in progress', 'open']);

    removeRequests(...array_slice($subscriptions, $sent));
    expect(notificationSummary($run))->toBe([3, $sent, 0, 0, 0, $title, 'closed']);

    sellOutVariant($variant);
    expect(notificationSummary($run))->toBe([3, $sent, 0, 0, 0, $title, 'closed']);
})->with([
    'some sent' => [2, 'Notification sending finished'],
    'none sent' => [0, 'Notification sending stopped'],
]);

it('adds customers selected after other requests were removed', function() {
    // Four more customers haven't confirmed their address yet when the restock opens.
    $variant = $this->createVariant();
    $subscriptions = array_map(fn($number) => $this->createSubscription($variant, "removed-$number@example.test"), range(1, 7));
    $unconfirmed = ['id' => array_map(fn($subscription) => $subscription->id, array_slice($subscriptions, 3))];
    Subscription::updateAll(['state' => SubscriptionModel::STATE_PENDING_VERIFICATION], $unconfirmed);
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 10);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    deliverRequest($subscriptions[0]);
    deliverRequest($subscriptions[1]);

    // This send is cancelled while the product is hidden, so the customer can be selected again.
    $product = $variant->getOwner();
    $product->enabled = false;
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();
    deliverRequest($subscriptions[2]);
    $product->enabled = true;
    expect(Craft::$app->getElements()->saveElement($product))->toBeTrue();
    expect(array_slice(notificationSummary($run), 0, 5))->toBe([3, 2, 0, 1, 0]);

    removeRequests($subscriptions[0], $subscriptions[1]);
    Subscription::updateAll(['state' => SubscriptionModel::STATE_ACTIVE], $unconfirmed);
    BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

    expect(notificationSummary($run))->toBe([7, 2, 0, 0, 0, 'Notifications in progress', 'open'])
        ->and((int)$run->eligibleCount)->toBe(7);

    array_map(fn($subscription) => deliverRequest($subscription), array_slice($subscriptions, 2));
    sellOutVariant($variant);

    expect(notificationSummary($run))->toBe([7, 7, 0, 0, 0, 'Notifications sent', 'completed']);
});

it('keeps the totals when a restock with removed requests sells out during a selection', function() {
    $variant = $this->createVariant();
    $subscriptions = array_map(fn($number) => $this->createSubscription($variant, "removed-$number@example.test"), range(1, 5));
    $unconfirmed = ['id' => [$subscriptions[2]->id, $subscriptions[3]->id, $subscriptions[4]->id]];
    Subscription::updateAll(['state' => SubscriptionModel::STATE_PENDING_VERIFICATION], $unconfirmed);
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 10);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    deliverRequest($subscriptions[0]);
    deliverRequest($subscriptions[1]);
    removeRequests($subscriptions[0], $subscriptions[1]);
    Subscription::updateAll(['state' => SubscriptionModel::STATE_ACTIVE], $unconfirmed);

    // A sell-out closes the restock without waiting any longer for a slow selection, which has added more sends than were
    // removed but hasn't saved how many it selected.
    $added = 0;
    $close = function() use (&$added, $run): void {
        if (++$added === 3) {
            BackInStock::$plugin->getDelivery()->closeSoldOutRun(RestockRun::findOne($run->id));
        }
    };
    Event::on(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_INSERT, $close);

    try {
        BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    } finally {
        Event::off(DeliveryAttempt::class, DeliveryAttempt::EVENT_AFTER_INSERT, $close);
    }

    expect(notificationSummary($run))->toBe([5, 2, 0, 3, 0, 'Notification sending finished', 'closed']);
});

it('corrects totals an earlier version left wrong when the restock sells out', function(array $wrong) {
    [$run, $variant, $subscriptions] = ($this->restock)(3);
    deliverRequest($subscriptions[0]);
    deliverRequest($subscriptions[1]);
    RestockRun::updateAll($wrong, ['id' => $run->id]);
    sellOutVariant($variant);

    expect(notificationSummary($run))->toBe([3, 2, 0, 1, 0, 'Notification sending finished', 'closed']);
})->with([
    'one short' => [['sentCount' => 1]],
    'one too high' => [['cancelledCount' => 1]],
]);

it('counts a restock with nothing removed as before', function() {
    BackInStock::$plugin->getSettings()->maximumAttempts = 2;
    [$run, $variant, $subscriptions] = ($this->restock)(4);
    deliverRequest($subscriptions[0]);
    expect(notificationSummary($run))->toBe([4, 1, 0, 0, 0, 'Notifications in progress', 'open']);

    // The first failure is tried again automatically, and the second isn't.
    deliverRequest($subscriptions[1], false);
    expect(notificationSummary($run))->toBe([4, 1, 0, 0, 0, 'Notifications in progress', 'open']);
    deliverRequest($subscriptions[1], false);
    expect(array_slice(notificationSummary($run), 0, 5))->toBe([4, 1, 1, 0, 0]);

    BackInStock::$plugin->getSubscriptions()->cancel($subscriptions[2]);
    deliverRequest($subscriptions[2]);
    sellOutVariant($variant);

    expect(notificationSummary($run))->toBe([4, 1, 1, 2, 0, 'Some notifications failed to send', 'attention'])
        ->and($run->nextBatchAt)->toBeNull();
});
