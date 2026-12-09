<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Settings;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\SendEmailNotification;
use verbb\backinstock\records\Subscription;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

function runLegacyNotificationJob(Subscription $subscription, bool $confirmation = false): int
{
    $sent = 0;
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $handler = function(MailEvent $event) use (&$sent): void {
        $sent++;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        (new SendEmailNotification([
            'logId' => (int)$subscription->id,
            'confirmation' => $confirmation,
            'subject' => 'Back in stock',
            'template' => $confirmation ? 'craft-commerce-back-in-stock/emails/confirmation' : 'craft-commerce-back-in-stock/emails/notification',
        ]))->execute(Craft::$app->getQueue());
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    return $sent;
}

it('completes a subscription sent by a queued 4.1 notification job so it isn’t notified again', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'legacy-sent@example.test');

    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);

    expect(runLegacyNotificationJob($subscription))->toBe(1);

    $subscription->refresh();

    expect($subscription->state)->toBe(SubscriptionModel::STATE_NOTIFIED)
        ->and($subscription->notifiedAt)->not->toBeNull()
        ->and($subscription->activeKey)->toBeNull()
        ->and((bool)$subscription->isNotified)->toBeTrue()
        ->and(BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId))->toBeNull();
});

it('skips queued 4.1 jobs for subscriptions that are no longer waiting', function(string $state, bool $confirmation) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'legacy-finished@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);

    if ($state === SubscriptionModel::STATE_CANCELLED) {
        BackInStock::$plugin->getSubscriptions()->cancel($subscription);
    } else {
        // Mirrors what expireStale() writes, without waiting out the expiry window.
        $subscription->state = SubscriptionModel::STATE_EXPIRED;
        $subscription->activeKey = null;
        $subscription->pendingKey = null;
        $subscription->save(false);
    }

    expect(runLegacyNotificationJob($subscription, $confirmation))->toBe(0);

    $subscription->refresh();

    expect($subscription->state)->toBe($state)
        ->and((bool)$subscription->isNotified)->toBeFalse();
})->with([
    'cancelled notification' => [SubscriptionModel::STATE_CANCELLED, false],
    'cancelled confirmation' => [SubscriptionModel::STATE_CANCELLED, true],
    'expired notification' => [SubscriptionModel::STATE_EXPIRED, false],
]);
