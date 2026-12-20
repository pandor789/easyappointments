<?php defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Create_appointment_notification_outbox extends EA_Migration
{
    public function up(): void
    {
        $this->dbforge->add_field([
            'appointment_id' => ['type' => 'INT', 'null' => false],
            'provider_id' => ['type' => 'INT', 'null' => false],
            'source_key' => ['type' => 'CHAR', 'constraint' => 64, 'null' => true],
            'revision' => ['type' => 'CHAR', 'constraint' => 64, 'null' => false],
            'kind' => ['type' => 'VARCHAR', 'constraint' => 8, 'null' => false],
            'manage_mode' => ['type' => 'TINYINT', 'default' => 0],
            'snapshot' => ['type' => 'TEXT', 'null' => true],
            'reason' => ['type' => 'TEXT', 'null' => true],
            'state' => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => false],
            'verified_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => false],
        ]);
        $this->dbforge->add_key('appointment_id', true);
        $this->dbforge->add_key(['state', 'updated_at']);
        $this->dbforge->create_table('appointment_notification_outbox', true, ['engine' => 'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->where_in('state', ['waiting', 'verified', 'sending', 'uncertain'])->count_all_results('appointment_notification_outbox')) {
            throw new RuntimeException('Pending appointment notifications must be reviewed before downgrading.');
        }
        $this->dbforge->drop_table('appointment_notification_outbox', true);
    }
}
