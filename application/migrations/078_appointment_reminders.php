<?php defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Appointment_reminders extends EA_Migration
{
    public function up(): void
    {
        $table='appointment_notification_outbox';
        foreach ([
            'slot_memory'=>['type'=>'TEXT','null'=>true],
            'reminder_at'=>['type'=>'DATETIME','null'=>true],
            'reminder_key'=>['type'=>'CHAR','constraint'=>64,'null'=>true],
            'reminder_checked'=>['type'=>'DATETIME','null'=>true],
            'reminded_for'=>['type'=>'DATETIME','null'=>true],
        ] as $name=>$definition) {
            if (!$this->db->field_exists($name,$table)) $this->dbforge->add_column($table,[$name=>$definition]);
        }
        $name=$this->db->escape_identifiers($this->db->dbprefix($table));
        if (!$this->db->query("SHOW INDEX FROM $name WHERE Key_name = 'rdv_due'")->num_rows()) {
            $this->db->query("CREATE INDEX rdv_due ON $name (reminder_at)");
        }
        if (!$this->db->field_exists('reminders','rdv_operations')) {
            $this->dbforge->add_column('rdv_operations',['reminders'=>['type'=>'TINYINT','default'=>1]]);
        }
        // Do not enroll or send mail to existing bookings during upgrade.
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the pre-upgrade backup to retain notification state.');
    }
}
