<?php
namespace verbb\backinstock\services;

use verbb\backinstock\BackInStock;
use verbb\backinstock\events\LogEvent;
use verbb\backinstock\events\SubscriptionEvent;
use verbb\backinstock\models\Log;
use verbb\backinstock\records\Log as LogRecord;
use verbb\backinstock\models\Subscription;

use Craft;
use craft\base\MemoizableArray;
use craft\db\Query;
use craft\helpers\ArrayHelper;
use craft\helpers\Json;

use yii\base\Component;
use yii\db\IntegrityException;

use Exception;
use Throwable;

use craft\commerce\Plugin as Commerce;

/**
 * @deprecated in 4.2.0. Use [[Subscriptions]] and [[Availability]] instead.
 */
class Logs extends Component
{
    // Constants
    // =========================================================================

    public const EVENT_BEFORE_SAVE_LOG = 'beforeSaveLog';
    public const EVENT_AFTER_SAVE_LOG = 'afterSaveLog';
    public const EVENT_BEFORE_DELETE_LOG = 'beforeDeleteLog';
    public const EVENT_AFTER_DELETE_LOG = 'afterDeleteLog';


    // Properties
    // =========================================================================

    private ?MemoizableArray $_logs = null;


    // Public Methods
    // =========================================================================

    public function getAllLogs(): array
    {
        return $this->_logs()->all();
    }

    public function saveLog(Log $log, bool $runValidation = true): bool
    {
        $isNewLog = !$log->id;
        $log->siteId ??= Craft::$app->getSites()->getCurrentSite()->id;

        // Fire a 'beforeSaveLog' event
        if ($this->hasEventHandlers(self::EVENT_BEFORE_SAVE_LOG)) {
            $this->trigger(self::EVENT_BEFORE_SAVE_LOG, new LogEvent([
                'log' => $log,
                'isNew' => $isNewLog,
            ]));
        }

        if ($runValidation && !$log->validate()) {
            Craft::info('Log not saved due to validation error.', __METHOD__);

            return false;
        }

        $logRecord = $this->_getLogRecordById($log->id);

        // A 4.x log only says whether the request was notified, and reads as not notified when it's pending, cancelled or
        // expired. So an update keeps the request's state, owner and store unless that flag changed, or re-saving a
        // loaded log would make an ended request active again.
        $changesLifecycle = $isNewLog || (bool)$logRecord->isNotified !== $log->isNotified;
        $logRecord->email = $log->getEmail();
        $logRecord->variantId = $log->variantId;
        $logRecord->siteId = $log->siteId;
        $logRecord->locale = $log->locale;
        $logRecord->options = $log->options;
        $logRecord->isNotified = $log->isNotified;

        $store = Commerce::getInstance()->getStores()->getStoreBySiteId($log->siteId);

        if (!$store) {
            $log->addError('siteId', Craft::t('craft-commerce-back-in-stock', 'Unable to find a Commerce store for this site.'));

            return false;
        }

        $settings = BackInStock::$plugin->getSettings();
        $logRecord->recipientKey = Subscription::createRecipientKey($log->getEmail());

        if ($isNewLog) {
            $logRecord->userId = Craft::$app->getUser()->getIdentity()?->id;
            $logRecord->storeId = $store->id;
        }

        if ($changesLifecycle) {
            $logRecord->state = $log->isNotified
                ? Subscription::STATE_NOTIFIED
                : ($settings->requireVerification && $isNewLog ? Subscription::STATE_PENDING_VERIFICATION : Subscription::STATE_ACTIVE);
            $logRecord->pendingKey = $log->getPendingIdentityKey();
            $logRecord->activeKey = $log->isNotified ? null : Subscription::createActiveKey($log->getEmail(), $log->variantId, $log->siteId, $logRecord->storeId, $log->locale);
        } else {
            // The keys follow a changed email, variant, site or language, but only while the request still holds them.
            $logRecord->pendingKey = $logRecord->pendingKey !== null ? $log->getPendingIdentityKey() : null;
            $logRecord->activeKey = $logRecord->activeKey !== null ? Subscription::createActiveKey($log->getEmail(), $log->variantId, $log->siteId, $logRecord->storeId, $log->locale) : null;
        }

        if ($isNewLog) {
            $event = new SubscriptionEvent(['subscription' => $logRecord]);
            BackInStock::$plugin->getSubscriptions()->trigger(Subscriptions::EVENT_BEFORE_CREATE_SUBSCRIPTION, $event);

            if (!$event->isValid) {
                $log->addError('email', Craft::t('craft-commerce-back-in-stock', 'The notification request could not be created.'));

                return false;
            }

            $logRecord->email = Log::cleanEmail($logRecord->email);

            // Identity values must reflect any safe field changes made by listeners.
            $logRecord->recipientKey = Subscription::createRecipientKey($logRecord->email);
            $logRecord->pendingKey = in_array($logRecord->state, Subscription::ACTIVE_STATES, true)
                ? Log::createPendingKey($logRecord->email, $logRecord->variantId, $logRecord->siteId, $logRecord->locale)
                : null;
            $logRecord->activeKey = in_array($logRecord->state, Subscription::ACTIVE_STATES, true)
                ? Subscription::createActiveKey($logRecord->email, $logRecord->variantId, $logRecord->siteId, $logRecord->storeId, $logRecord->locale)
                : null;
            $logRecord->isNotified = $logRecord->state === Subscription::STATE_NOTIFIED;
        }

        // The duplicate check is per store, so a request left in the store its site used to belong to gives up the
        // identity it shares with this one. Hardly any sign-up has one, and on MySQL an update that matches no row locks
        // the gap its key would go in, which deadlocks customers signing up together, so look for it without a lock.
        $formerRequestId = $isNewLog && $logRecord->pendingKey
            ? LogRecord::find()
                ->select('id')
                ->where(['pendingKey' => $logRecord->pendingKey])
                ->andWhere(['not', ['storeId' => $logRecord->storeId]])
                ->scalar()
            : null;

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            // It stays as it is otherwise, and expires as usual. The transaction keeps the identity there if this request
            // turns out to be a duplicate after all. The ID alone keeps the lock to that one row, and clearing the key
            // again is harmless if another sign-up got there first.
            if ($formerRequestId) {
                LogRecord::updateAll(['pendingKey' => null], ['id' => $formerRequestId]);
            }

            $logRecord->save(false);
            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            if ($isNewLog && $e instanceof IntegrityException && $this->_isDuplicateKeyException($e)) {
                $duplicateId = LogRecord::find()->select('id')->where(['activeKey' => $logRecord->activeKey])->scalar();

                if ($duplicateId) {
                    $log->markAsDuplicate((int)$duplicateId);

                    return false;
                }
            }

            throw $e;
        }

        if (!$log->id) {
            $log->id = $logRecord->id;
        }

        // Fire an 'afterSaveLog' event
        if ($this->hasEventHandlers(self::EVENT_AFTER_SAVE_LOG)) {
            $this->trigger(self::EVENT_AFTER_SAVE_LOG, new LogEvent([
                'log' => $log,
                'isNew' => $isNewLog,
            ]));
        }

        if ($isNewLog) {
            BackInStock::$plugin->getSubscriptions()->trigger(Subscriptions::EVENT_AFTER_CREATE_SUBSCRIPTION, new SubscriptionEvent([
                'subscription' => $logRecord,
            ]));
        }

        return true;
    }


    // Private Methods
    // =========================================================================

    private function _logs(): MemoizableArray
    {
        if (!isset($this->_logs)) {
            $this->_logs = new MemoizableArray(
                $this->_createLogQuery()->all(),
                fn(array $result) => new Log($result),
            );
        }

        return $this->_logs;
    }

    private function _createLogQuery(): Query
    {
        // Only the columns the legacy Log model declares, as each selected column is assigned to it.
        return (new Query())
            ->select([
                'id',
                'email',
                'variantId',
                'siteId',
                'locale',
                'options',
                'isNotified',
                'pendingKey',
                'dateCreated',
                'dateUpdated',
                'uid',
            ])
            ->from(['{{%backinstock_records}}']);
    }

    private function _getLogRecordById(?int $logId = null): ?LogRecord
    {
        if ($logId !== null) {
            $logRecord = LogRecord::findOne(['id' => $logId]);

            if (!$logRecord) {
                throw new Exception(Craft::t('craft-commerce-back-in-stock', 'No log exists with the ID “{id}”.', ['id' => $logId]));
            }
        } else {
            $logRecord = new LogRecord();
        }

        return $logRecord;
    }

    private function _isDuplicateKeyException(IntegrityException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? null;
        $driverCode = (int)($exception->errorInfo[1] ?? 0);

        return $sqlState === '23505' || ($sqlState === '23000' && $driverCode === 1062);
    }

}
