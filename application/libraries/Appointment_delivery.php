<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__.'/Rdv_operations.php';
require_once __DIR__.'/Mail_attempt.php';

/** Read current delivery state without publishing contact details in the agenda list. */
final class Appointment_delivery
{
    private const ROLES = ['customer','provider'];

    private static function recipientKey(string $email): string
    {
        return hash_hmac('sha256','rdv-envelope:'.$email,Config::DB_PASSWORD);
    }

    /** A save job has no cancellation snapshot. Use it for per-recipient manual claims
     * only, reset by persist() whenever the appointment revision or kind changes. */
    public static function claims(array $job, array $customer, array $provider): array
    {
        if (($job['kind']??'')!=='save' || empty($job['snapshot'])) return [];
        $entries=json_decode($job['snapshot'],true,8,JSON_THROW_ON_ERROR)['manual']??[];
        $result=[];
        foreach (['customer'=>$customer,'provider'=>$provider] as $role=>$person) {
            if (isset($entries[$role]) && hash_equals($entries[$role]['key'],self::recipientKey($person['email']??''))) {
                $result[$role]=$entries[$role]['state'];
            }
        }
        return $result;
    }

    private static function claim(array &$job, string $role, string $email, string $state): void
    {
        $manual=$job['snapshot'] ? (json_decode($job['snapshot'],true,8,JSON_THROW_ON_ERROR)['manual']??[]) : [];
        $manual[$role]=['key'=>self::recipientKey($email),'state'=>$state];
        $value=json_encode(['manual'=>$manual],JSON_THROW_ON_ERROR);
        $db=get_instance()->db;
        if (!$db->where_in('state',['waiting','verified'])->update('appointment_notification_outbox',
            ['snapshot'=>$value],['appointment_id'=>$job['appointment_id'],'kind'=>'save','revision'=>$job['revision']])
            || $db->affected_rows()!==1) throw new RuntimeException('Reservation changed.');
        $job['snapshot']=$value;
    }

    public static function annotate(array &$rows, array $provider): void
    {
        if (!$rows) return;
        $db=get_instance()->db;
        $ids=array_column($rows,'id');
        $jobs=array_column($db->where_in('appointment_id',$ids)->get('appointment_notification_outbox')->result_array(),null,'appointment_id');
        $latest=[];
        $attempts=$db->select('id,appointment_id,audience,state,kind,created_at')->where_in('appointment_id',$ids)
            ->where_in('audience', self::ROLES)->where_in('kind',['create','update','resend'])
            ->order_by('id','DESC')->get('mail_attempts')->result_array();
        foreach ($attempts as $a) $latest[$a['appointment_id']][$a['audience']]??=$a;
        $ops=Rdv_operations::row();
        $paused=empty($ops['notifications']);
        $customerOn=filter_var(setting('customer_notifications'),FILTER_VALIDATE_BOOLEAN);
        $providerOn=filter_var($provider['settings']['notifications']??false,FILTER_VALIDATE_BOOLEAN);
        foreach ($rows as &$row) {
            $id=$row['id'];
            $job=$jobs[$id]??[];
            $claims=self::claims($job,['email'=>$row['delivery_email']??''],$provider);
            $pending=in_array($job['state']??'',['waiting','verified','sending'],true);
            foreach (self::ROLES as $role) {
                $last=$latest[$id][$role]??null;
                $person=$role==='customer' ? $row['delivery_email']??'' : $provider['email']??'';
                $enabled=$role==='customer' ? $customerOn : $providerOn;
                $eligible=!filter_var($person,FILTER_VALIDATE_EMAIL) ? 'no_address' : (!$enabled?'disabled':'ready');
                $state=$last['state']??'none';
                if ($pending) {
                    $state=$claims[$role]??($eligible!=='ready'?$eligible:
                        ($job['state']==='sending'?'sending':($paused?'paused':(empty($ops['profile'])?'profile':$job['state']))));
                } elseif (!$last && $eligible!=='ready') {
                    $state=$eligible;
                } elseif (!$last && in_array($job['state']??'',['uncertain','superseded'],true)) {
                    $state=$job['state'];
                }
                $row['delivery'][$role]=['state'=>$state,'eligibility'=>$eligible,
                    'last'=>$last['created_at']??null,'kind'=>$last['kind']??null,'previous'=>$last['state']??null];
            }
            unset($row['delivery_email']);
        }
    }

    /** Caller holds the same advisory lock as the scheduled sender and CalDAV. */
    public static function handle(int $id, array $input): array
    {
        $ci=get_instance();
        $db=$ci->db;
        $row=$db->get_where('appointments',['id'=>$id,'is_unavailability'=>0])->row_array();
        $user=(int)session('user_id');
        if (!$row || !$row['id_users_customer'] || !$row['id_services'] || empty($row['hash']) ||
            !can_manage_provider((int)$row['id_users_provider']) ||
            !$ci->permissions->has_customer_access($user,(int)$row['id_users_customer'])) {
            throw new DomainException('access');
        }
        $p=$ci->providers_model->find((int)$row['id_users_provider']);
        $c=$ci->customers_model->find((int)$row['id_users_customer']);
        if ((int)$c['id_roles']!==(int)$ci->customers_model->get_customer_role_id() ||
            (int)$p['id_roles']!==(int)$ci->providers_model->get_provider_role_id()) throw new DomainException('access');
        $service=$ci->services_model->find((int)$row['id_services']);
        $job=$db->get_where('appointment_notification_outbox',['appointment_id'=>$id])->row_array()?:[];
        $revision=Caldav_journal::localHash($row);
        $active=($job['kind']??'')==='save' && ($job['revision']??'')===$revision;
        $pending=$active && in_array($job['state'],['waiting','verified'],true);
        $block='';
        if ($row['start_datetime'] <= (new DateTimeImmutable('now',new DateTimeZone($p['timezone'])))->format('Y-m-d H:i:s')) $block='past';
        if (in_array($job['state']??'',['sending'],true) || ($job['kind']??'')==='delete') $block='busy';
        if ($db->where('appointment_id',$id)->where_in('state',['conflict'])->count_all_results('caldav_journal')) $block='conflict';
        if (!empty($row['id_caldav_calendar'])) {
            $record=Caldav_journal::row($p,$id);
            if (!$record || $record['ownership']!=='owned' || $record['record_kind']!=='appointment' ||
                $record['uid']!==$row['id_caldav_calendar'] || in_array($record['state'],['deleted','held'],true)) $block='conflict';
        }
        $list=[['id'=>$id,'delivery_email'=>$c['email']??'']];
        self::annotate($list,$p);
        $targets=$list[0]['delivery'];
        foreach (['customer'=>$c,'provider'=>$p] as $role=>$person) {
            $targets[$role]['email']=$person['email']??'';
            if ($targets[$role]['kind']==='resend' && strtotime($targets[$role]['last'].' UTC')>time()-60) {
                $targets[$role]['eligibility']='recent';
            }
        }
        $latest=(int)$db->select_max('id')->get_where('mail_attempts',['appointment_id'=>$id])->row()->id;
        $token=hash_hmac('sha256',json_encode(['resend-v1',$user,session_id(),$id,$row['hash'],$revision,
            $latest,$targets,$block,$p['timezone'],$c['timezone'],$service['name']],JSON_THROW_ON_ERROR),Config::DB_PASSWORD);
        if (($input['action']??'')==='preview') {
            return ['token'=>$token,'targets'=>$targets,'block'=>$block,'pending'=>$pending,
                'start'=>$row['start_datetime'],'end'=>$row['end_datetime'],'timezone'=>$p['timezone'],'service'=>$service['name']];
        }
        if (($input['action']??'')!=='send' || !is_string($input['token']??null) ||
            !hash_equals($token,$input['token'])) throw new DomainException('stale');
        if ($block) throw new DomainException($block);
        $selected=match ($input['audience']??'') {
            'customer'=>['customer'],'provider'=>['provider'],'both'=>self::ROLES, default=>throw new DomainException('invalid')
        };
        foreach ($selected as $role) {
            if ($targets[$role]['eligibility']!=='ready') throw new DomainException('invalid');
        }
        $settings=Appointment_notification_outbox::companySettings();
        $settings['previous_slots']=Appointment_reminder::previous($job,$row);
        $result=[];
        foreach ($selected as $role) {
            $email=$targets[$role]['email'];
            $move=$active && $role==='customer' ? (int)($job['move_id']??0) : 0;
            if ($pending) self::claim($job,$role,$email,'started');
            $ok=$ci->notifications->send_appointment_saved_now($row,$service,$p,$c,$settings,!empty($settings['previous_slots']) && (!$active || ($pending && $job['manage_mode'])),$move,$role);
            $result[$role]=$ok?'accepted':'uncertain';
            if ($pending) self::claim($job,$role,$email,$result[$role]);
        }
        return ['result'=>$result];
    }
}
