<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Mail_attempt.php';
require_once APPPATH . 'libraries/Rdv_operations.php';

final class Mail_center extends EA_Controller
{
    private array $admin;

    public function __construct()
    {
        parent::__construct();
        $this->output->set_header('Cache-Control: no-store, private');
        if (!session('user_id') || session('role_slug') !== DB_SLUG_ADMIN || cannot('edit', PRIV_SYSTEM_SETTINGS)) {
            show_error('Forbidden',403);
        }
        // Check the actual account again, including on POST after a role change.
        $this->admin = $this->db->select('users.id, users.email')->from('users')
            ->join('roles','roles.id = users.id_roles')->where('roles.slug',DB_SLUG_ADMIN)
            ->where('users.id',(int)session('user_id'))->get()->row_array() ?: [];
        if (!$this->admin) show_error('Forbidden',403);
    }

    private function transport(): array
    {
        $row = Rdv_operations::row();
        $managed = Ynh_mail::managed();
        $identity = ['managed'=>$managed,'identity_sender'=>$managed ? Ynh_mail::visibleSender() : '',
            'envelope'=>$managed ? Ynh_mail::address() : '',
            'identity_reply'=>$managed ? Ynh_mail::reply() : ''];
        try { $profile=Rdv_operations::read($row); $verified=Rdv_operations::verified($row); }
        catch (Throwable $e) { return $identity+['issue'=>$managed?'identity':'locked','smtp'=>false,'security'=>'','auth'=>false,'clearAuth'=>false,'recipient'=>preg_replace('/^(.).*@/u','$1…@',(string)$this->admin['email']),
            'sender'=>'','reply'=>'','name'=>'','host'=>'','port'=>0,'configured'=>false,'local'=>true]; }
        $get = static fn($key)=>$profile[$key] ?? config($key);
        $host = trim((string)$get('smtp_host'));
        $port = (int)$get('smtp_port');
        $security = strtolower((string)$get('smtp_crypto'));
        $auth = (bool)$get('smtp_auth');
        $sender = $get('from_address') ?: setting('company_email');
        $reply = $get('reply_to') ?: setting('company_email');
        $validHost = preg_match('/^[a-z0-9._:\[\]-]+$/iD',$host) && !str_ends_with(strtolower(rtrim($host,'.')),'.invalid');
        $issue = match (true) {
            $get('protocol') !== 'smtp' => 'protocol',
            !$validHost || $port < 1 || $port > 65535 => 'host',
            !in_array($security,['','ssl','tls'],true) => 'security',
            $auth && (!$get('smtp_user') || (($profile['relay']??'')!=='yunohost' && !$get('smtp_pass'))) => 'auth',
            !filter_var($sender,FILTER_VALIDATE_EMAIL) || !filter_var($reply,FILTER_VALIDATE_EMAIL) => 'sender',
            !filter_var($this->admin['email'],FILTER_VALIDATE_EMAIL) => 'account',
            default => '',
        };
        return $identity+['configured'=>$verified,'local'=>!$validHost || in_array($host,['127.0.0.1','localhost','[::1]'],true),
            'sender'=>$profile['from_address']??'','reply'=>$profile['reply_to']??'','name'=>$profile['from_name']??'','host'=>$validHost ? $host : '—', 'port'=>$port, 'auth'=>$auth,
            'clearAuth'=>$auth && $security==='' && !in_array(strtolower($host),['127.0.0.1','localhost','[::1]'],true),
            'security'=>['tls'=>'STARTTLS','ssl'=>'SMTPS'][$security] ?? '',
            'smtp'=>$get('protocol') === 'smtp', 'issue'=>$issue,
            'recipient'=>filter_var($this->admin['email'], FILTER_VALIDATE_EMAIL) ? preg_replace('/^(.).*@/u','$1…@',(string)$this->admin['email']) : '—'];
    }

    public function index(): void
    {
        method('get');
        $this->load->library('accounts');
        $counts = $this->db->select('state, COUNT(*) AS quantity',false)
            ->group_by('state')->get('appointment_notification_outbox')->result_array();
        $pending = $this->db->select('appointment_id, kind, state, updated_at')
            ->where_in('state',['waiting','sending','verified','uncertain'])
            ->order_by('updated_at','ASC')->limit(30)->get('appointment_notification_outbox')->result_array();
        $filter = max(0,(int)request('appointment',0));
        if ($filter>0) $this->db->where('appointment_id',$filter);
        $attempts = $this->db->where('created_at >=',gmdate('Y-m-d H:i:s',time()-30*86400))
            ->order_by('id','DESC')->limit(100)->get('mail_attempts')->result_array();
        $stamp = FCPATH.'storage/cache/rdv-mail-worker.stamp';
        $last = is_file($stamp) ? filemtime($stamp) : 0;
        html_vars(['page_title'=>config('language') === 'french' ? 'Messagerie et notifications' : 'Mail and notifications',
            'active_menu'=>PRIV_SYSTEM_SETTINGS,
            'user_display_name'=>$this->accounts->get_user_display_name(session('user_id')),
            'mail_info'=>['cleared'=>$this->session->flashdata('journal_count'),'purgeToken'=>$this->purgeToken($filter,(int)($attempts[0]['id']??0)),'reminders'=>!empty(Rdv_operations::row()['reminders']),'transport'=>$this->transport(), 'workers'=>Rdv_operations::status(Rdv_operations::row()), 'attempts'=>$attempts,'pending'=>$pending,
                'counts'=>array_column($counts,'quantity','state'),'filter'=>$filter,
                'result'=>$this->session->flashdata('rdv_probe'),
                'last'=>$last, 'enabled'=>filter_var(setting('customer_notifications'),FILTER_VALIDATE_BOOLEAN)]]);
        $this->load->view('pages/mail_center');
    }

    public function visuals(): void
    {
        method('get');
        require_once APPPATH.'libraries/Letter_gallery.php';
        $this->load->library('accounts');
        html_vars(['page_title'=>config('language')==='french'?'Visuels des Courriels de RDV':'Appointment email previews',
            'active_menu'=>PRIV_SYSTEM_SETTINGS,
            'user_display_name'=>$this->accounts->get_user_display_name(session('user_id')),
            'samples'=>Letter_gallery::examples(config('language'),(string)setting('company_name'),(bool)filter_var(setting('company_link'),FILTER_VALIDATE_URL))]);
        $this->load->view('pages/letter_gallery');
    }

    /** Bind confirmation to the visible scope and high water mark. Never clear later messages. */
    private function purgeToken(int $appointment,int $last): string
    {
        return hash_hmac('sha256','clear-attempts:'.session_id().':'.$this->admin['id'].':'.$appointment.':'.$last,Config::DB_PASSWORD);
    }

    public function clear_history(): void
    {
        if ($this->input->method()!=='post') { show_error('Method not allowed',405); return; }
        $last=(int)$this->input->post('last');
        $filter=(int)$this->input->post('appointment');
        if ($last<1 || $filter<0 || $this->input->post('confirm')!=='clear' ||
            !hash_equals($this->purgeToken($filter,$last),(string)$this->input->post('token'))) {
            show_error('Invalid confirmation',400); return;
        }
        $db=$this->db;
        if ($filter) $db->where('appointment_id',$filter);
        // Keep active SMTP attempts and short-lived throttles. The outbox and cancellation
        // history own delivery claims independently and are never modified here.
        $ok=$db->where('id <=',$last)->where('state !=','started')
            ->group_start()->where_not_in('kind',['test','resend'])
            ->or_where('created_at <=',gmdate('Y-m-d H:i:s',time()-60))->group_end()
            ->delete('mail_attempts');
        if (!$ok) { show_error('Could not clear journal',500); return; }
        $this->session->set_flashdata('journal_count',$db->affected_rows());
        redirect('mail_center'.($filter?'?appointment='.$filter:'').'#mail-history','location',303);
    }

    public function configure(): void
    {
        if ($this->input->method() !== 'post') { show_error('Method not allowed',405); return; }
        $input = $this->input->post(null,false);
        $action = $input['action']??'';
        if (!in_array($action,['activate','workers'],true)) { show_error('Invalid request',400); return; }
        $result = 'invalid';
        try {
            $switches = Rdv_operations::switches($input);
            if ($action==='workers') {
                if ($switches['notifications'] && empty(Rdv_operations::row()['notifications']) && !$this->transport()['configured']) throw new DomainException('unconfigured');
                if (isset($input['reminder_form'])) $switches['reminders']=(int)(($input['reminders']??'')==='1');
                Rdv_operations::write($switches);
                $result = 'workers';
            } else {
                if (($input['confirm']??'')!=='self') { show_error('Confirmation required',400); return; }
                $profile = Rdv_operations::candidate($input);
                $sealed = Rdv_operations::seal($profile);
                $id = Mail_attempt::reserveProbe((int)$this->admin['id']);
                $result = 'limited';
                if ($id!==null) {
                    $result = 'probe_failed';
                    $this->load->library('email_messages');
                    Mail_attempt::finish($id,fn()=>$this->email_messages->send_admin_probe($this->admin['email'],$id,$profile));
                    $result = 'save_failed';
                    if (!$this->db->trans_begin()) throw new RuntimeException('Cannot start settings transaction.');
                    try {
                        $identityOnly = ($input['scope']??'')==='identity';
                        Rdv_operations::write(['profile'=>$sealed,'configured_at'=>gmdate('Y-m-d H:i:s')]+
                            ($identityOnly ? [] : $switches));
                        if (!$identityOnly) setting(['customer_notifications'=>($input['customers']??'')==='1'?'1':'0']);
                        if (!$this->db->trans_status() || !$this->db->trans_commit()) throw new RuntimeException('Cannot save settings.');
                    } catch (Throwable $e) { $this->db->trans_rollback(); throw $e; }
                    $result = $identityOnly ? 'identity_saved' : 'activated';
                }
            }
        } catch (DomainException $e) {
            $result = in_array($e->getMessage(),['sender','sender_domain','relay','unconfigured'],true)?$e->getMessage():'invalid';
        } catch (Throwable $e) {
            // Do not expose SMTP replies, form inputs or secret material.
        }
        $this->session->set_flashdata('rdv_probe',$result);
        redirect('mail_center','location',303);
    }

    public function probe(): void
    {
        if ($this->input->method() !== 'post') show_error('Method not allowed',405);
        $confirm = $this->input->post('confirm');
        $external = $confirm==='external';
        $recipient = $external ? $this->input->post('test_recipient',false) : $this->admin['email'];
        if (!in_array($confirm,['self','external'],true) || $this->transport()['issue'] !== '' ||
            !is_string($recipient) || strlen($recipient)>254 || preg_match('/[\x00-\x1F\x7F]/',$recipient) ||
            !filter_var($recipient,FILTER_VALIDATE_EMAIL)) {
            show_error('SMTP test unavailable',400);
            return;
        }
        $id = Mail_attempt::reserveProbe((int)$this->admin['id'],$external);
        $result = 'limited';
        if ($id !== null) {
            try {
                Mail_attempt::finish($id,function () use ($id,$recipient) {
                    $this->load->library('email_messages');
                    $this->email_messages->send_admin_probe($recipient,$id);
                });
                $result = 'accepted';
            } catch (Throwable $e) {
                // Do not leak credentials, transport responses or contact data.
                $result = 'uncertain';
            }
        }
        $this->session->set_flashdata('rdv_probe',$result);
        redirect('mail_center','location',303);
    }
}
