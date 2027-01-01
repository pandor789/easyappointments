<?php defined('BASEPATH') or exit('No direct script access allowed');

class Migration_Add_owavi_booking_fields extends EA_Migration
{
    public function up(): void
    {
        foreach ([
            'owavi_local_restore' => ['type' => 'TINYINT', 'default' => 0, 'null' => false],
            'owavi_organisation' => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
        ] as $name => $definition) {
            if (!$this->db->field_exists($name, 'appointments')) {
                $this->dbforge->add_column('appointments', [$name => $definition]);
            }
        }
    }

    public function down(): void
    {
        if ($this->db->where('owavi_local_restore', 1)->or_where('owavi_organisation IS NOT NULL', null, false)
            ->count_all_results('appointments')) {
            throw new RuntimeException('OWAVI appointment data exists. Restore the earlier backup to downgrade.');
        }
        foreach (['owavi_local_restore', 'owavi_organisation'] as $name) {
            $this->dbforge->drop_column('appointments', $name);
        }
    }
}
