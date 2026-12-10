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
    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        BackInStock::$plugin->getService()->queueWaitingEvaluations();
    }

    public function getTtr(): int
    {
        // Each variant takes a few queries and a queue insert, so a large catalogue can need longer than the default.
        return 3600;
    }

    public function canRetry($attempt, $error): bool
    {
        // A run that stopped part way has queued some evaluations already, and queueing them again does no harm.
        return $attempt < 3;
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        return Craft::t('craft-commerce-back-in-stock', 'Queueing back-in-stock availability checks');
    }
}
