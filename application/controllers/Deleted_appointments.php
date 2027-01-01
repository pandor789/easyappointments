<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Cancellation_history.php';

final class Deleted_appointments extends EA_Controller
{
    private const PAGE = 25;

    public function __construct()
    {
        parent::__construct();
        if (!session('user_id') || session('role_slug') !== DB_SLUG_ADMIN ||
            cannot('view',PRIV_APPOINTMENTS) || cannot('view',PRIV_CUSTOMERS)) show_error('Forbidden',403);
        $this->output->set_header('Cache-Control: no-store, private');
        $this->load->model(['customers_model','providers_model','appointments_model','services_model']);
        $this->load->library('accounts');
    }

    private function describe(array $row): array
    {
        $id = (int)$row['appointment_id'];
        $key = ['appointment_id'=>$id];
        $db = $this->db;
        $job = $db->get_where('appointment_notification_outbox',$key+['kind'=>'delete'])->row_array();
        $attempt = $db->order_by('id','DESC')->get_where('mail_attempts',$key+['kind'=>'delete','audience'=>'customer'],1)->row_array();
        $mail = $attempt['state'] ?? $row['mail'];
        if (in_array($mail,['waiting','unknown'],true)) $mail = $job['state'] ?? 'unknown';
        $data = $row['snapshot'] ? json_decode($row['snapshot'],true,16,JSON_THROW_ON_ERROR) : [];
        $name = function ($id,$role) use ($db) {
            $user = $db->select('first_name,last_name')->get_where('users',['id'=>$id,'id_roles'=>$role])->row_array();
            return $user ? trim($user['first_name'].' '.$user['last_name']) : '—';
        };
        $service = $db->select('name,duration')->get_where('services',['id'=>$data['id_services'] ?? 0])->row_array();
        return $key + [
            'provider'=>$name($row['provider_id'],$this->providers_model->get_provider_role_id()),
            'customer'=>$name($row['customer_id'],$this->customers_model->get_customer_role_id()),
            'origin'=>$row['origin'],'at'=>$row['cancelled_at'],'service'=>$service,'details'=>$data,
            'mail'=>$mail,'attempt'=>$attempt['created_at'] ?? $row['attempt_at'],'restored'=>$row['restored_id'],
            'revision'=>Cancellation_history::revision($row),
            'can_notify'=>!$attempt && !$job && $service && can('edit',PRIV_APPOINTMENTS) && $this->recipient($row,$data)!==null,
            'can_restore'=>$data && $service && !$row['restored_id'] && can('add',PRIV_APPOINTMENTS) && can('edit',PRIV_APPOINTMENTS),
        ];
    }

    /** Offer one explicit customer message after a missing address or disabled notifications. */
    private function recipient(array $row, array $data): ?array
    {
        if (!$data || !$row['customer_id'] || $row['restored_id'] ||
            !in_array($row['mail'],['no_address','disabled'],true) ||
            !filter_var(setting('customer_notifications'),FILTER_VALIDATE_BOOLEAN) ||
            new DateTimeImmutable($data['start_datetime'],new DateTimeZone($data['timezone'])) <= new DateTimeImmutable()) return null;
        $customer = $this->customers_model->find((int)$row['customer_id']);
        return filter_var($customer['email']??'',FILTER_VALIDATE_EMAIL) ? $customer : null;
    }

    private function claimNotification(array $row): array
    {
        $key = ['appointment_id'=>$row['appointment_id'],'kind'=>'delete'];
        $data = json_decode($row['snapshot']??'[]',true,16,JSON_THROW_ON_ERROR);
        $customer = $this->recipient($row,$data);
        $provider = $this->providers_model->find((int)$row['provider_id']);
        if (!$customer || $provider['timezone']!==$data['timezone'] ||
            $this->db->get_where('appointment_notification_outbox',$key)->row_array() ||
            $this->db->get_where('mail_attempts',$key+['audience'=>'customer'])->row_array()) throw new DomainException('stale');
        $data += ['id'=>$row['appointment_id'],'id_users_provider'=>$row['provider_id'],'id_users_customer'=>$row['customer_id'],
            'is_unavailability'=>0,'meeting_link'=>null];
        $this->db->where('appointment_id',$row['appointment_id'])->update('cancellation_history',['mail'=>'started']);
        return [$data,$this->services_model->find((int)$data['id_services']),$provider,$customer];
    }

    public function index(): void
    {
        method('get');
        $moves = $this->input->get('tab')==='moves';
        $table = $moves ? 'move_history' : 'cancellation_history';
        $total = (int)$this->db->count_all($table);
        $pages = max(1,(int)ceil($total/self::PAGE));
        $page = min($pages,max(1,(int)$this->input->get('page')));
        if ($moves) {
            $records = $this->db->select('m.*, c.first_name, c.last_name, p.first_name AS pf, p.last_name AS pl, q.state AS queue_state')
                ->from('move_history m')->join('users c','c.id=m.customer_id','left')->join('users p','p.id=m.provider_id','left')
                ->join('appointment_notification_outbox q','q.move_id=m.id AND q.appointment_id=m.appointment_id','left')
                ->order_by('m.id','DESC')->limit(self::PAGE,($page-1)*self::PAGE)->get()->result_array();
            foreach ($records as &$move) {
                if (in_array($move['mail'],['waiting','sending'],true)) {
                    $move['mail'] = match($move['queue_state']) {
                        'waiting','verified','superseded','sending' => $move['queue_state'],
                        null => 'superseded', default => 'uncertain',
                    };
                }
            }
            unset($move);
        } else {
            $rows = $this->db->order_by('cancelled_at','DESC')->order_by('appointment_id','DESC')
                ->get('cancellation_history',self::PAGE,($page-1)*self::PAGE)->result_array();
            $records = array_map(fn($row)=>$this->describe($row),$rows);
        }
        html_vars(['page_title'=>config('language')==='french'?'Historique des rendez-vous':'Appointment history',
            'active_menu'=>PRIV_APPOINTMENTS,'history'=>compact('records','page','pages','total','moves'),
            'user_display_name'=>$this->accounts->get_user_display_name(session('user_id'))]);
        $this->load->view('pages/deleted_appointments');
    }

    /** Never accept a provider, customer, UID, original token or raw snapshot from the client. */
    public function apply(): void
    {
        if ($this->input->method() !== 'post') { json_response(['success'=>false],405); return; }
        $action = $this->input->post('action');
        $id = (int)$this->input->post('appointment_id');
        if (!in_array($action,['restore','purge','notify'],true) || $id<1 ||
            $this->input->post('confirm') !== $action.'-'.$id) { json_response(['success'=>false],400); return; }
        if (($action==='notify' && cannot('edit',PRIV_APPOINTMENTS)) ||
            ($action==='purge' && cannot('delete',PRIV_APPOINTMENTS)) ||
            ($action==='restore' && (cannot('add',PRIV_APPOINTMENTS) || cannot('edit',PRIV_APPOINTMENTS)))) {
            json_response(['success'=>false],403); return;
        }
        try {
            Caldav_journal::lock();
            try {
                if (!$this->db->trans_begin()) throw new RuntimeException('Transaction unavailable.');
                try {
                    $row = $this->db->query('SELECT * FROM '.$this->db->dbprefix('cancellation_history').
                        ' WHERE appointment_id=? FOR UPDATE',[$id])->row_array();
                    if (!$row || !can_manage_provider((int)$row['provider_id'])) throw new DomainException('stale');
                    $restored = null;
                    if ($action==='purge') {
                        // A pending, uncertain or failed email is not a veto on erasing this history.
                        Cancellation_history::purge($row);
                    } else {
                        $this->db->query('SELECT id FROM '.$this->db->dbprefix('users').' WHERE id=? FOR UPDATE',[$row['customer_id']]);
                        if (!hash_equals(Cancellation_history::revision($row),(string)$this->input->post('revision'))) {
                            throw new DomainException('stale');
                        }
                        if ($action==='notify') $delivery = $this->claimNotification($row);
                        else $restored = Cancellation_history::restore($row,(string)$this->input->post('when'),(string)$this->input->post('notes'));
                    }
                    if (!$this->db->trans_status() || !$this->db->trans_commit()) throw new RuntimeException('Commit failed.');
                } catch (Throwable $e) { $this->db->trans_rollback(); throw $e; }
                if ($action==='notify') {
                    // A committed claim prevents a second submission even if transport is interrupted.
                    $this->load->library('notifications');
                    if (!$this->notifications->notifyCancellation(...$delivery)) {
                        $this->db->where('appointment_id',$id)->update('cancellation_history',['mail'=>'uncertain']);
                        throw new RuntimeException('Handoff not confirmed.');
                    }
                }
            } finally { Caldav_journal::unlock(); }
            json_response(['success'=>true,'restored'=>$restored]);
        } catch (Throwable $e) {
            $reason = $e instanceof DomainException && in_array($e->getMessage(),['source','slot','stale'],true) ?
                $e->getMessage() : 'unavailable';
            json_response(['success'=>false,'reason'=>$reason],409);
        }
    }
}
