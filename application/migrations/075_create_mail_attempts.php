<?php defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Create_mail_attempts extends EA_Migration
{
    public function up(): void
    {
        if ($this->db->table_exists('mail_attempts')) return;
        $this->dbforge->add_field([
            'id' => ['type'=>'BIGINT','unsigned'=>true,'auto_increment'=>true],
            'appointment_id' => ['type'=>'INT','null'=>true],
            'staff_id' => ['type'=>'INT','null'=>true],
            'audience' => ['type'=>'VARCHAR','constraint'=>12],
            'kind' => ['type'=>'VARCHAR','constraint'=>12],
            'state' => ['type'=>'VARCHAR','constraint'=>12],
            'created_at' => ['type'=>'DATETIME'],
        ]);
        $this->dbforge->add_key('id',true);
        $this->dbforge->add_key('created_at');
        $this->dbforge->add_key(['appointment_id','id']);
        $this->dbforge->add_key(['kind','staff_id','created_at']);
        $this->dbforge->create_table('mail_attempts',true,['engine'=>'InnoDB']);
    }

    public function down(): void
    {
        if ($this->db->count_all('mail_attempts')) {
            throw new RuntimeException('Restore the pre-upgrade backup to preserve notification history.');
        }
        $this->dbforge->drop_table('mail_attempts', true);
    }
}
