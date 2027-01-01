<?php defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Create_rdv_operations extends EA_Migration
{
    public function up(): void
    {
        if (!$this->db->table_exists('rdv_operations')) {
            $this->dbforge->add_field([
                'id'=>['type'=>'INT'],
                'profile'=>['type'=>'TEXT','null'=>true],
                'configured_at'=>['type'=>'DATETIME','null'=>true],
                'sync'=>['type'=>'TINYINT','default'=>0],
                'outlook'=>['type'=>'TINYINT','default'=>0],
                'notifications'=>['type'=>'TINYINT','default'=>0],
            ]);
            $this->dbforge->add_key('id',true);
            $this->dbforge->create_table('rdv_operations',true,['engine'=>'InnoDB']);
        }
        if (!$this->db->get_where('rdv_operations',['id'=>1])->row_array()) $this->db->insert('rdv_operations',['id'=>1]);
        if (!$this->db->table_exists('move_history')) {
            $this->dbforge->add_field([
                'id'=>['type'=>'BIGINT','unsigned'=>true,'auto_increment'=>true],
                'appointment_id'=>['type'=>'INT'],
                'provider_id'=>['type'=>'INT'],
                'customer_id'=>['type'=>'INT'],
                'timezone'=>['type'=>'VARCHAR','constraint'=>100],
                'old_start'=>['type'=>'DATETIME'],'old_end'=>['type'=>'DATETIME'],
                'new_start'=>['type'=>'DATETIME'],'new_end'=>['type'=>'DATETIME'],
                'changed_at'=>['type'=>'DATETIME'],
                'mail'=>['type'=>'VARCHAR','constraint'=>20],
                'attempt_at'=>['type'=>'DATETIME','null'=>true],
            ]);
            $this->dbforge->add_key('id',true);
            foreach (['appointment_id','customer_id','provider_id'] as $field) $this->dbforge->add_key($field);
            $this->dbforge->create_table('move_history',true,['engine'=>'InnoDB']);
        }
        if (!$this->db->field_exists('move_id','appointment_notification_outbox')) {
            $this->dbforge->add_column('appointment_notification_outbox',[
                'move_id'=>['type'=>'BIGINT','unsigned'=>true,'null'=>true],
            ]);
        }
    }

    public function down(): void
    {
        if ($this->db->count_all('move_history') || $this->db->get_where('rdv_operations',['id'=>1])->row()->profile) {
            throw new RuntimeException('Restore the pre-upgrade backup to preserve settings and history.');
        }
        $this->dbforge->drop_column('appointment_notification_outbox','move_id');
        $this->dbforge->drop_table('move_history',true);
        $this->dbforge->drop_table('rdv_operations',true);
    }
}
