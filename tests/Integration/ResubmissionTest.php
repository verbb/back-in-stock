<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\controllers\BaseController;
use verbb\backinstock\events\SubscriptionStateEvent;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\Subscription;
use verbb\backinstock\services\Subscriptions;

use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\web\Request;
use craft\web\Response;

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

    // The link still only works within its window, and only while the request is waiting.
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
