<?php defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Create_cancellation_history extends EA_Migration
{
    public function up(): void
    {
        $this->dbforge->add_field([
            'appointment_id'=>['type'=>'INT'],
            'provider_id'=>['type'=>'INT'],
            'customer_id'=>['type'=>'INT','null'=>true],
            'source_key'=>['type'=>'CHAR','constraint'=>64],
            'cancelled_at'=>['type'=>'DATETIME'],
            'origin'=>['type'=>'VARCHAR','constraint'=>16],
            'snapshot'=>['type'=>'MEDIUMTEXT','null'=>true],
            'mail'=>['type'=>'VARCHAR','constraint'=>20],
            'attempt_at'=>['type'=>'DATETIME','null'=>true],
            'restored_id'=>['type'=>'INT','null'=>true],
        ]);
        $this->dbforge->add_key('appointment_id',true);
        $this->dbforge->add_key(['cancelled_at','appointment_id']);
        $this->dbforge->add_key('customer_id');
        $this->dbforge->create_table('cancellation_history',true,['engine'=>'InnoDB']);
        // Older tombstones prove a cancellation, but cannot recreate the original booking.
        $history=$this->db->dbprefix('cancellation_history');
        $journal=$this->db->dbprefix('caldav_journal');
        $this->db->query("INSERT INTO $history (appointment_id,provider_id,source_key,cancelled_at,origin,mail)
            SELECT j.appointment_id,j.provider_id,j.source_key,j.updated_at,'legacy','unknown'
            FROM $journal j LEFT JOIN $history h ON h.appointment_id=j.appointment_id
            WHERE h.appointment_id IS NULL AND j.state='deleted' AND j.reason='remote_cancel_confirmed'
            AND j.record_kind='appointment' AND j.ownership='owned' AND j.id=(
                SELECT MAX(t.id) FROM $journal t WHERE t.appointment_id=j.appointment_id
                AND t.state='deleted' AND t.reason='remote_cancel_confirmed')");
    }

    public function down(): void
    {
        if ($this->db->count_all('cancellation_history')) throw new RuntimeException('Restore a backup to preserve cancellations.');
        $this->dbforge->drop_table('cancellation_history',true);
    }
}
