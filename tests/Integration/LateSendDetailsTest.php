<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;

use craft\commerce\Plugin as Commerce;
use craft\helpers\Db;

use Symfony\Component\Mailer\Transport;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

it('saves the late result’s own details when a send finishes after recovery marked it unconfirmed', function(int $heldFor, bool $accepted, ?string $recovered, array $expected) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchDelay = 0;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->maximumAttempts = 1;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'late-send@example.test');
    Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 1);
    $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);
    $attemptId = (int)DeliveryAttempt::find()->select('id')->where(['runId' => $run->id])->scalar();
    $duringSend = null;

    // Recovery runs while the worker is still inside the mailer.
    $hold = function(MailEvent $event) use ($attemptId, $heldFor, $accepted, &$duringSend): void {
        DeliveryAttempt::updateAll(['claimedAt' => Db::prepareDateForDb(new DateTime("-$heldFor seconds"))], ['id' => $attemptId]);
        BackInStock::$plugin->getDelivery()->recoverStalled();
        $duringSend = DeliveryAttempt::findOne($attemptId)->errorCode;
        $event->isValid = $accepted;
    };
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $hold);

    try {
        BackInStock::$plugin->getDelivery()->deliver($attemptId);
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $hold);
    }

    $attempt = DeliveryAttempt::findOne($attemptId);
    $run->refresh();

    expect($duringSend)->toBe($recovered)
        ->and([$attempt->status, $attempt->errorCode, $attempt->errorMessage === null])->toBe($expected)
        ->and((string)$attempt->errorMessage)->not->toContain('The worker stopped')
        ->and([(int)$run->sentCount, (int)$run->failedCount, (int)$run->unknownCount])->toBe($accepted ? [1, 0, 0] : [0, 1, 0]);
})->with([
    'sent after recovery' => [3700, true, 'worker-interrupted', [DeliveryAttemptModel::STATUS_SENT, null, true]],
    'failed after recovery' => [3700, false, 'worker-interrupted', [DeliveryAttemptModel::STATUS_FAILED, 'mailer-rejected', false]],
    'sent before recovery applies' => [3500, true, null, [DeliveryAttemptModel::STATUS_SENT, null, true]],
]);
