<?php defined('BASEPATH') or exit('No direct script access allowed');

/** One row per envelope, independent of the appointment-level notification state.
 * No contact details, message, cancellation reason, SMTP errors or hashed addresses.
 * An interrupted handoff is never interpreted as a safe retry. */
final class Mail_attempt
{
    public static function begin(?int $appointment, string $kind, string $audience, ?int $staff): int
    {
        $db = get_instance()->db;
        if (!$db->insert('mail_attempts', [
            'appointment_id'=>$appointment, 'kind'=>$kind, 'audience'=>$audience,
            'staff_id'=>$audience === 'customer' ? null : $staff,
            'state'=>'started', 'created_at'=>gmdate('Y-m-d H:i:s'),
        ])) throw new RuntimeException('Cannot record delivery attempt.');
        return (int)$db->insert_id();
    }

    /** A skipped recipient is not a successful SMTP handoff. */
    public static function skipped(int $id,string $kind,string $role,?int $staff,string $state): void
    {
        if (!get_instance()->db->insert('mail_attempts',['appointment_id'=>$id,'kind'=>$kind,
            'audience'=>$role,'staff_id'=>$staff,'state'=>$state,'created_at'=>gmdate('Y-m-d H:i:s')])) {
            throw new RuntimeException('Cannot record skipped notification.');
        }
    }

    public static function finish(int $id, callable $send): void
    {
        $ok = false;
        try {
            $send();
            $ok = true;
        } finally {
            $db = get_instance()->db;
            if (!$db->where('id',$id)->update('mail_attempts',['state'=>$ok ? 'accepted' : 'uncertain'])) {
                throw new RuntimeException('Cannot confirm delivery status.');
            }
        }
    }

    public static function deliver(int $appointment, string $kind, string $audience, ?int $staff, callable $send): void
    {
        $id = self::begin($appointment,$kind,$audience,$staff);
        $track = $kind === 'delete' && $audience === 'customer';
        $db = get_instance()->db;
        if ($track) {
            $db->where('appointment_id',$appointment)->update('cancellation_history',
                ['mail'=>'started','attempt_at'=>gmdate('Y-m-d H:i:s')]);
        }
        try {
            self::finish($id,$send);
        } finally {
            if ($track) {
                $attempt = $db->get_where('mail_attempts',['id'=>$id])->row_array();
                $db->where('appointment_id',$appointment)->update('cancellation_history',
                    ['mail'=>$attempt['state'] ?? 'uncertain']);
            }
        }
    }

    /** Serialize only the reservation of an admin probe, not the SMTP call. */
    public static function reserveProbe(int $admin, bool $external=false): ?int
    {
        $db = get_instance()->db;
        $key = 'ea-mail-' . substr(hash('sha256',$db->database . ':' . $admin),0,40);
        if ((int)$db->query('SELECT GET_LOCK(?, 1) AS acquired',[$key])->row()->acquired !== 1) return null;
        try {
            $recent = $db->where('kind','test')->where('staff_id',$admin)
                ->where('created_at >',gmdate('Y-m-d H:i:s',time()-60))->count_all_results('mail_attempts');
            return $recent ? null : self::begin(null,'test',$external?'external':'admin',$admin);
        } finally {
            $db->query('SELECT RELEASE_LOCK(?)',[$key]);
        }
    }
}
