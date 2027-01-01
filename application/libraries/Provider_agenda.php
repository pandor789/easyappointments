<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Provider-local dates. Never project external sources, private blocks or booking keys into the list. */
final class Provider_agenda
{
    private const PAGE = 25;
    private object $app;
    private object $db;

    public function __construct()
    {
        $this->app = get_instance();
        $this->db = $this->app->db;
    }

    private function scope(int $id, string $search): void
    {
        $role = $this->app->customers_model->get_customer_role_id();
        $this->db->from('appointments a')
            ->join('users c','c.id = a.id_users_customer')
            ->join('services s','s.id = a.id_services')
            ->where('a.is_unavailability',0)->where('a.id_users_provider',$id)
            ->where('c.id_roles',$role);
        if ($search !== '') {
            $this->db->group_start()->like('c.first_name',$search)->or_like('c.last_name',$search)
                ->or_like('s.name',$search)->or_like('a.owavi_organisation',$search);
            if (ctype_digit($search)) $this->db->or_where('a.id',(int) $search);
            $this->db->group_end();
        }
    }

    public function page(array $p, string $period, string $search, int $page): array
    {
        if (!in_array($period,['all','past','future'],true) || mb_strlen($search)>100) {
            throw new InvalidArgumentException();
        }
        $id = (int) $p['id'];
        $now = (new DateTimeImmutable('now', new DateTimeZone($p['timezone'])))->format('Y-m-d H:i:s');
        $this->scope($id,$search);
        $total = (int) $this->db->count_all_results();
        $this->scope($id,$search);
        $future = (int) $this->db->where('a.start_datetime >',$now)->count_all_results();
        $counts = ['all'=>$total, 'future'=>$future, 'past'=>$total-$future];
        $pages = max(1,(int) ceil($counts[$period]/self::PAGE));
        $page = max(1,min($page,$pages));
        $this->scope($id,$search);
        if ($period === 'future') $this->db->where('a.start_datetime >',$now);
        if ($period === 'past') $this->db->where('a.start_datetime <=',$now);
        if ($period === 'all') {
            // Show upcoming appointments first, followed by history, newest first.
            $safeNow = $this->db->escape($now);
            $this->db->order_by("CASE WHEN a.start_datetime > $safeNow THEN 0 ELSE 1 END ASC", '', false)
                ->order_by("CASE WHEN a.start_datetime > $safeNow THEN a.start_datetime END ASC", '', false);
        }
        $rows = $this->db->select('a.id, a.start_datetime, a.end_datetime, a.status, a.owavi_organisation, c.first_name, c.last_name, c.email AS delivery_email, s.name AS service')
            ->order_by('a.start_datetime', $period === 'future' ? 'ASC' : 'DESC')->order_by('a.id','ASC')
            ->limit(self::PAGE,($page-1)*self::PAGE)->get()->result_array();
        foreach ($rows as &$row) $row['future'] = $row['start_datetime'] > $now;
        unset($row);
        Appointment_delivery::annotate($rows,$p);
        return compact('counts','rows','page','pages') + ['provider'=>$id, 'timezone'=>$p['timezone']];
    }

    /** Fetch the full editor data only on explicit request and within the selected provider. */
    public function detail(array $p, int $id, bool $edit): array
    {
        $matches = $this->app->appointments_model->get(['id'=>$id, 'id_users_provider'=>(int) $p['id']]);
        if (count($matches) !== 1) throw new InvalidArgumentException();
        $a = $matches[0];
        $user = (int) session('user_id');
        if (!$this->app->permissions->has_customer_access($user,(int) $a['id_users_customer'])) {
            throw new RuntimeException();
        }
        $customer = $this->app->customers_model->find($a['id_users_customer']);
        if ($edit) {
            if (cannot('edit', PRIV_APPOINTMENTS)) throw new RuntimeException();
            authorize_event_write($id,null);
            return ['appointment'=>array_intersect_key($a,array_flip($this->app->allowed_appointment_fields)) +
                ['customer'=>array_intersect_key($customer,array_flip($this->app->allowed_customer_fields))]];
        }
        return ['detail'=>['notes'=>$a['notes'] ?? '', 'location'=>$a['location'] ?? '',
            'email'=>$customer['email'] ?? '', 'phone'=>$customer['phone_number'] ?? '']];
    }
}
