<?php
namespace verbb\backinstock\services;

use verbb\backinstock\events\SubscriptionStateEvent;
use verbb\backinstock\models\DeliveryAttempt as DeliveryAttemptModel;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\queue\jobs\SendSubscriptionMessage;
use verbb\backinstock\records\DeliveryAttempt;
use verbb\backinstock\records\RestockRun;
use verbb\backinstock\records\Subscription;

use Craft;
use craft\base\Component;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;

use DateTime;

class Subscriptions extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_CREATE_SUBSCRIPTION = 'beforeCreateSubscription';
    public const EVENT_AFTER_CREATE_SUBSCRIPTION = 'afterCreateSubscription';
    public const EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE = 'afterChangeSubscriptionState';

    public const CANCEL_SOURCE_OPERATOR = 'operator';

    private const PURGE_BATCH_SIZE = 500;
    private const EXPIRY_BATCH_SIZE = 500;
    private const MAX_CUTOFF_DAYS = 36500;


    // Public Methods
    // =========================================================================

    public function getById(int $id): ?Subscription
    {
        return Subscription::findOne($id);
    }

    public function getByUid(string $uid): ?Subscription
    {
        return Subscription::findOne(['uid' => $uid]);
    }

    public function activate(Subscription $subscription, string $source = 'verification'): bool
    {
        if ($subscription->state !== SubscriptionModel::STATE_PENDING_VERIFICATION) {
            return $subscription->state === SubscriptionModel::STATE_ACTIVE;
        }

        $previousState = $subscription->state;
        $subscription->state = SubscriptionModel::STATE_ACTIVE;
        $subscription->verifiedAt = Db::prepareDateForDb(new DateTime());
        $subscription->isNotified = false;

        // The link stays valid until its window ends, so opening it again, including after a mail scanner opened it
        // first or the request was activated another way, shows that it's already confirmed rather than an error. An
        // active request has nothing left for the link to change.

        $saved = $subscription->save(false);

        if ($saved) {
            $this->_triggerStateChange($subscription, $previousState, $source);
        }

        return $saved;
    }

    /**
     * Reserves the verification window now so a repeat submission can't queue a second email, while the token itself
     * is only created when the job runs, so it never sits in the queue and a retried job always sends a working link.
     */
    public function queueVerification(Subscription $subscription): void
    {
        $settings = Craft::$app->getPlugins()->getPlugin('craft-commerce-back-in-stock')->getSettings();

        $this->_queueVerification($subscription, (new DateTime())->modify("+{$settings->verificationWindow} hours"));
    }

    /**
     * Sends a new link only when the last one can no longer work, so repeat submissions can't flood a mailbox.
     */
    public function resendStaleVerification(Subscription $subscription): bool
    {
        if ($subscription->state !== SubscriptionModel::STATE_PENDING_VERIFICATION) {
            return false;
        }

        $expiresAt = DateTimeHelper::toDateTime($subscription->verificationExpiresAt);

        if ($expiresAt && $expiresAt >= new DateTime()) {
            return false;
        }

        // Submissions can arrive together, so only the first to replace the value it loaded sends the email.
        $settings = Craft::$app->getPlugins()->getPlugin('craft-commerce-back-in-stock')->getSettings();
        $newExpiresAt = (new DateTime())->modify("+{$settings->verificationWindow} hours");
        $loadedExpiresAt = $subscription->getOldAttribute('verificationExpiresAt');

        // The value has to change, or MySQL counts no rows and the next submission still finds the value it loaded.
        if ($loadedExpiresAt === Db::prepareDateForDb($newExpiresAt)) {
            $newExpiresAt->modify('+1 second');
        }

        $isReserved = Db::update(Subscription::tableName(), [
            'verificationExpiresAt' => Db::prepareDateForDb($newExpiresAt),
        ], [
            'id' => $subscription->id,
            'state' => SubscriptionModel::STATE_PENDING_VERIFICATION,
            'verificationExpiresAt' => $loadedExpiresAt,
        ]);

        if (!$isReserved) {
            return false;
        }

        $this->_queueVerification($subscription, $newExpiresAt);

        return true;
    }

    /**
     * Acts on a customer submitting the form again for a request they already have. The response stays the same, but
     * the request should match it: a pending request is activated once verification is no longer required, one whose
     * link expired or never arrived gets a new link, and an active request's expiry starts again.
     */
    public function resubmit(Subscription $subscription): void
    {
        $settings = Craft::$app->getPlugins()->getPlugin('craft-commerce-back-in-stock')->getSettings();

        if ($subscription->state === SubscriptionModel::STATE_PENDING_VERIFICATION) {
            if ($settings->requireVerification) {
                $this->resendStaleVerification($subscription);
            } else {
                $this->activate($subscription, 'resubmission');
            }

            return;
        }

        if ($subscription->state === SubscriptionModel::STATE_ACTIVE) {
            // Expiry counts from the last update, and the row is otherwise unchanged, so set the time directly.
            Db::update(Subscription::tableName(), ['dateUpdated' => Db::prepareDateForDb(new DateTime())], ['id' => $subscription->id], updateTimestamp: false);
        }
    }

    public function markVerificationUndelivered(Subscription $subscription): void
    {
        $subscription->verificationTokenHash = null;
        $subscription->verificationExpiresAt = null;
        $subscription->save(false);
    }

    public function prepareVerification(Subscription $subscription): string
    {
        $settings = Craft::$app->getPlugins()->getPlugin('craft-commerce-back-in-stock')->getSettings();
        $token = StringHelper::randomString(48);
        $subscription->verificationTokenHash = hash('sha256', $token);
        $subscription->verificationExpiresAt = Db::prepareDateForDb((new DateTime())->modify("+{$settings->verificationWindow} hours"));
        $subscription->save(false);

        return $token;
    }

    public function verify(int $id, string $token): bool
    {
        $subscription = $this->getById($id);

        if (!$subscription || !$subscription->verificationTokenHash || !hash_equals($subscription->verificationTokenHash, hash('sha256', $token))) {
            return false;
        }

        $expiresAt = DateTimeHelper::toDateTime($subscription->verificationExpiresAt);

        if (!$expiresAt || $expiresAt < new DateTime()) {
            return false;
        }

        // A notified request was confirmed before it was sent, so opening the link again still shows it as confirmed,
        // even when a mail scanner opened it first and the restock email went out in between. A cancelled or expired
        // request has ended, so its link no longer confirms anything.
        if ($subscription->state === SubscriptionModel::STATE_NOTIFIED) {
            return true;
        }

        return $this->activate($subscription);
    }

    public function getVerificationUrl(Subscription $subscription, string $token): string
    {
        return $this->_createLifecycleUrl($subscription, 'verify', [
            'id' => $subscription->id,
            // Craft rejects any request carrying an unrecognised `token` param before routing it.
            'verificationToken' => $token,
        ]);
    }

    public function getCancellationUrl(Subscription $subscription): string
    {
        return $this->_createLifecycleUrl($subscription, 'cancel', [
            'uid' => $subscription->uid,
            'cancellationToken' => $this->createCancellationToken($subscription),
        ]);
    }

    public function createCancellationToken(Subscription $subscription): string
    {
        $securityKey = Craft::$app->getConfig()->getGeneral()->securityKey;

        return hash_hmac('sha256', (string)$subscription->uid, $securityKey);
    }

    public function validateCancellationToken(Subscription $subscription, string $token): bool
    {
        return hash_equals($this->createCancellationToken($subscription), $token);
    }

    public function cancel(Subscription $subscription, string $source = 'recipient'): bool
    {
        // A finished subscription has nothing left to send, which is all a cancellation asks for.
        if (!in_array($subscription->state, SubscriptionModel::ACTIVE_STATES, true)) {
            return true;
        }

        $previousState = $subscription->state;
        $subscription->state = SubscriptionModel::STATE_CANCELLED;
        $subscription->activeKey = null;
        $subscription->pendingKey = null;
        $subscription->cancelledAt = Db::prepareDateForDb(new DateTime());
        $subscription->cancelSource = $source;

        $saved = $subscription->save(false);

        if ($saved) {
            $this->_triggerStateChange($subscription, $previousState, $source);
        }

        return $saved;
    }

    public function markNotified(Subscription $subscription): bool
    {
        if ($subscription->state !== SubscriptionModel::STATE_ACTIVE) {
            return $subscription->state === SubscriptionModel::STATE_NOTIFIED;
        }

        $previousState = $subscription->state;
        $subscription->state = SubscriptionModel::STATE_NOTIFIED;
        $subscription->notifiedAt = Db::prepareDateForDb(new DateTime());
        $subscription->activeKey = null;
        $subscription->isNotified = true;
        $subscription->pendingKey = null;
        $saved = $subscription->save(false);

        if ($saved) {
            $this->_triggerStateChange($subscription, $previousState, 'delivery');
        }

        return $saved;
    }

    /**
     * Removes the recipient from a delivered subscription while keeping the row its delivery history depends on.
     */
    public function scrubRecipient(Subscription $subscription): bool
    {
        $subscription->email = '';
        $subscription->recipientKey = SubscriptionModel::createRecipientKey('');
        $subscription->userId = null;
        $subscription->options = null;
        $subscription->verificationTokenHash = null;
        $subscription->verificationExpiresAt = null;

        // Transports often quote the address they rejected.
        DeliveryAttempt::updateAll(['errorMessage' => null], [
            'subscriptionId' => $subscription->id,
            'status' => [DeliveryAttemptModel::STATUS_FAILED, DeliveryAttemptModel::STATUS_UNKNOWN],
        ]);

        return $subscription->save(false);
    }

    /**
     * Honours an erasure request by ending everything this person is waiting for and removing them from every
     * subscription, on every variant and site. Rows stay for the same reason [[scrubRecipient()]] exists.
     */
    public function eraseRecipient(Subscription $subscription): int
    {
        // Already scrubbed rows share the blank key, so it can't identify a person.
        $isIdentifiable = $subscription->recipientKey !== SubscriptionModel::createRecipientKey('');
        $condition = $isIdentifiable ? ['recipientKey' => $subscription->recipientKey] : ['id' => $subscription->id];

        // Requests for one address can hold different keys when some were saved by 4.3.1 or earlier on a server with ICU 75
        // or older, so the address counts too. Scrubbed rows all have a blank one.
        if ($isIdentifiable && $subscription->email !== '') {
            $condition = ['or', $condition, ['email' => $subscription->email]];
        }

        $subscriptions = Subscription::find()->where($condition)->all();
        $erased = 0;

        foreach ($subscriptions as $recipientSubscription) {
            if (!$this->_isSameRecipient($recipientSubscription, $subscription)) {
                continue;
            }

            $this->cancel($recipientSubscription, self::CANCEL_SOURCE_OPERATOR);
            $erased += (int)$this->scrubRecipient($recipientSubscription);
        }

        return $erased;
    }

    public function expireStale(): int
    {
        $settings = Craft::$app->getPlugins()->getPlugin('craft-commerce-back-in-stock')->getSettings();
        $now = new DateTime();
        $expired = 0;

        $pendingCutoff = $this->_getCutoff($now, $settings->pendingExpiry);
        $activeCutoff = $this->_getCutoff($now, $settings->activeExpiry);

        $queries = [
            [SubscriptionModel::STATE_PENDING_VERIFICATION, $pendingCutoff],
            [SubscriptionModel::STATE_ACTIVE, $activeCutoff],
        ];

        foreach ($queries as [$state, $cutoff]) {
            // An upgraded store's legacy requests all go stale on the same day, and this runs inside Craft's garbage
            // collection, so load them in batches. Paging by ID always moves on, even past a row that didn't save.
            $lastId = 0;

            do {
                $subscriptions = Subscription::find()
                    ->where(['state' => $state])
                    ->andWhere(['<', 'dateUpdated', Db::prepareDateForDb($cutoff)])
                    ->andWhere(['>', 'id', $lastId])
                    ->orderBy(['id' => SORT_ASC])
                    ->limit(self::EXPIRY_BATCH_SIZE)
                    ->all();

                foreach ($subscriptions as $subscription) {
                    $lastId = $subscription->id;
                    $previousState = $subscription->state;
                    $subscription->state = SubscriptionModel::STATE_EXPIRED;
                    $subscription->activeKey = null;
                    $subscription->pendingKey = null;
                    $subscription->expiredAt = Db::prepareDateForDb($now);
                    $saved = $subscription->save(false);
                    $expired += (int)$saved;

                    if ($saved) {
                        $this->_triggerStateChange($subscription, $previousState, 'reconciliation');
                    }
                }
            } while (count($subscriptions) === self::EXPIRY_BATCH_SIZE);
        }

        return $expired;
    }

    public function purgeHistory(): int
    {
        $settings = Craft::$app->getPlugins()->getPlugin('craft-commerce-back-in-stock')->getSettings();

        if ($settings->historyRetention < 1) {
            return 0;
        }

        $cutoff = $this->_getCutoff(new DateTime(), $settings->historyRetention);

        // Deleting a subscription cascades its delivery attempts, which an open run counts to know who it already
        // selected, so history waits until the restock it belongs to has ended.
        $openRunAttempts = DeliveryAttempt::find()
            ->alias('attempts')
            ->innerJoin(['runs' => RestockRun::tableName()], '[[runs.id]] = [[attempts.runId]]')
            ->where(['not', ['runs.availabilityKey' => null]]);
        $purged = 0;

        foreach ([SubscriptionModel::STATE_NOTIFIED, SubscriptionModel::STATE_CANCELLED, SubscriptionModel::STATE_EXPIRED] as $state) {
            $condition = ['and', ['state' => $state], ['<', 'dateUpdated', Db::prepareDateForDb($cutoff)]];

            // MySQL keeps the locks a DELETE takes until it finishes, and sign-ups and restock sends wait for them, so
            // select the IDs first, which takes no locks, and delete them in batches. Selecting them once, and looking up the
            // ones an open run still counts by ID, stops either database reading the whole history again for each batch.
            $ids = Subscription::find()->select('id')->where($condition)->column();

            foreach (array_chunk($ids, self::PURGE_BATCH_SIZE) as $batchIds) {
                $heldIds = (clone $openRunAttempts)
                    ->select('attempts.subscriptionId')
                    ->andWhere(['attempts.subscriptionId' => $batchIds])
                    ->column();
                $purgeIds = array_diff($batchIds, $heldIds);

                // A request can change after it's selected, so only delete it if it's still completed and old. An open run
                // can't have picked it up since, because it would have to be active first.
                if ($purgeIds) {
                    $purged += Subscription::deleteAll(['and', ['id' => $purgeIds], $condition]);
                }
            }
        }

        return $purged;
    }


    // Private Methods
    // =========================================================================

    /**
     * Servers with ICU 75 or older counted `ß` and `ss` as equal when 4.3.1 or earlier saved the key, and MySQL can count
     * them as equal in the address, so either can match someone else's request. This compares the addresses as they are
     * identified now.
     */
    private function _isSameRecipient(Subscription $first, Subscription $second): bool
    {
        $emails = [$first->email, $second->email];

        if (in_array('', $emails, true)) {
            return $first->recipientKey === $second->recipientKey;
        }

        // Those servers ignored joiners as well, so an address with a stray one shares its key with the same person. Without
        // that key they count, because some languages have separate domains that differ only by a joiner.
        if ($first->recipientKey === $second->recipientKey) {
            $emails = str_replace(["\u{200C}", "\u{200D}"], '', $emails);
        }

        return SubscriptionModel::createRecipientKey($emails[0]) === SubscriptionModel::createRecipientKey($emails[1]);
    }

    private function _createLifecycleUrl(Subscription $subscription, string $action, array $params): string
    {
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $path = "craft-commerce-back-in-stock/base/$action";

        // A headless site's base URL points at its front end, so only Craft's own action URL reaches this controller.
        if ($generalConfig->headlessMode) {
            // A console queue worker has no request host, so actionUrl() would fall back to the site's base URL, which
            // is the front end. Like Craft's own headless user emails, use the control panel URL when one is set. Only
            // without the script name, as from console cpUrl() otherwise resolves `/index.php` against the site host.
            if ($generalConfig->baseCpUrl && $generalConfig->omitScriptNameInUrls && Craft::$app->getRequest()->getIsConsoleRequest()) {
                return UrlHelper::cpUrl($generalConfig->actionTrigger . '/' . $path, $params, UrlHelper::getSchemeForTokenizedUrl(true));
            }

            return UrlHelper::actionUrl($path, $params);
        }

        // Queue jobs can run inside a control panel request, but recipients need links for the site they joined from.
        return UrlHelper::siteUrl($generalConfig->actionTrigger . '/' . $path, $params, null, $subscription->siteId);
    }

    private function _queueVerification(Subscription $subscription, DateTime $expiresAt): void
    {
        $subscription->verificationTokenHash = null;
        $subscription->verificationExpiresAt = Db::prepareDateForDb($expiresAt);
        $subscription->save(false);

        Craft::$app->getQueue()->push(new SendSubscriptionMessage([
            'subscriptionId' => $subscription->id,
            'messageKey' => 'back_in_stock_verification',
        ]));
    }

    private function _triggerStateChange(Subscription $subscription, string $previousState, ?string $source): void
    {
        $this->trigger(self::EVENT_AFTER_CHANGE_SUBSCRIPTION_STATE, new SubscriptionStateEvent([
            'subscription' => $subscription,
            'previousState' => $previousState,
            'newState' => $subscription->state,
            'source' => $source,
        ]));
    }

    /**
     * Expiry has no "never" option, so a store turns it off with a very large number of days. Past about 2,000 years
     * the cutoff falls before year 1, and near PHP_INT_MAX it overflows into the far future, which the database rejects
     * either way. No request is a century old, so capping the period there selects the same requests.
     */
    private function _getCutoff(DateTime $now, int $days): DateTime
    {
        return (clone $now)->modify('-' . min($days, self::MAX_CUTOFF_DAYS) . ' days');
    }
}
