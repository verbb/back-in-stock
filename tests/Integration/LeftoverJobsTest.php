<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\queue\jobs\DeliverAttempt;
use verbb\backinstock\queue\jobs\EvaluateAvailability;
use verbb\backinstock\queue\jobs\EvaluateWaitingVariants;
use verbb\backinstock\queue\jobs\SendEmailNotification;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;

use craft\db\Query;
use craft\db\Table;
use craft\queue\BaseJob;

use yii\i18n\MessageSource;
use yii\i18n\MissingTranslationEvent;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Stands in for another plugin's job.
 */
class OtherPluginJob extends BaseJob
{
    public static int $runs = 0;

    public function execute($queue): void
    {
        self::$runs++;
    }
}

/**
 * Runs the callback as if the plugin was disabled or uninstalled. Its classes still load, but not its translations.
 */
function withoutPlugin(callable $callback): mixed
{
    $plugin = BackInStock::$plugin;
    $i18n = Craft::$app->getI18n();
    $translations = $i18n->translations;
    BackInStock::$plugin = null;
    unset($i18n->translations[$plugin->t9nCategory]);

    try {
        return $callback();
    } finally {
        BackInStock::$plugin = $plugin;
        $i18n->translations = $translations;
    }
}

dataset('jobs', [
    'a send' => [fn() => new DeliverAttempt(['attemptId' => 1]), 'Sending a back-in-stock notification'],
    'an availability check' => [fn() => new EvaluateAvailability(['variantId' => 1, 'siteId' => 1]), 'Evaluating back-in-stock availability'],
    'checks for every waiting variant' => [fn() => new EvaluateWaitingVariants(), 'Queueing back-in-stock availability checks'],
    'a 4.1 email' => [fn(int $id) => new SendEmailNotification(['logId' => $id, 'confirmation' => false, 'subject' => 'Back']), 'Sending email for back in stock plugin'],
    'a subscription email' => [fn(int $id) => new SendSubscriptionMessage(['subscriptionId' => $id, 'messageKey' => 'back_in_stock_confirmation']), 'Sending a back-in-stock subscription email'],
]);

it('fails a job left in the queue without the plugin, and runs the jobs behind it', function(Closure $createJob, string $description) {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $subscription = $this->createSubscription($this->createVariant(), 'leftover@example.test');
    $job = $createJob((int)$subscription->id);
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();
    $id = $queue->push($job);
    $queue->push(new OtherPluginJob());
    OtherPluginJob::$runs = 0;

    withoutPlugin(function() use ($queue, $job, $description): void {
        $queue->run();

        expect($job->getDescription())->toBe($description)
            ->and(array_column($queue->getJobInfo(), 'description'))->toBe([$description]);
    });

    expect($queue->isFailed($id))->toBeTrue()
        ->and(OtherPluginJob::$runs)->toBe(1);
})->with('jobs');

it('runs a job that failed without the plugin once the plugin is back and the job is retried', function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
    $variant = $this->createVariant();
    $this->createSubscription($variant, 'leftover-retry@example.test');
    $queue = Craft::$app->getQueue();
    $queue->releaseAll();
    $id = $queue->push(new EvaluateWaitingVariants());

    withoutPlugin(fn() => $queue->executeJob($id));
    expect($queue->isFailed($id))->toBeTrue();

    $queue->retry($id);
    $queue->executeJob($id);

    expect($queue->isDone($id))->toBeTrue()
        ->and((new Query())->from(Table::QUEUE)->where(['description' => 'Evaluating back-in-stock availability'])->count())->toEqual(1);
});

it('still translates job descriptions, and retries checks for every waiting variant, while the plugin is on', function(Closure $createJob, string $description) {
    // Stands in for a site's own translation of the plugin.
    $source = Craft::$app->getI18n()->getMessageSource(BackInStock::$plugin->t9nCategory);
    $translator = function(MissingTranslationEvent $event): void {
        $event->translatedMessage = $event->language === 'de-DE' ? "DE $event->message" : null;
    };
    $source->on(MessageSource::EVENT_MISSING_TRANSLATION, $translator);
    $language = Craft::$app->language;
    $job = $createJob(1);

    try {
        expect($job->getDescription())->toBe($description);

        Craft::$app->language = 'de-DE';

        expect($job->getDescription())->toBe("DE $description");
    } finally {
        Craft::$app->language = $language;
        $source->off(MessageSource::EVENT_MISSING_TRANSLATION, $translator);
    }

    if ($job instanceof EvaluateWaitingVariants) {
        expect($job->canRetry(2, null))->toBeTrue()
            ->and($job->canRetry(3, null))->toBeFalse();
    }
})->with('jobs');
