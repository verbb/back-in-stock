<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\records\DeliveryAttempt;

use craft\db\Query;
use craft\db\Table;
use craft\helpers\DateTimeHelper;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;
use yii\mail\BaseMailer;
use yii\mail\MailEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Runs the callback with Craft's clock stopped at a UTC time.
 */
function atUtcTime(string $time, callable $callback): mixed
{
    DateTimeHelper::pause(new DateTime($time, new DateTimeZone('UTC')));

    try {
        return $callback();
    } finally {
        DateTimeHelper::resume();
    }
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->batchSize = 1;
    $settings->batchDelay = 0;

    // Clocks go forward at 07:00 UTC on 8 March 2026 and back at 06:00 UTC on 1 November 2026.
    $this->timeZone = Craft::$app->getTimeZone();
    Craft::$app->setTimeZone('America/New_York');

    // Restocks a variant with this many people waiting and returns their attempts.
    $this->selectRecipients = function(int $count): array {
        $variant = $this->createVariant();

        for ($i = 1; $i <= $count; $i++) {
            $this->createSubscription($variant, "clock-change-$i@example.test");
        }

        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);
        Craft::$app->getQueue()->releaseAll();
        $run = BackInStock::$plugin->getAvailability()->evaluate((int)$variant->id, (int)$variant->siteId);

        return DeliveryAttempt::find()->where(['runId' => $run->id])->orderBy(['id' => SORT_ASC])->all();
    };
});

afterEach(function() {
    Craft::$app->setTimeZone($this->timeZone);
});

it('spaces batches by the batch delay when there’s a clock change between them', function() {
    // From any day of the year, at least one of these batches is on the other side of a clock change.
    $days = 91;
    BackInStock::$plugin->getSettings()->batchDelay = $days * 86400;
    $dueAt = array_map(fn(DeliveryAttempt $attempt) => strtotime("$attempt->dueAt UTC"), ($this->selectRecipients)(4));
    $delays = (new Query())
        ->select('delay')
        ->from(Table::QUEUE)
        ->where(['description' => 'Sending a back-in-stock notification'])
        ->orderBy(['id' => SORT_ASC])
        ->column();

    expect(array_map(fn(int $time) => ($time - $dueAt[0]) / 3600, $dueAt))->toEqual([0, $days * 24, $days * 48, $days * 72])
        ->and(array_map(fn($delay) => round($delay / 3600), $delays))->toEqual([0, $days * 24, $days * 48, $days * 72]);
});

it('only recovers sends that are really stuck or overdue just after a clock change', function(string $now, array $times) {
    $attempts = ($this->selectRecipients)(4);
    [$sending, $stuck, $scheduled, $overdue] = $attempts;
    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_PROCESSING, 'claimedAt' => $times['sending']], ['id' => $sending->id]);
    DeliveryAttempt::updateAll(['status' => DeliveryAttemptModel::STATUS_PROCESSING, 'claimedAt' => $times['stuck']], ['id' => $stuck->id]);
    DeliveryAttempt::updateAll(['dueAt' => $times['scheduled']], ['id' => $scheduled->id]);
    DeliveryAttempt::updateAll(['dueAt' => $times['overdue']], ['id' => $overdue->id]);

    $recovered = atUtcTime($now, fn() => BackInStock::$plugin->getDelivery()->recoverStalled());

    foreach ($attempts as $attempt) {
        $attempt->refresh();
    }

    expect($recovered)->toMatchArray(['interrupted' => 1, 'requeued' => 1])
        ->and($sending->status)->toBe(DeliveryAttemptModel::STATUS_PROCESSING)
        ->and($stuck->status)->toBe(DeliveryAttemptModel::STATUS_UNKNOWN)
        ->and($scheduled->dueAt)->toBe($times['scheduled'])
        ->and($overdue->dueAt)->toBe($now);
})->with([
    // Sending for 20 seconds, sending for 61 minutes, due in a minute and due 16 minutes ago.
    'clocks go forward' => ['2026-03-08 07:02:00', [
        'sending' => '2026-03-08 07:01:40',
        'stuck' => '2026-03-08 06:01:00',
        'scheduled' => '2026-03-08 07:03:00',
        'overdue' => '2026-03-08 06:46:00',
    ]],
    'clocks go back' => ['2026-11-01 06:05:00', [
        'sending' => '2026-11-01 06:04:40',
        'stuck' => '2026-11-01 05:04:00',
        'scheduled' => '2026-11-01 06:06:00',
        'overdue' => '2026-11-01 05:49:00',
    ]],
]);

it('schedules an automatic retry a minute later when the clocks go back in between', function() {
    [$attempt] = ($this->selectRecipients)(1);
    $mailer = Craft::$app->getMailer();
    $mailer->setTransport(Transport::fromDsn('null://null'));
    $handler = function(MailEvent $event): void {
        $event->isValid = false;
    };
    $mailer->on(BaseMailer::EVENT_BEFORE_SEND, $handler);

    try {
        atUtcTime('2026-11-01 05:59:30', fn() => BackInStock::$plugin->getDelivery()->deliver((int)$attempt->id));
    } finally {
        $mailer->off(BaseMailer::EVENT_BEFORE_SEND, $handler);
    }

    expect(DeliveryAttempt::findOne(['runId' => $attempt->runId, 'attemptNumber' => 2])->dueAt)->toBe('2026-11-01 06:00:30');
});
