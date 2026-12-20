<?php defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Caldav_conflict_scope extends EA_Migration
{
    public function up(): void
    {
        $this->dbforge->add_column('caldav_journal', [
            'ownership' => ['type' => 'VARCHAR', 'constraint' => 16, 'default' => 'legacy'],
            'remote_start' => ['type' => 'DATETIME', 'null' => true],
            'remote_end' => ['type' => 'DATETIME', 'null' => true],
        ]);
        // Old imported unavailabilities never become writable just because their UID resembles an EA UID.
        // Existing records without proven creation provenance are left read-only.
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar ownership must not be discarded. Restore a verified backup to downgrade.');
    }
}
