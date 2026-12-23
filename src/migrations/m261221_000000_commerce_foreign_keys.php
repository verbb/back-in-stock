<?php
namespace verbb\backinstock\migrations;

use craft\db\Migration;
use craft\db\Query;
use craft\helpers\Db;

/**
 * Adds the foreign keys to Commerce that the install skips when Commerce isn't installed yet. A fresh install marks
 * every migration as applied, so this also runs when Commerce is installed after Back in Stock.
 */
class m261221_000000_commerce_foreign_keys extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        $foreignKeys = [
            ['{{%backinstock_records}}', 'variantId', '{{%commerce_variants}}'],
            ['{{%backinstock_records}}', 'storeId', '{{%commerce_stores}}'],
            ['{{%backinstock_inventory}}', 'variantId', '{{%commerce_variants}}'],
            ['{{%backinstock_runs}}', 'variantId', '{{%commerce_variants}}'],
            ['{{%backinstock_runs}}', 'storeId', '{{%commerce_stores}}'],
        ];

        foreach ($foreignKeys as [$table, $column, $refTable]) {
            if (!$this->db->tableExists($refTable) || Db::findForeignKey($table, [$column], $this->db) !== null) {
                continue;
            }

            // Without the key, a purged variant or deleted store left its rows behind. The key would have removed
            // them (attempts cascade from their request and run), and adding it fails while they're there.
            $this->delete($table, ['not in', $column, (new Query())->select('id')->from($refTable)]);
            $this->addForeignKey(null, $table, [$column], $refTable, ['id'], 'CASCADE', 'CASCADE');
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261221_000000_commerce_foreign_keys cannot be reverted.\n";

        return false;
    }
}
