<?php
namespace verbb\backinstock\migrations;

use craft\db\Migration;

class m261210_000000_record_uid_index extends Migration
{
    // Public Methods
    // =========================================================================

    public function safeUp(): bool
    {
        // Cancellation links find their request by UID.
        $this->createIndexIfMissing('{{%backinstock_records}}', ['uid'], false);

        return true;
    }

    public function safeDown(): bool
    {
        echo "m261210_000000_record_uid_index cannot be reverted.\n";

        return false;
    }
}
