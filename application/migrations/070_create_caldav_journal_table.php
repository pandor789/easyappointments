<?php defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Durable single-calendar reconciliation state and outbox.
 * No foreign key on appointment_id: deletion intents must survive local deletion.
 */
class Migration_Create_caldav_journal_table extends EA_Migration
{
    public function up(): void
    {
        $this->dbforge->add_field([
            'id' => ['type' => 'BIGINT', 'auto_increment' => true],
            'provider_id' => ['type' => 'INT', 'null' => false],
            'source_key' => ['type' => 'CHAR', 'constraint' => 64, 'null' => false],
            'appointment_id' => ['type' => 'INT', 'null' => false],
            'uid' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => false],
            'local_hash' => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
            'remote_etag' => ['type' => 'VARCHAR', 'constraint' => 512, 'null' => true],
            'state' => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => false],
            'action' => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true],
            'attempts' => ['type' => 'INT', 'default' => 0],
            'retry_at' => ['type' => 'DATETIME', 'null' => true],
            'reason' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->dbforge->add_key('id', true);
        $this->dbforge->add_key(['provider_id', 'source_key', 'appointment_id']);
        $this->dbforge->add_key(['provider_id', 'source_key', 'state', 'retry_at']);
        $this->dbforge->create_table('caldav_journal', true, ['engine' => 'InnoDB']);
        // CodeIgniter's forge supports ordinary composite indexes, not portable unique indexes.
        $this->db->query('ALTER TABLE `' . $this->db->dbprefix('caldav_journal') .
            '` ADD UNIQUE KEY caldav_journal_identity (provider_id, source_key, appointment_id)');
    }

    public function down(): void
    {
        // Downgrading with unsettled operations would discard durable cancellations.
        if (!$this->db->table_exists('caldav_journal')) {
            return;
        }
        if ($this->db->where_in('state', ['pending', 'conflict'])->count_all_results('caldav_journal')) {
            throw new RuntimeException('Resolve or export pending CalDAV journal records before downgrading.');
        }
        $this->dbforge->drop_table('caldav_journal', true);
    }
}
