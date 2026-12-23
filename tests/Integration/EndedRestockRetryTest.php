<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Variant;
use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;

use Symfony\Component\Mailer\Transport;

use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Makes an attempt due and delivers it. The mailer refuses it unless told otherwise, and the callback runs while the
 * email is with the mailer. Returns how many emails were accepted.
 */
function deliverRestockAttempt(?DeliveryAttempt $attempt, bool $accepted = false, ?callable $duringSend = null): int
{
    $sent = 0;
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $handler = function(MailEvent $event) use (&$sent, $accepted, $duringSend): void {
        if ($duringSend) {
            $duringSend();
        }

        $event->isValid = $accepted;
        $sent += (int)$accepted;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        if ($attempt) {
            BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id);
        }
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    return $sent;
}

function changeRestockStock(Variant $variant, int $stock): ?RestockRun
{
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, $stock);

    return BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
}

function restockAttemptFor(RestockRun $run, Subscription $subscription, int $number = 1): ?DeliveryAttempt
{
    return DeliveryAttempt::findOne(['runId' => $run->id, 'subscriptionId' => $subscription->id, 'attemptNumber' => $number]);
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_STOCK_MATCHED;
    $settings->subscribersPerUnit = 1;
    $settings->batchDelay = 0;
    $settings->maximumAttempts = 3;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

it('doesn’t send a restock’s automatic retry on top of the next restock, whichever of the failure and the sell-out is first', function(bool $soldOutDuringSend) {
    $variant = $this->createVariant();
    $first = $this->createSubscription($variant, 'ended-first@example.test');
    $second = $this->createSubscription($variant, 'ended-second@example.test');
    $run = changeRestockStock($variant, 2);
    $sellOut = fn() => changeRestockStock($variant, 0);

    deliverRestockAttempt(restockAttemptFor($run, $first));
    deliverRestockAttempt(restockAttemptFor($run, $second), false, $soldOutDuringSend ? $sellOut : null);

    if (!$soldOutDuringSend) {
        $sellOut();
    }

    $run->refresh();

    // Both failed for the same reason, so both read the same, and there's nothing for staff to act on.
    foreach ([$first, $second] as $subscription) {
        $retry = restockAttemptFor($run, $subscription, 2);

        expect($retry->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
            ->and($retry->errorCode)->toBe('stock-unavailable')
            ->and($retry->completedAt)->not->toBeNull();
    }

    expect($run->availabilityKey)->toBeNull()
        ->and($run->failedCount)->toBe(0)
        ->and($run->cancelledCount)->toBe(2)
        ->and($run->nextBatchAt)->toBeNull()
        ->and(BackInStock::$plugin->getDelivery()->needsReview($run))->toBeFalse();

    // One unit comes back, and every job still queued for either restock runs.
    $nextRun = changeRestockStock($variant, 1);
    $sent = deliverRestockAttempt(restockAttemptFor($nextRun, $first), true);
    $sent += deliverRestockAttempt(restockAttemptFor($run, $first, 2), true);
    $sent += deliverRestockAttempt(restockAttemptFor($run, $second, 2), true);

    expect($nextRun->id)->not->toBe($run->id)
        ->and($sent)->toBe(1)
        ->and(restockAttemptFor($nextRun, $second))->toBeNull()
        ->and(Subscription::findOne($second->id)->state)->toBe('active');

    // The customer who missed out is still on the list for the next unit.
    $nextRun = changeRestockStock($variant, 2);

    expect(deliverRestockAttempt(restockAttemptFor($nextRun, $second), true))->toBe(1);
})->with(['sold out during the send' => true, 'sold out after the failure' => false]);

it('leaves nothing on an ended restock for recovery to send', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'ended-recovery@example.test');
    $run = changeRestockStock($variant, 1);

    deliverRestockAttempt(restockAttemptFor($run, $subscription), false, fn() => changeRestockStock($variant, 0));
    DeliveryAttempt::updateAll(['dueAt' => Db::prepareDateForDb(new DateTime('-1 hour'))], ['runId' => $run->id]);

    expect(DeliveryAttempt::find()->where(['runId' => $run->id, 'status' => DeliveryAttemptModel::STATUS_PENDING])->exists())->toBeFalse()
        ->and(BackInStock::$plugin->getDelivery()->recoverStalled()['requeued'])->toBe(0);
});

it('still retries a failed send automatically while the restock is open', function() {
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'open-retry@example.test');
    $run = changeRestockStock($variant, 1);

    deliverRestockAttempt(restockAttemptFor($run, $subscription));
    $run->refresh();

    expect(restockAttemptFor($run, $subscription, 2)->status)->toBe(DeliveryAttemptModel::STATUS_PENDING)
        ->and($run->nextBatchAt)->not->toBeNull()
        ->and($run->failedCount)->toBe(0)
        ->and($run->cancelledCount)->toBe(0)
        ->and(deliverRestockAttempt(restockAttemptFor($run, $subscription, 2), true))->toBe(1);
});

it('leaves a staff retry of an ended restock as failed, without an automatic one after it', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'staff-first@example.test');
    $subscription = $this->createSubscription($variant, 'staff-second@example.test');
    $run = changeRestockStock($variant, 2);

    // Its last automatic attempt fails, so it's left for staff.
    BackInStock::$plugin->getSettings()->maximumAttempts = 1;
    deliverRestockAttempt(restockAttemptFor($run, $subscription), false, fn() => changeRestockStock($variant, 0));
    BackInStock::$plugin->getSettings()->maximumAttempts = 5;

    // Stored dates have one-second precision, so put the end of the restock clearly before the retry.
    RestockRun::updateAll(['closedAt' => Db::prepareDateForDb(new DateTime('-1 minute'))], ['id' => $run->id]);
    changeRestockStock($variant, 1);
    $run->refresh();

    expect($run->failedCount)->toBe(1)
        ->and($delivery->retryFailed($run))->toBe(1);

    deliverRestockAttempt(restockAttemptFor($run, $subscription, 2));
    $run->refresh();

    expect(restockAttemptFor($run, $subscription, 2)->status)->toBe(DeliveryAttemptModel::STATUS_FAILED)
        ->and(restockAttemptFor($run, $subscription, 3))->toBeNull()
        ->and($run->failedCount)->toBe(1)
        ->and($run->cancelledCount)->toBe(1)
        ->and($delivery->needsReview($run))->toBeTrue()
        // They can ask again, and it goes out during the next restock.
        ->and($delivery->retryFailed($run))->toBe(1)
        ->and(deliverRestockAttempt(restockAttemptFor($run, $subscription, 3), true))->toBe(1);

    $run->refresh();

    expect($run->sentCount)->toBe(1)
        ->and($run->failedCount)->toBe(0);
});

it('doesn’t retry a staff retry that was being sent when the restock ended', function() {
    $delivery = BackInStock::$plugin->getDelivery();
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'staff-during@example.test');
    $run = changeRestockStock($variant, 1);

    BackInStock::$plugin->getSettings()->maximumAttempts = 1;
    deliverRestockAttempt(restockAttemptFor($run, $subscription));
    BackInStock::$plugin->getSettings()->maximumAttempts = 5;
    $run->refresh();

    expect($delivery->retryFailed($run))->toBe(1);

    deliverRestockAttempt(restockAttemptFor($run, $subscription, 2), false, fn() => changeRestockStock($variant, 0));
    $run->refresh();

    expect(restockAttemptFor($run, $subscription, 3)->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
        ->and($run->failedCount)->toBe(0)
        ->and($run->cancelledCount)->toBe(1);
});
