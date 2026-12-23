<?php
namespace verbb\backinstock\queue\jobs;

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\records\DeliveryAttempt;

use Craft;
use craft\helpers\DateTimeHelper;
use craft\queue\BaseJob;

class DeliverAttempt extends BaseJob
{
    // Properties
    // =========================================================================

    public int $attemptId;

    /**
     * When the send is due, as a timestamp, if the queue couldn't hold the job for that long.
     */
    public ?int $dueAt = null;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $delivery = BackInStock::$plugin->getDelivery();

        if ($this->dueAt && $this->dueAt > DateTimeHelper::currentTimeStamp()) {
            // The attempt stays pending while it waits. One that's been cancelled has nothing left to wait for.
            if (DeliveryAttempt::find()->where(['id' => $this->attemptId, 'status' => DeliveryAttemptModel::STATUS_PENDING])->exists()) {
                $delivery->queueAttempt($this->attemptId, $this->dueAt);
            }

            return;
        }

        $delivery->deliver($this->attemptId);
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft reads this around running the job, also when the plugin is disabled or uninstalled and its translations
        // aren't registered. An error here would stop the queue for every other job.
        return BackInStock::$plugin ? Craft::t('craft-commerce-back-in-stock', 'Sending a back-in-stock notification') : 'Sending a back-in-stock notification';
    }
}
