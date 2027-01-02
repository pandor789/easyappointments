<?php defined('BASEPATH') or exit('No direct script access allowed');

/** The outbox lock serializes calendar edits, confirmations, manual resends and reminders. */
final class Appointment_reminder
{
    private const TABLE='appointment_notification_outbox';
    private const ADVANCE=86400;
    private const GRACE=3600;

    private static function slot(array $a,string $timezone): array
    {
        $zone=new DateTimeZone($timezone);
        return [(new DateTimeImmutable($a['start_datetime'],$zone))->getTimestamp(),
                (new DateTimeImmutable($a['end_datetime'],$zone))->getTimestamp()];
    }

    private static function identity(array $a): string
    {
        return hash_hmac('sha256','booking:'.$a['id'].':'.$a['id_users_customer'].':'.$a['id_users_provider'],Config::DB_PASSWORD);
    }

    private static function recipient(array $a,string $email): string
    {
        return hash_hmac('sha256','reminder:'.self::identity($a).':'.$email,Config::DB_PASSWORD);
    }

    /** Keep the last time actually announced to each side through successive edits.
     * For the first edit after the upgrade, use the transaction's previous local row. */
    public static function memory(array $a,?array $before,?array $job): ?string
    {
        $key=self::identity($a);
        $stored=json_decode($job['slot_memory']??'null',true);
        if (($stored['key']??null)===$key) return $job['slot_memory'];
        if (!$before || self::identity($before)!==$key || !empty($before['is_unavailability'])) return null;
        $zone=get_instance()->db->select('timezone')->get_where('users',['id'=>$before['id_users_provider']])->row()->timezone??'';
        if (!$zone) return null;
        return json_encode(['key'=>$key,'original'=>self::slot($before,$zone)],JSON_THROW_ON_ERROR);
    }

    public static function previous(array $job,array $a): array
    {
        $slots=json_decode($job['slot_memory']??'null',true);
        return $slots && ($slots['key']??'')===self::identity($a) ? $slots : [];
    }

    /** Called only after a successful handoff. No address or message retained. */
    public static function accepted(array $a,array $provider,array $customer,string $role): void
    {
        try {
            $db=get_instance()->db;
            $where=['appointment_id'=>$a['id'],'kind'=>'save'];
            $job=$db->get_where(self::TABLE,$where)->row_array();
            if (!$job) return;
            $times=self::slot($a,$provider['timezone']);
            $slots=self::previous($job,$a) ?: ['key'=>self::identity($a)];
            $slots[$role]=$times;
            $changes=['slot_memory'=>json_encode($slots,JSON_THROW_ON_ERROR)];
            if ($role==='customer' && $job['revision']===Caldav_journal::localHash($a)) {
                $due=$times[0]-self::ADVANCE;
                $eligible=$due>time() && gmdate('Y-m-d H:i:s',$times[0])!==$job['reminded_for'];
                $changes['reminder_checked']=null;
                $changes['reminder_at']=$eligible?gmdate('Y-m-d H:i:s',$due):null;
                $changes['reminder_key']=$eligible?self::recipient($a,$customer['email']):null;
            }
            if (!$db->update(self::TABLE,$changes,$where+['revision'=>$job['revision']])) throw new RuntimeException();
        } catch (Throwable $e) {
            // A scheduling fault must never turn a delivered confirmation into a retry.
            log_message('error','Could not save appointment timing for '.(int)$a['id'].' '.get_class($e));
        }
    }

    /** Called by the existing queue worker. Recheck DAV without writing to it.
     * The optional clock is for isolated integration tests only. */
    public static function process(?int $clock=null): void
    {
        $now=$clock??time();
        $ci=get_instance();
        $db=$ci->db;
        $ops=Rdv_operations::row();
        if (empty($ops['notifications']) || empty($ops['reminders']) || empty($ops['profile'])
            || !filter_var(setting('customer_notifications'),FILTER_VALIDATE_BOOLEAN)) return;
        $ci->load->model(['customers_model','providers_model','services_model']);
        $ci->load->library('email_messages');
        Caldav_journal::lock();
        try {
            $empty=['reminder_at'=>null,'reminder_key'=>null];
            $db->where('reminder_at <',gmdate('Y-m-d H:i:s',$now-self::GRACE))->update(self::TABLE,$empty);
            $jobs=$db->where(['kind'=>'save','state'=>'sent'])->where('reminder_at <=',gmdate('Y-m-d H:i:s',$now))
                ->order_by('reminder_checked','ASC')->order_by('reminder_at','ASC')->limit(10)->get(self::TABLE)->result_array();
            foreach ($jobs as $job) {
                $id=(int)$job['appointment_id'];
                $key=['appointment_id'=>$id,'kind'=>'save','state'=>'sent','revision'=>$job['revision'],'reminder_at'=>$job['reminder_at']];
                try {
                    // A temporarily unreachable calendar must not monopolize every batch.
                    $db->update(self::TABLE,['reminder_checked'=>gmdate('Y-m-d H:i:s',$now)],$key);
                    $a=$db->get_where('appointments',['id'=>$id,'is_unavailability'=>0])->row_array();
                    if (!$a || empty($a['hash']) || empty($a['id_users_customer']) || empty($a['id_services']) ||
                        $a['id_users_provider']!=$job['provider_id'] || Caldav_journal::localHash($a)!==$job['revision'] ||
                        in_array(strtolower(trim((string)($a['status']??''))),['cancelled','canceled','annulé','annulée','declined'],true)) {
                        $db->update(self::TABLE,$empty,$key);
                        continue;
                    }
                    $p=$ci->providers_model->find((int)$a['id_users_provider']);
                    $c=$ci->customers_model->find((int)$a['id_users_customer']);
                    $start=self::slot($a,$p['timezone'])[0];
                    $utc=gmdate('Y-m-d H:i:s',$start);
                    if ($start-self::ADVANCE!==strtotime($job['reminder_at'].' UTC') || $utc===$job['reminded_for'] ||
                        (int)$c['id_roles']!==(int)$ci->customers_model->get_customer_role_id() ||
                        !filter_var($c['email']??'',FILTER_VALIDATE_EMAIL) ||
                        !hash_equals((string)$job['reminder_key'],self::recipient($a,$c['email']))) {
                        $db->update(self::TABLE,$empty,$key);
                        Mail_attempt::skipped($id,'reminder','customer',null,'stale');
                        continue;
                    }
                    if (!Appointment_notification_outbox::verified($job,$a,$p)) continue;
                    $s=$ci->services_model->find((int)$a['id_services']);
                    $settings=Appointment_notification_outbox::companySettings();
                    $link=trusted_site_url('booking/reschedule/'.$a['hash']);
                    // Consume before SMTP. A dropped connection is uncertain and never auto-replayed.
                    if (!$db->update(self::TABLE,$empty+['reminded_for'=>$utc],$key) || $db->affected_rows()!==1) continue;
                    Mail_attempt::deliver($id,'reminder','customer',null,fn()=>
                        $ci->email_messages->send_reminder($a,$p,$s,$c,$settings,$link));
                } catch (Throwable $e) {
                    log_message('error','Reminder deferred or unconfirmed for '.$id.' '.get_class($e));
                }
            }
        } finally {
            Caldav_journal::unlock();
        }
    }
}
