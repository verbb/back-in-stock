<?php

use verbb\backinstock\BackInStock;
use verbb\backinstock\models\Log;
use verbb\backinstock\models\Subscription as SubscriptionModel;
use verbb\backinstock\records\Subscription;

use craft\commerce\elements\Variant;
use craft\db\Connection;
use craft\helpers\App;
use craft\helpers\Db;
use craft\helpers\StringHelper;

use yii\log\Logger;

uses(verbb\backinstock\tests\Integration\TestCase::class);

/**
 * Runs $callback once, just before the first savepoint $work creates. Dev Mode profiles each statement before running it,
 * which gives a deterministic point between a sign-up's look-up and its transaction.
 */
function beforeFirstSavepoint(callable $callback, callable $work): void
{
    $original = Yii::getLogger();
    $logger = new class($original, $callback) extends Logger {
        private bool $_fired = false;

        public function __construct(private Logger $_inner, private $_callback)
        {
            parent::__construct();
        }

        public function log($message, $level, $category = 'application'): void
        {
            if (!$this->_fired && is_string($message) && str_starts_with($message, 'SAVEPOINT')) {
                $this->_fired = true;
                ($this->_callback)();
            }

            $this->_inner->log($message, $level, $category);
        }
    };

    Yii::setLogger($logger);

    try {
        $work();
    } finally {
        Yii::setLogger($original);
    }
}

function signUp(Variant $variant, string $email): Log
{
    $log = new Log(['variantId' => $variant->id, 'siteId' => $variant->siteId, 'locale' => Craft::$app->language]);
    $log->setEmail($email);
    BackInStock::$plugin->getLogs()->saveLog($log);

    return $log;
}

/**
 * Moves a request to another store, as if it was made while its site belonged to that store.
 */
function leaveInFormerStore(Subscription $subscription, string $email): void
{
    $db = Craft::$app->getDb();
    $db->createCommand()->insert('{{%commerce_stores}}', [
        'name' => 'Former store',
        'handle' => 'formerStore' . StringHelper::randomString(6),
        'primary' => false,
        'dateCreated' => Db::prepareDateForDb(new DateTime()),
        'dateUpdated' => Db::prepareDateForDb(new DateTime()),
        'uid' => StringHelper::UUID(),
    ])->execute();
    $storeId = (int)$db->getLastInsertID('{{%commerce_stores}}');
    $db->createCommand()->update(Subscription::tableName(), [
        'storeId' => $storeId,
        'activeKey' => SubscriptionModel::createActiveKey($email, (int)$subscription->variantId, (int)$subscription->siteId, $storeId, $subscription->locale),
    ], ['id' => $subscription->id], [], false)->execute();
}

beforeEach(function() {
    $settings = BackInStock::$plugin->getSettings();
    $settings->requireVerification = false;
    $settings->sendConfirmation = false;
});

it('doesn’t hold up another customer’s sign-up while one is being saved', function() {
    if (!Craft::$app->getDb()->getIsMysql()) {
        $this->markTestSkipped('Gap locks are specific to MySQL.');
    }

    // The test's own transaction stays open, so this sign-up still holds every lock it took.
    $variant = $this->createVariant();
    $subscription = $this->createSubscription($variant, 'first-customer@example.test');

    /** @var Connection $otherProcess */
    $otherProcess = Craft::createObject(App::dbConfig());
    $otherProcess->open();

    try {
        // The variant isn't committed, so its foreign key can't be checked from here.
        $otherProcess->createCommand('SET SESSION innodb_lock_wait_timeout = 1, foreign_key_checks = 0')->execute();
        $transaction = $otherProcess->beginTransaction();

        try {
            $inserted = $otherProcess->createCommand()->insert(Subscription::tableName(), [
                'email' => 'second-customer@example.test',
                'variantId' => $variant->id,
                'siteId' => $variant->siteId,
                'storeId' => $subscription->storeId,
                'state' => SubscriptionModel::STATE_ACTIVE,
                'recipientKey' => hash('sha256', 'recipient'),
                'pendingKey' => hash('sha256', 'pending'),
                'activeKey' => hash('sha256', 'active'),
            ])->execute();
        } finally {
            $transaction->rollBack();
        }
    } finally {
        $otherProcess->close();
    }

    expect($inserted)->toBe(1);
});

it('treats a sign-up as a duplicate when the same one takes over a former store’s identity first', function() {
    $variant = $this->createVariant();
    $email = 'both-at-once@example.test';
    $former = $this->createSubscription($variant, $email);
    leaveInFormerStore($former, $email);
    $first = null;
    $second = null;

    // Both sign-ups find the former request, and the first is saved before the second begins its transaction.
    beforeFirstSavepoint(function() use ($variant, $email, &$first): void {
        $first = signUp($variant, $email);
    }, function() use ($variant, $email, &$second): void {
        $second = signUp($variant, $email);
    });

    $former->refresh();

    expect($first?->id)->not->toBeNull()
        ->and($first->hasErrors())->toBeFalse()
        ->and($second->id)->toBeNull()
        ->and($second->getHasOnlyDuplicateError())->toBeTrue()
        ->and(Subscription::findOne($first->id)->pendingKey)->not->toBeNull()
        ->and($former->pendingKey)->toBeNull()
        ->and($former->state)->toBe(SubscriptionModel::STATE_ACTIVE);
});
