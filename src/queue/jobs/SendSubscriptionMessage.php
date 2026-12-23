<?php
namespace verbb\backinstock\queue\jobs;

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use Craft;
use craft\queue\BaseJob;

use yii\base\Exception;

class SendSubscriptionMessage extends BaseJob
{
    // Properties
    // =========================================================================

    public int $subscriptionId;
    public string $messageKey;
    public ?string $template = null;
    public ?string $subject = null;


    // Public Methods
    // =========================================================================

    public function execute($queue): void
    {
        $subscription = Subscription::findOne($this->subscriptionId);

        if (!$subscription) {
            return;
        }

        // A request cancelled or erased while this waited has nothing left to say, and may no longer have an address.
        if (!in_array($subscription->state, SubscriptionModel::ACTIVE_STATES, true)) {
            return;
        }

        $subscriptions = BackInStock::$plugin->getSubscriptions();
        $isVerification = $this->messageKey === 'back_in_stock_verification';
        $variables = [];

        if ($isVerification) {
            // The customer may have confirmed or cancelled from an earlier email while this waited in the queue.
            if ($subscription->state !== SubscriptionModel::STATE_PENDING_VERIFICATION) {
                return;
            }

            $variables['verifyUrl'] = $subscriptions->getVerificationUrl($subscription, $subscriptions->prepareVerification($subscription));
        }

        $template = $this->template;
        $subject = $this->subject;

        // Read when it's sent, so a confirmation that failed because of one of these settings can be retried once it's
        // corrected. A job queued by an earlier version or by other code can have its own values, which are kept.
        if ($this->messageKey === 'back_in_stock_confirmation') {
            $settings = BackInStock::$plugin->getSettings();

            // A subject on its own was queued without a template, which means the System Message.
            if ($template === null && $subject === null) {
                $template = $settings->getConfirmationEmailTemplate();
            }

            $subject ??= $settings->getConfirmationEmailSubject();
        }

        $result = BackInStock::$plugin->getService()->sendSubscriptionMessage(
            $subscription,
            $this->messageKey,
            $template,
            $subject,
            $variables,
        );

        // Without this, resubmitting the form would keep answering "check your email" for a message that never left.
        if ($isVerification && in_array($result['status'], [DeliveryAttemptModel::STATUS_FAILED, DeliveryAttemptModel::STATUS_UNKNOWN], true)) {
            $subscriptions->markVerificationUndelivered($subscription);
        }

        if ($result['status'] === DeliveryAttemptModel::STATUS_FAILED) {
            throw new Exception("Back in Stock message {$this->messageKey} failed for subscription {$subscription->id}: {$result['message']}");
        }
    }


    // Protected Methods
    // =========================================================================

    protected function defaultDescription(): ?string
    {
        // Craft reads this around running the job, also when the plugin is disabled or uninstalled and its translations
        // aren't registered. An error here would stop the queue for every other job.
        return BackInStock::$plugin ? Craft::t('craft-commerce-back-in-stock', 'Sending a back-in-stock subscription email') : 'Sending a back-in-stock subscription email';
    }
}
