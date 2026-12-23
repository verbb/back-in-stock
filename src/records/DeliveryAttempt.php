<?php
namespace verbb\backinstock\records;

use craft\db\ActiveRecord;
use craft\db\Query;

use yii\db\ActiveQuery;
use yii\db\Expression;

class DeliveryAttempt extends ActiveRecord
{
    // Public Methods
    // =========================================================================

    public static function tableName(): string
    {
        return '{{%backinstock_delivery_attempts}}';
    }

    /**
     * Finds each subscriber's latest attempt in a run, as `attempts`, with the given columns. The unique attempt number
     * gives exactly one for each.
     *
     * The run's attempts are only read once. Joining them to a grouped copy of themselves is slow on PostgreSQL when its
     * statistics are older than the run, because it can read the copy again for every attempt.
     */
    public static function findLatest(int $runId, array $columns): ActiveQuery
    {
        $attempts = (new Query())
            ->select([...$columns, 'recency' => new Expression('ROW_NUMBER() OVER (PARTITION BY [[subscriptionId]] ORDER BY [[attemptNumber]] DESC)')])
            ->from(static::tableName())
            ->where(['runId' => $runId]);

        return static::find()
            ->from(['attempts' => $attempts])
            ->where(['attempts.recency' => 1]);
    }
}
