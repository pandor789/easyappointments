<?php defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Logical, customer-only recovery. Snapshot fields are allowlisted. No appointment
 * management secrets, DAV identifiers, other account roles or settings are copied.
 * The file is encrypted by Web Crypto in the admin browser, the server verifies its
 * origin independently. Preserve the YunoHost backup for full disaster recovery.
 */
final class Owavi_archive
{
    private const CUSTOMER = ['first_name','last_name','email','mobile_number','phone_number','address',
        'city','state','zip_code','notes','timezone','language','custom_field_1','custom_field_2',
        'custom_field_3','custom_field_4','custom_field_5','create_datetime','update_datetime','is_private'];
    private const BOOKING = ['book_datetime','start_datetime','end_datetime','notes','location','meeting_link',
        'color','status','id_users_provider','id_services','owavi_organisation','create_datetime','update_datetime'];
    private const MAX = 12 * 1024 * 1024;
    private object $app;
    private object $db;

    public function __construct()
    {
        $this->app = get_instance();
        $this->db = $this->app->db;
        $this->app->load->model('services_model');
    }

    private function signature(string $json): string
    {
        if (empty(Config::DB_PASSWORD)) throw new RuntimeException('Instance key missing.');
        return hash_hmac('sha256', "OWAVI-EA-LAB-1\n" . Config::BASE_URL . "\n" . $json, Config::DB_PASSWORD);
    }

    private function rows(string $table, array $where, bool $lock = false): array
    {
        $sql = $this->db->where($where)->order_by('id','ASC')->get_compiled_select($table);
        return $this->db->query($sql . ($lock ? ' FOR UPDATE' : ''))->result_array();
    }

    private function identity(int $provider, int $service): string
    {
        $p = $this->app->providers_model->find($provider);
        $s = $this->app->services_model->find($service);
        return hash('sha256', json_encode([$p['id'], $p['email'], $p['timezone'], $s['id'], $s['name'],
            $s['duration']], JSON_THROW_ON_ERROR));
    }

    private function keep(array $row, array $fields): array
    {
        return array_intersect_key($row, array_flip($fields));
    }

    public function snapshot(): array
    {
        $customers = $appointments = $links = [];
        $role = $this->app->customers_model->get_customer_role_id();
        foreach ($this->rows('users', ['id_roles'=>$role]) as $c) {
            $customers[(int) $c['id']] = $this->keep($c, self::CUSTOMER);
        }
        foreach ($this->rows('appointments', ['is_unavailability'=>0]) as $a) {
            $cid = (int) $a['id_users_customer'];
            if (!isset($customers[$cid])) throw new RuntimeException('Unlinked appointment. Export stopped.');
            $pair = $a['id_users_provider'] . '-' . $a['id_services'];
            $links[$pair] ??= $this->identity((int) $a['id_users_provider'], (int) $a['id_services']);
            $appointments[] = ['customer'=>$cid, 'data'=>$this->keep($a, self::BOOKING)];
        }
        $json = json_encode(['version'=>1, 'created'=>gmdate('c')] + compact('customers','appointments','links'),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $payload = $this->signature($json) . '.' . base64_encode($json);
        $maxPost = ini_parse_quantity((string) ini_get('post_max_size'));
        if (strlen($payload) > self::MAX || ($maxPost > 0 && strlen(urlencode($payload))+4096 > $maxPost)) throw new LengthException('Use YunoHost backup for this volume.');
        return ['payload'=>$payload, 'customers'=>count($customers), 'appointments'=>count($appointments)];
    }

    /** Use the same 12-character format as EA's private management and ICS routes. */
    private function freshHash(): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        do {
            $hash = '';
            for ($n = 0; $n < 12; ++$n) $hash .= $alphabet[random_int(0, 61)];
        } while ($this->db->where('hash', $hash)->count_all_results('appointments'));
        return $hash;
    }

    /** Check all records before inserting any. Existing records are never overwritten. */
    public function restore(string $payload, bool $execute, string $confirmation, string $token): array
    {
        if (strlen($payload) > self::MAX || substr($payload,64,1) !== '.') throw new InvalidArgumentException();
        $json = base64_decode(substr($payload,65), true);
        if ($json === false || !hash_equals($this->signature($json), substr($payload,0,64))) throw new InvalidArgumentException();
        $archive = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        if (($archive['version'] ?? 0) !== 1) throw new InvalidArgumentException();
        $role = $this->app->customers_model->get_customer_role_id();
        $clients = $this->rows('users', ['id_roles'=>$role], $execute);
        $events = $this->rows('appointments', [], $execute);
        $blockers = [];
        if (setting('disable_booking') !== '1') $blockers[] = 'booking';
        if ($this->db->where_not_in('state', ['sent','superseded'])->count_all_results('appointment_notification_outbox')) $blockers[] = 'notifications';
        foreach ($archive['links'] as $pair=>$identity) {
            [$pid,$sid] = array_map('intval',explode('-', $pair));
            try {
                if (!can_manage_provider($pid) || $this->identity($pid,$sid) !== $identity) $blockers[] = 'references';
            } catch (Throwable) { $blockers[] = 'references'; }
        }
        $emailIndex = $index = $map = $add = $create = $existing = $ranges = [];
        $key = static fn($fields) => hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR));
        foreach ($clients as $row) {
            $index[$key($this->keep($row, self::CUSTOMER))][] = (int) $row['id'];
            if (!empty($row['email'])) $emailIndex[mb_strtolower(trim($row['email']))] = true;
        }
        foreach ($archive['customers'] as $old=>$row) {
            $matches = $index[$key($row)] ?? [];
            if (count($matches) === 1 && !in_array($matches[0], $map, true)) $map[$old] = $matches[0];
            elseif ($matches || (!empty($row['email']) && isset($emailIndex[mb_strtolower(trim($row['email']))]))) $blockers[] = 'customers';
            else $add[$old] = $this->keep($row, self::CUSTOMER);
        }
        foreach ($events as $row) {
            if (!$row['is_unavailability']) {
                $existing[$key([(int) $row['id_users_customer'],$this->keep($row,self::BOOKING)])][] = $row['id'];
            }
            $ranges[$row['id_users_provider']][] = [$row['start_datetime'], $row['end_datetime']];
        }
        $kept = 0;
        foreach ($archive['appointments'] as $item) {
            $c = $item['customer'];
            $a = $this->keep($item['data'],self::BOOKING);
            $hash = $key([$map[$c] ?? null, $a]);
            if (!empty($existing[$hash])) { array_pop($existing[$hash]); ++$kept; continue; }
            foreach ($ranges[$a['id_users_provider']] ?? [] as [$from,$to]) {
                if ($a['start_datetime'] < $to && $a['end_datetime'] > $from) { $blockers[] = 'overlap'; break; }
            }
            $create[] = [$c,$a];
        }
        $plan = ['customers'=>count($add),'appointments'=>count($create),'keptCustomers'=>count($map),
            'keptAppointments'=>$kept,'created'=>$archive['created'],'reasons'=>array_values(array_unique($blockers))];
        $plan['fingerprint'] = $key([session('user_id'),$key($payload),$clients,$events,$plan]);
        if (!$execute) return $plan;
        if ($blockers || (!$add && !$create) || $confirmation !== 'RESTAURER' || !hash_equals($plan['fingerprint'],$token)) {
            throw new RuntimeException('Review required.');
        }
        foreach ($add as $old=>$data) {
            if (!$this->db->insert('users', ['id_roles'=>$role] + $data)) throw new RuntimeException('Insert failed.');
            $map[$old] = (int) $this->db->insert_id();
        }
        foreach ($create as [$old,$a]) {
            if (empty($map[$old]) || !$this->db->insert('appointments', [
                'hash'=>$this->freshHash(), 'id_users_customer'=>$map[$old],
                'is_unavailability'=>0, 'owavi_local_restore'=>1,
            ] + $a)) throw new RuntimeException('Insert failed.');
        }
        return $plan;
    }
}
