<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Bind each accepted inbound time change to its own outgoing envelope. No event titles, contact details or links. */
final class Move_history
{
    public static function record(array $provider, array $before, array $after): void
    {
        if (!empty($after['is_unavailability']) || empty($after['id_users_customer']) ||
            ($before['start_datetime']===$after['start_datetime'] && $before['end_datetime']===$after['end_datetime'])) return;
        $db = get_instance()->db;
        $id = (int)$after['id'];
        $journal = Caldav_journal::row($provider,$id);
        if (!$journal || $journal['ownership']!=='owned' || $journal['record_kind']!=='appointment') return;
        $mail = self::recipientState((int)$after['id_users_customer']);
        if (!$db->insert('move_history',[
            'appointment_id'=>$id,'provider_id'=>$provider['id'],'customer_id'=>$after['id_users_customer'],
            'timezone'=>$provider['timezone'],'old_start'=>$before['start_datetime'],'old_end'=>$before['end_datetime'],
            'new_start'=>$after['start_datetime'],'new_end'=>$after['end_datetime'],
            'changed_at'=>gmdate('Y-m-d H:i:s'),'mail'=>$mail,
        ])) throw new RuntimeException('Cannot record remote change.');
        $move = (int)$db->insert_id();
        Appointment_notification_outbox::enqueue($after,'save',true,'',$before);
        if (!$db->where(['appointment_id'=>$id,'kind'=>'save','revision'=>Caldav_journal::localHash($after)])
            ->where_in('state',['waiting','verified'])->update('appointment_notification_outbox',['move_id'=>$move]) ||
            $db->affected_rows()!==1) throw new RuntimeException('Cannot associate change notification.');
    }

    public static function recipientState(int $customer): string
    {
        $row = get_instance()->db->select('email')->get_where('users',['id'=>$customer])->row_array();
        if (!filter_var($row['email']??'',FILTER_VALIDATE_EMAIL)) return 'no_address';
        return filter_var(setting('customer_notifications'),FILTER_VALIDATE_BOOLEAN) ? 'waiting' : 'disabled';
    }

    public static function state(int $move, string $state, bool $attempt = false): void
    {
        if (!$move) return;
        $fields=['mail'=>$state];
        if ($attempt) $fields['attempt_at']=gmdate('Y-m-d H:i:s');
        if (!get_instance()->db->where('id',$move)->update('move_history',$fields)) {
            throw new RuntimeException('Cannot update notification history.');
        }
    }
}
