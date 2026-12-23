<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\BaseController;
use verbb\backinstock\events\SubscriptionStateEvent;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

use Symfony\Component\Mailer\Transport;

use yii\base\Event;
use yii\queue\PushEvent;
use yii\queue\Queue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function openVerificationLinkForResubmission(int $id, string $token): array
{
    $app = Craft::$app;
    $consoleRequest = $app->getRequest();
    $request = Craft::createObject(Request::class);
    $request->setQueryParams(['id' => (string)$id, 'verificationToken' => $token]);
    $request->getHeaders()->set('Accept', 'application/json');

    try {
        $app->set('request', $request);
        $controller = new BaseController('base', BackInStock::$plugin, ['request' => $request, 'response' => new Response()]);

        return $controller->actionVerify()->data;
    } finally {
        $app->set('request', $consoleRequest);
    }
}

/**
 * Runs the callback and returns the subscription emails it queued, without sending them.
 */
function captureSubscriptionMessages(callable $callback): array
{
    $jobs = [];
    $queue = Craft::$app->getQueue();
    $handler = function(PushEvent $event) use (&$jobs): void {
        if ($event->job instanceof SendSubscriptionMessage) {
            $jobs[] = $event->job->messageKey;
        }
    };
    $queue->on(Queue::EVENT_BEFORE_PUSH, $handler);

    try {
        $callback();
    } finally {
        $queue->off(Queue::EVENT_BEFORE_PUSH, $handler);
    }

    return $jobs;
}

it('tells a customer who opens their verification link again that the request is already confirmed', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription = $this->createSubscription($this->createVariant(), 'verify-again@example.test');
    $token = $subscriptions->prepareVerification($subscription);

    expect(openVerificationLinkForResubmission((int)$subscription->id, $token))->toBe(['success' => true, 'message' => 'Your back-in-stock notification is confirmed.'])
        ->and(openVerificationLinkForResubmission((int)$subscription->id, $token))->toBe(['success' => true, 'message' => 'Your back-in-stock notification is already confirmed.'])
        ->and(openVerificationLinkForResubmission((int)$subscription->id, 'not-the-token'))->toBe(['success' => false, 'message' => 'This verification link is invalid or has expired.']);

    // The link still only works within its window, and not once the request has been cancelled.
    $subscription->refresh();
    $subscription->verificationExpiresAt = Db::prepareDateForDb((new DateTime())->modify('-1 minute'));
    $subscription->save(false);

    expect(openVerificationLinkForResubmission((int)$subscription->id, $token)['success'])->toBeFalse();

    $cancelled = $this->createSubscription($this->createVariant(), 'verify-cancelled@example.test');
    $cancelledToken = $subscriptions->prepareVerification($cancelled);
    $subscriptions->verify((int)$cancelled->id, $cancelledToken);
    $subscriptions->cancel($cancelled);

    expect(openVerificationLinkForResubmission((int)$cancelled->id, $cancelledToken)['success'])->toBeFalse()
        ->and(Subscription::findOne($cancelled->id)->state)->toBe(SubscriptionModel::STATE_CANCELLED);
});

it('tells a customer who opens their verification link again after being notified that the request is already confirmed', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $settings->batchDelay = 0;
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'verify-notified@example.test');
    $token = $subscriptions->prepareVerification($subscription);
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    expect(openVerificationLinkForResubmission((int)$subscription->id, $token))->toBe(['success' => true, 'message' => 'Your back-in-stock notification is confirmed.']);

    // The product comes back and the customer is notified before they open the link again, as when a mail scanner
    // opened it first.
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    BackInStock::$plugin->getDelivery()->deliver((int)DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $subscription->id])->id);

    expect(Subscription::findOne($subscription->id)->state)->toBe(SubscriptionModel::STATE_NOTIFIED)
        ->and(openVerificationLinkForResubmission((int)$subscription->id, $token))->toBe(['success' => true, 'message' => 'Your back-in-stock notification is already confirmed.'])
        ->and(openVerificationLinkForResubmission((int)$subscription->id, 'not-the-token'))->toBe(['success' => false, 'message' => 'This verification link is invalid or has expired.'])
        ->and(Subscription::findOne($subscription->id)->state)->toBe(SubscriptionModel::STATE_NOTIFIED);

    $subscription->refresh();
    $subscription->verificationExpiresAt = Db::prepareDateForDb((new DateTime())->modify('-1 minute'));
    $subscription->save(false);

    expect(openVerificationLinkForResubmission((int)$subscription->id, $token)['success'])->toBeFalse();

    // A request that expired has ended, as a cancelled one has.
    $expired = $this->createSubscription($this->createVariant(), 'verify-expired@example.test');
    $expiredToken = $subscriptions->prepareVerification($expired);
    $subscriptions->verify((int)$expired->id, $expiredToken);
    Subscription::updateAll(['state' => SubscriptionModel::STATE_EXPIRED], ['id' => $expired->id]);

    expect(openVerificationLinkForResubmission((int)$expired->id, $expiredToken)['success'])->toBeFalse();
});

it('activates a pending request when the customer resubmits after verification was turned off', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription = $this->createSubscription($this->createVariant(), 'resubmit-pending@example.test');
    $subscriptions->queueVerification($subscription);
    $sources = [];
    $handler = function(SubscriptionStateEvent $event) use (&$sources): void {
        $sources[] = [$event->newState, $event->source];
    };

    // The link has expired, which would send a new one while verification is still required.
    $subscription->verificationExpiresAt = Db::prepareDateForDb((new DateTime())->modify('-1 minute'));
    $subscription->save(false);
    $settings->requireVerification = false;
    Event::on(Subscriptions::class, Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $handler);

    try {
        $messages = captureSubscriptionMessages(fn() => $subscriptions->resubmit($subscription));
    } finally {
        Event::off(Subscriptions::class, Subscriptions::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, $handler);
    }

    $subscription->refresh();

    expect($messages)->toBe([])
        ->and($subscription->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and($sources)->toBe([[SubscriptionModel::STATE_ACTIVE, 'resubmission']]);
});

it('tells a customer whose request a resubmission activated that their old link is already confirmed', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription = $this->createSubscription($this->createVariant(), 'resubmit-old-link@example.test');
    $token = $subscriptions->prepareVerification($subscription);

    $settings->requireVerification = false;
    $subscriptions->resubmit($subscription);

    expect(Subscription::findOne($subscription->id)->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and(openVerificationLinkForResubmission((int)$subscription->id, $token))->toBe(['success' => true, 'message' => 'Your back-in-stock notification is already confirmed.']);
});

it('still sends a new link to a pending request whose link expired while verification is required', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = true;
    $settings->sendConfirmation = false;
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $subscription = $this->createSubscription($this->createVariant(), 'resubmit-expired-link@example.test');
    $subscriptions->queueVerification($subscription);

    expect(captureSubscriptionMessages(fn() => $subscriptions->resubmit($subscription)))->toBe([]);

    $subscription->verificationExpiresAt = Db::prepareDateForDb((new DateTime())->modify('-1 minute'));
    $subscription->save(false);

    expect(captureSubscriptionMessages(fn() => $subscriptions->resubmit($subscription)))->toBe(['back_in_stock_verification'])
        ->and(Subscription::findOne($subscription->id)->state)->toBe(SubscriptionModel::STATE_PENDING_VERIFICATION);
});

it('starts an active request’s expiry again when the customer resubmits', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->activeExpiry = 30;
    $subscriptions = BackInStock::$plugin->getSubscriptions();
    $resubmitted = $this->createSubscription($this->createVariant(), 'resubmit-active@example.test');
    $untouched = $this->createSubscription($this->createVariant(), 'resubmit-untouched@example.test');
    $nearlyExpired = Db::prepareDateForDb((new DateTime())->modify('-29 days -23 hours'));

    foreach ([$resubmitted, $untouched] as $subscription) {
        Craft::$app->getDb()->createCommand()->update(Subscription::tableName(), ['dateUpdated' => $nearlyExpired], ['id' => $subscription->id], [], false)->execute();
    }

    $subscriptions->resubmit(Subscription::findOne($resubmitted->id));

    // Two hours later, only the request nobody resubmitted has expired.
    $twoHoursAgo = fn(string $date) => Db::prepareDateForDb((new DateTime($date))->modify('-2 hours'));
    Craft::$app->getDb()->createCommand()->update(Subscription::tableName(), ['dateUpdated' => $twoHoursAgo(Subscription::findOne($resubmitted->id)->dateUpdated)], ['id' => $resubmitted->id], [], false)->execute();
    Craft::$app->getDb()->createCommand()->update(Subscription::tableName(), ['dateUpdated' => $twoHoursAgo($nearlyExpired)], ['id' => $untouched->id], [], false)->execute();
    $subscriptions->expireStale();

    expect(Subscription::findOne($resubmitted->id)->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and(Subscription::findOne($untouched->id)->state)->toBe(SubscriptionModel::STATE_EXPIRED);
});

it('creates a new request when the customer subscribes again after their site moved to another store', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $original = $this->createSubscription($variant, 'moved-store@example.test');

    // The request was made while the site belonged to another store.
    $db = Craft::$app->getDb();
    $db->createCommand()->insert('{{%commerce_stores}}', [
        'name' => 'Previous store',
        'handle' => 'previousStore' . StringHelper::randomString(6),
        'primary' => false,
        'dateCreated' => Db::prepareDateForDb(new DateTime()),
        'dateUpdated' => Db::prepareDateForDb(new DateTime()),
        'uid' => StringHelper::UUID(),
    ])->execute();
    $previousStoreId = (int)$db->getLastInsertID('{{%commerce_stores}}');
    $db->createCommand()->update(Subscription::tableName(), [
        'storeId' => $previousStoreId,
        'activeKey' => SubscriptionModel::createActiveKey('moved-store@example.test', (int)$variant->id, (int)$variant->siteId, $previousStoreId, Craft::$app->language),
    ], ['id' => $original->id], [], false)->execute();

    $log = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $log->setEmail('moved-store@example.test');

    expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeTrue();

    $original->refresh();
    $replacement = Subscription::findOne($log->id);

    expect($replacement->id)->not->toBe($original->id)
        ->and($replacement->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and((int)$replacement->storeId)->toBe((int)$variant->getStore()->id)
        ->and($replacement->pendingKey)->not->toBeNull()
        ->and($original->state)->toBe(SubscriptionModel::STATE_ACTIVE)
        ->and($original->pendingKey)->toBeNull();

    // Within one store, the same request is still a duplicate.
    $duplicate = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $duplicate->setEmail('moved-store@example.test');

    expect(BackInStock::$plugin->getLogs()->saveLog($duplicate))->toBeFalse()
        ->and($duplicate->getHasOnlyDuplicateError())->toBeTrue();
});

it('keeps another store’s request identity when a new request turns out to be a duplicate', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $email = 'moved-back@example.test';
    $storeId = (int)$variant->getStore()->id;
    $db = Craft::$app->getDb();
    $db->createCommand()->insert('{{%commerce_stores}}', [
        'name' => 'Other store',
        'handle' => 'otherStore' . StringHelper::randomString(6),
        'primary' => false,
        'dateCreated' => Db::prepareDateForDb(new DateTime()),
        'dateUpdated' => Db::prepareDateForDb(new DateTime()),
        'uid' => StringHelper::UUID(),
    ])->execute();
    $otherStoreId = (int)$db->getLastInsertID('{{%commerce_stores}}');

    // A request made while the site was in the other store, and one made here since, which took over the identity both
    // share. A failed save once gave that identity back to the other store's request.
    $other = $this->createSubscription($variant, $email);
    $pendingKey = $other->pendingKey;
    $db->createCommand()->update(Subscription::tableName(), [
        'storeId' => $otherStoreId,
        'activeKey' => SubscriptionModel::createActiveKey($email, (int)$variant->id, (int)$variant->siteId, $otherStoreId, Craft::$app->language),
    ], ['id' => $other->id], [], false)->execute();
    $here = $this->createSubscription($variant, $email);
    $db->createCommand()->update(Subscription::tableName(), ['pendingKey' => null], ['id' => $here->id], [], false)->execute();
    $db->createCommand()->update(Subscription::tableName(), ['pendingKey' => $pendingKey], ['id' => $other->id], [], false)->execute();

    $log = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $log->setEmail($email);

    expect(BackInStock::$plugin->getLogs()->saveLog($log))->toBeFalse()
        ->and($log->getHasOnlyDuplicateError())->toBeTrue()
        ->and(Subscription::findOne($other->id)->pendingKey)->toBe($pendingKey);
});
