<?php
namespace verbb\backinstock\queue\jobs;

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Log as LogRecord;

use Craft;
use craft\queue\BaseJob;

/**
 * @deprecated in 4.2.0. Use [[DeliverAttempt]] or [[SendSubscriptionMessage]] instead.
 */
class SendEmailNotification extends BaseJob
{
    // Properties
    // =========================================================================

    public int $logId;
    public bool $confirmation;
    public string $subject;
    public ?string $template = null;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $log = LogRecord::findOne($this->logId);

        if ($log) {
            // Completed or migration-suppressed requests must not send delayed queue work. Cancelled and expired
            // subscriptions keep isNotified off, so the 4.2 state is checked as well.
            if ($log->isNotified || $log->state !== SubscriptionModel::STATE_ACTIVE) {
                return;
            }

            if ($this->confirmation) {
                $result = BackInStock::$plugin->getService()->sendSubscriptionMessage(
                    $log,
                    'back_in_stock_confirmation',
                    $this->template,
                    $this->subject,
                );
                $wasSent = $result['status'] === 'sent';
            } else {
                $wasSent = BackInStock::$plugin->getService()->sendMail($log, $this->subject, $this->template);
            }

            if ($wasSent) {
                if (!$this->confirmation) {
                    if (BackInStock::$plugin->getSettings()->purgeRequests) {
                        $log->delete();
                    } else {
                        // Completing it the 4.2 way stops a later restock evaluation from notifying them again.
                        BackInStock::$plugin->getSubscriptions()->markNotified($log);
                    }
                }
            }
        } else {
            Craft::error("Couldn't find record for back in stock email. ID#" . $this->logId);
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft reads this around running the job, also when the plugin is disabled or uninstalled and its translations
        // aren't registered. An error here would stop the queue for every other job.
        return BackInStock::$plugin ? Craft::t('craft-commerce-back-in-stock', 'Sending email for back in stock plugin') : 'Sending email for back in stock plugin';
    }
}
