<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Additive LAB migration; never contacts or deletes a remote calendar. */
class Migration_Outlook_sources_and_export_scope extends EA_Migration
{
    public function up(): void
    {
        if (!$this->db->field_exists('record_kind', 'caldav_journal')) {
            $this->dbforge->add_column('caldav_journal', [
                'record_kind' => ['type' => 'VARCHAR', 'constraint' => 16, 'null' => true],
            ]);
        }
        // Only classify a journal row from its matching local record and provider.
        // Deleted historical rows have no evidence of what they were; hold them.
        $journal = $this->db->dbprefix('caldav_journal');
        $appointments = $this->db->dbprefix('appointments');
        $this->db->query("UPDATE `$journal` j JOIN `$appointments` a
            ON a.id=j.appointment_id AND a.id_users_provider=j.provider_id
            SET j.record_kind=CASE WHEN a.is_unavailability=0 THEN 'appointment'
                WHEN j.ownership='owned' THEN 'internal' ELSE 'projection' END
            WHERE j.record_kind IS NULL");
        // Preserve the local block and the full historical journal. Detach only
        // a matching owned mapping, allowing its remote copy to be read as a
        // separate external occupancy. Nothing is written to Baikal.
        $this->db->query("UPDATE `$appointments` a JOIN `$journal` j
            ON a.id=j.appointment_id AND a.id_users_provider=j.provider_id
            AND a.id_caldav_calendar=j.uid
            SET a.id_caldav_calendar=NULL
            WHERE j.record_kind='internal' AND j.ownership='owned'");
        $this->db->query("UPDATE `$journal` SET state='held', action=NULL, retry_at=NULL,
            reason='internal_local_only' WHERE record_kind='internal' AND ownership='owned'");
        $this->db->query("UPDATE `$journal` SET state='held', retry_at=NULL,
            reason='unverified_legacy_record_type' WHERE record_kind IS NULL AND state IN ('pending','conflict')");
        if (!$this->db->table_exists('outlook_sources')) {
            $this->dbforge->add_field([
                'provider_id' => ['type' => 'INT', 'null' => false],
                'generation' => ['type' => 'CHAR', 'constraint' => 32, 'null' => false],
                'encrypted_url' => ['type' => 'TEXT', 'null' => false],
                'timezone' => ['type' => 'VARCHAR', 'constraint' => 128, 'null' => false],
                'covered_start' => ['type' => 'DATETIME', 'null' => true],
                'covered_end' => ['type' => 'DATETIME', 'null' => true],
                'intervals' => ['type' => 'MEDIUMTEXT', 'null' => true],
                'last_success' => ['type' => 'DATETIME', 'null' => true],
                'last_attempt' => ['type' => 'DATETIME', 'null' => true],
                'attempt_token' => ['type' => 'CHAR', 'constraint' => 32, 'null' => true],
                'last_error' => ['type' => 'VARCHAR', 'constraint' => 64, 'null' => true],
            ]);
            $this->dbforge->add_key('provider_id', true);
            $this->dbforge->create_table('outlook_sources', true, ['engine' => 'InnoDB']);
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Calendar source provenance must be preserved. Restore a verified LAB backup to downgrade.');
    }
}
