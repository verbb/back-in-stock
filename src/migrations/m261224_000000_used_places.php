<?php
namespace verbb\backinstock\migrations;

use craft\db\Migration;

class m261224_000000_used_places extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        if (!$this->db->columnExists('{{%backinstock_runs}}', 'usedPlaces')) {
            $this->addColumn('{{%backinstock_runs}}', 'usedPlaces', $this->integer()->notNull()->defaultValue(0)->after('subscribersPerUnit'));
        }

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261224_000000_used_places cannot be reverted.\n";

        return false;
    }
}
