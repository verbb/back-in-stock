<?php
namespace verbb\backinstock\queue\jobs;

use verbb\backinstock\BackInStock;

use Craft;
use craft\queue\BaseJob;

use yii\queue\RetryableJobInterface;

/**
 * Queues an availability evaluation for every variant someone is waiting for, or that has a restock under way, after a
 * change that can make any of them available or unavailable without a stock change.
 */
class EvaluateWaitingVariants extends BaseJob implements RetryableJobInterface
{
    // Properties
    // =========================================================================

    /**
     * The saved availability settings, when saving them is what queued the job.
     */
    public array $settings = [];
    public ?float $savedAt = null;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        // Craft loads settings once per process, so a queue runner that was already going when these were saved would
        // check stock with the old ones, here and in every later evaluation and send. A process started since then
        // keeps the settings it loaded, which can be newer than these if this job is a late retry.
        if ($this->savedAt > YII_BEGIN_TIME) {
            BackInStock::$plugin->getSettings()->setAttributes($this->settings, false);
        }

        BackInStock::$plugin->getService()->queueWaitingEvaluations();
    }

    public function getTtr(): int
    {
        // Each variant takes a few queries and a queue insert, so a large catalogue can need longer than the default.
        return 3600;
    }

    public function canRetry($attempt, $error): bool
    {
        // A run that stopped part way has queued some evaluations already, and queueing them again does no harm. Without
        // the plugin a retry can't succeed, and waiting for it would hold up other jobs for as long as the TTR.
        return BackInStock::$plugin && $attempt < 3;
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft reads this around running the job, also when the plugin is disabled or uninstalled and its translations
        // aren't registered. An error here would stop the queue for every other job.
        return BackInStock::$plugin ? Craft::t('craft-commerce-back-in-stock', 'Queueing back-in-stock availability checks') : 'Queueing back-in-stock availability checks';
    }
}
