<?php
namespace verbb\backinstock\queue\jobs;

use verbb\backinstock\BackInStock;

use Craft;
use craft\queue\BaseJob;

class EvaluateAvailability extends BaseJob
{
    // Properties
    // =========================================================================

    public int $variantId;
    public int $siteId;

    /**
     * A restock the inventory change found sold out. The queue may run after the stock has come back, so the job closes
     * it before reading stock, and the return starts a new restock rather than reusing the old one.
     */
    public ?int $soldOutRunId = null;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        if ($this->soldOutRunId) {
            BackInStock::$plugin->getAvailability()->closeSoldOutRun($this->soldOutRunId);
        }

        BackInStock::$plugin->getAvailability()->evaluate($this->variantId, $this->siteId);
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft reads this around running the job, also when the plugin is disabled or uninstalled and its translations
        // aren't registered. An error here would stop the queue for every other job.
        return BackInStock::$plugin ? Craft::t('craft-commerce-back-in-stock', 'Evaluating back-in-stock availability') : 'Evaluating back-in-stock availability';
    }
}
