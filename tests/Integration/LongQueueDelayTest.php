<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\RestockRun as RestockRunModel;
use verbb\backinstock\models\Settings;
use verbb\backinstock\queue\jobs\DeliverAttempt as DeliverAttemptJob;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;

use craft\db\Query;
use craft\db\Table;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\queue\Queue;

use craft\commerce\Plugin as Commerce;

use Symfony\Component\Mailer\Transport;
use yii\base\Event;
use yii\mail\BaseMailer;
use yii\queue\PushEvent;
use yii\queue\Queue as BaseQueue;
use yii\queue\sync\Queue as SyncQueue;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Puts a queue behind Craft's that refuses a delay above 900 seconds, as Amazon SQS does. Craft Cloud works this way.
 */
class RefusingProxyQueue extends BaseQueue
{
    public array $delays = [];

    public function status($id): int
    {
        return self::STATUS_WAITING;
    }

    protected function pushMessage($message, $ttr, $delay, $priority): string
    {
        if ($delay > 900) {
            throw new RuntimeException("DelaySeconds $delay is not between 0 and 900.");
        }

        $this->delays[] = (int)$delay;

        return '';
    }
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $settings->notificationPolicy = Settings::NOTIFICATION_POLICY_ALL;
    $settings->batchSize = 1;
    $settings->batchDelay = 700;
    $settings->maximumAttempts = 6;
    $this->originalQueue = Craft::$app->getQueue();
    Craft::$app->getMailer()->setTransport(Transport::fromDsn('null://null'));

    // Puts a variant back in stock with this many customers waiting, and returns its ID.
    $this->restock = function(int $count): int {
        $variant = $this->createVariant();

        for ($i = 1; $i <= $count; $i++) {
            $this->createSubscription($variant, "long-delay-$variant->id-$i@example.test");
        }

        Commerce::getInstance()->getInventory()->updatePurchasableInventoryLevel($variant, 5);

        return (int)$variant->id;
    };
});

afterEach(function() {
    DateTimeHelper::resume();
    Craft::$app->set('queue', $this->originalQueue);
});

function useQueue(?BaseQueue $proxyQueue): void
{
    Craft::$app->set('queue', Craft::createObject(['class' => Queue::class, 'proxyQueue' => $proxyQueue]));
}

function attemptsFor(int $variantId): array
{
    return DeliveryAttempt::find()
        ->where(['runId' => RestockRun::find()->select('id')->where(['variantId' => $variantId])->column()])
        ->orderBy(['id' => SORT_ASC])
        ->all();
}

/**
 * The attempt's jobs still in Craft's queue table, by ID.
 */
function queuedJobsFor(int $attemptId): array
{
    $jobs = [];

    foreach ((new Query())->select(['id', 'job'])->from(Table::QUEUE)->where(['fail' => false])->orderBy(['id' => SORT_ASC])->all() as $row) {
        $job = Craft::$app->getQueue()->serializer->unserialize(is_resource($row['job']) ? stream_get_contents($row['job']) : $row['job']);

        if ($job instanceof DeliverAttemptJob && $job->attemptId === $attemptId) {
            $jobs[(string)$row['id']] = $job;
        }
    }

    return $jobs;
}

/**
 * Moves the clock and runs whatever jobs the attempt has at that point, including one the queue might deliver early.
 */
function runJobsAt(DateTime $start, int $seconds, int $attemptId): void
{
    // Pauses stack, so end the last one first.
    DateTimeHelper::resume();
    DateTimeHelper::pause((clone $start)->modify("+$seconds seconds"));

    foreach (array_keys(queuedJobsFor($attemptId)) as $id) {
        Craft::$app->getQueue()->executeJob($id);
    }
}

it('selects every recipient and checks the next variant when the queue refuses long delays', function() {
    $proxyQueue = new RefusingProxyQueue();
    useQueue($proxyQueue);
    $first = ($this->restock)(5);
    $second = ($this->restock)(1);
    $proxyQueue->delays = [];

    $result = BackInStock::$plugin->getAvailability()->reconcile();
    $run = RestockRun::find()->where(['variantId' => $first])->one();

    expect($result)->toBe(['evaluated' => 2, 'runs' => 2])
        ->and(attemptsFor($first))->toHaveCount(5)
        ->and($run->selectedCount)->toBe(5)
        ->and($run->status)->toBe(RestockRunModel::STATUS_COMPLETED)
        ->and(attemptsFor($second))->toHaveCount(1)
        ->and(max($proxyQueue->delays))->toBe(900);

    foreach (attemptsFor($first) as $index => $attempt) {
        expect(strtotime($attempt->dueAt . ' UTC') - strtotime($run->openedAt . ' UTC'))->toBeGreaterThanOrEqual($index * 700)->toBeLessThan($index * 700 + 30);
    }
});

it('waits until a send is due when the queue can only hold part of the wait', function() {
    useQueue(new RefusingProxyQueue());
    $start = new DateTime();
    DateTimeHelper::pause($start);
    $variantId = ($this->restock)(4);
    BackInStock::$plugin->getAvailability()->evaluate($variantId, (int)Craft::$app->getSites()->getPrimarySite()->id);
    $attempt = attemptsFor($variantId)[3];
    $dueIn = strtotime($attempt->dueAt . ' UTC') - $start->getTimestamp();

    foreach ([899, 900, 1800, $dueIn - 1] as $seconds) {
        runJobsAt($start, $seconds, $attempt->id);
        $attempt->refresh();

        // One job at a time carries the wait, and nothing is claimed until the send is due.
        expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_PENDING)
            ->and($attempt->claimedAt)->toBeNull()
            ->and(queuedJobsFor($attempt->id))->toHaveCount(1);
    }

    runJobsAt($start, $dueIn, $attempt->id);
    $attempt->refresh();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_SENT)
        ->and(queuedJobsFor($attempt->id))->toBe([]);
});

it('stops waiting for a send that was cancelled', function() {
    useQueue(new RefusingProxyQueue());
    $start = new DateTime();
    DateTimeHelper::pause($start);
    $variantId = ($this->restock)(4);
    BackInStock::$plugin->getAvailability()->evaluate($variantId, (int)Craft::$app->getSites()->getPrimarySite()->id);
    $attempt = attemptsFor($variantId)[3];
    BackInStock::$plugin->getDelivery()->closeSoldOutRun(RestockRun::findOne($attempt->runId));

    runJobsAt($start, 900, $attempt->id);
    $attempt->refresh();

    expect($attempt->status)->toBe(DeliveryAttemptModel::STATUS_CANCELLED)
        ->and(queuedJobsFor($attempt->id))->toBe([]);
});

it('sends once when recovery requeues a send whose own job is still waiting', function() {
    useQueue(new RefusingProxyQueue());
    $start = (new DateTime())->modify('-3 hours');
    DateTimeHelper::pause($start);
    $variantId = ($this->restock)(1);
    BackInStock::$plugin->getAvailability()->evaluate($variantId, (int)Craft::$app->getSites()->getPrimarySite()->id);
    $attempt = attemptsFor($variantId)[0];
    Db::delete(Table::QUEUE, ['id' => array_keys(queuedJobsFor($attempt->id))]);
    $attempt->dueAt = Db::prepareDateForDb((clone $start)->modify('+1000 seconds'));
    $attempt->save(false);
    BackInStock::$plugin->getDelivery()->queueAttempt((int)$attempt->id, $start->getTimestamp() + 1000);

    // Nothing has run since, so both the waiting job and the recovered one are in the queue.
    DateTimeHelper::resume();
    expect(BackInStock::$plugin->getDelivery()->recoverStalled()['requeued'])->toBe(1)
        ->and(queuedJobsFor($attempt->id))->toHaveCount(2);

    $sent = 0;
    $count = function() use (&$sent): void {
        $sent++;
    };
    Event::on(BaseMailer::class, BaseMailer::EVENT_AFTER_SEND, $count);

    try {
        runJobsAt(new DateTime(), 1, $attempt->id);
    } finally {
        Event::off(BaseMailer::class, BaseMailer::EVENT_AFTER_SEND, $count);
    }

    $attempt->refresh();

    expect($sent)->toBe(1)
        ->and($attempt->status)->toBe(DeliveryAttemptModel::STATUS_SENT)
        ->and(queuedJobsFor($attempt->id))->toBe([]);
});

it('schedules a retry due later than the queue can hold', function() {
    $proxyQueue = new RefusingProxyQueue();
    useQueue($proxyQueue);
    $variantId = ($this->restock)(1);
    BackInStock::$plugin->getAvailability()->evaluate($variantId, (int)Craft::$app->getSites()->getPrimarySite()->id);
    $attempt = attemptsFor($variantId)[0];
    $attempt->attemptNumber = 5;
    $attempt->save(false);
    $reject = function($event): void {
        $event->isValid = false;
    };
    Event::on(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, $reject);

    try {
        BackInStock::$plugin->getDelivery()->deliver($attempt->id);
    } finally {
        Event::off(BaseMailer::class, BaseMailer::EVENT_BEFORE_SEND, $reject);
    }

    $retry = attemptsFor($variantId)[1];

    expect($retry->attemptNumber)->toBe(6)
        ->and(end($proxyQueue->delays))->toBe(900)
        ->and(queuedJobsFor($retry->id))->toHaveCount(1)
        ->and(RestockRun::findOne($retry->runId)->nextBatchAt)->toBe($retry->dueAt);
});

it('queues one job for the whole wait on Craft’s own queue', function() {
    useQueue(null);
    $variantId = ($this->restock)(4);
    BackInStock::$plugin->getAvailability()->evaluate($variantId, (int)Craft::$app->getSites()->getPrimarySite()->id);
    $attempt = attemptsFor($variantId)[3];
    $jobs = queuedJobsFor($attempt->id);

    expect($jobs)->toHaveCount(1)
        ->and((int)(new Query())->select('delay')->from(Table::QUEUE)->where(['id' => array_key_first($jobs)])->scalar())->toBeGreaterThan(2070)->toBeLessThanOrEqual(2100);
});

it('sends straight away on Yii’s sync queue, which ignores delays', function() {
    $queue = new SyncQueue();
    Craft::$app->set('queue', $queue);
    $pushed = 0;

    // Drops jobs past the tenth, so a job that keeps queueing itself fails the test instead of never finishing.
    $queue->on(BaseQueue::EVENT_BEFORE_PUSH, function(PushEvent $event) use (&$pushed): void {
        if ($event->job instanceof DeliverAttemptJob && ++$pushed > 10) {
            $event->handled = true;
        }
    });

    $variantId = ($this->restock)(4);
    $queue->run();

    expect($pushed)->toBe(4)
        ->and(array_column(attemptsFor($variantId), 'status'))->toBe(array_fill(0, 4, DeliveryAttemptModel::STATUS_SENT));
});
