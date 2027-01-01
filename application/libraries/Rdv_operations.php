<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__ . '/Ynh_mail.php';

/** Private, server-side settings. Never expose the encrypted profile through the settings API. */
final class Rdv_operations
{
    public const WORKERS = ['sync'=>60,'outlook'=>300,'notifications'=>15];

    public static function row(): array
    {
        $db = get_instance()->db;
        if (!$db->table_exists('rdv_operations')) return [];
        return $db->get_where('rdv_operations',['id'=>1])->row_array() ?: [];
    }

    private static function key(): string
    {
        // Independent of the machine hostname, kernel version and release path.
        if (!defined('Config::DB_PASSWORD') || Config::DB_PASSWORD==='') throw new RuntimeException('Missing installation secret.');
        return hash_hkdf('sha256',Config::DB_PASSWORD,SODIUM_CRYPTO_SECRETBOX_KEYBYTES,'rdv-smtp-v1');
    }

    public static function seal(array $profile): string
    {
        if (($profile['relay']??'')==='yunohost') {
            $profile = array_intersect_key($profile,array_flip(['relay','from_address','from_name','reply_to']));
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox(json_encode($profile,JSON_THROW_ON_ERROR),$nonce,self::key()));
    }

    public static function read(array $row): ?array
    {
        if (empty($row['profile'])) return Ynh_mail::managed() ? Ynh_mail::profile() : null;
        $saved = self::unseal($row);
        if (($saved['relay']??'')==='yunohost') return Ynh_mail::profile($saved);
        if (Ynh_mail::managed() && empty($saved['smtp_auth'])) return Ynh_mail::profile();
        return $saved;
    }

    public static function verified(array $row): bool
    {
        if (empty($row['profile'])) return false;
        $saved = self::unseal($row);
        return !Ynh_mail::managed() || !empty($saved['smtp_auth']) || ($saved['relay']??'')==='yunohost';
    }

    private static function unseal(array $row): array
    {
        $data = base64_decode($row['profile'],true);
        $length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if (!$data || strlen($data)<=$length) throw new RuntimeException('Invalid SMTP profile.');
        $json = sodium_crypto_secretbox_open(substr($data,$length),substr($data,0,$length),self::key());
        if ($json===false) throw new RuntimeException('SMTP configuration must be renewed.');
        return json_decode($json,true,16,JSON_THROW_ON_ERROR);
    }

    public static function candidate(array $input): array
    {
        $mode = $input['relay']??'';
        if ($mode==='local' && Ynh_mail::managed()) throw new DomainException('relay');
        foreach (['sender','sender_name','reply'] as $field) {
            $value = $input[$field]??'';
            if (!is_string($value) || preg_match('/[\x00-\x1F\x7F]/',$value)) throw new DomainException('sender');
        }
        $sender = trim($input['sender']??'');
        if ($mode==='yunohost') $sender = Ynh_mail::visibleSender($sender);
        $reply = trim($input['reply']??'') ?: $sender;
        $name = trim($input['sender_name']??'');
        if (!filter_var($sender,FILTER_VALIDATE_EMAIL) || !filter_var($reply,FILTER_VALIDATE_EMAIL) ||
            preg_match('/[\r\n\x00]/',$name) || strlen($name)>120 ||
            preg_match('/\.invalid$/iD',$sender) || preg_match('/\.invalid$/iD',$reply)) throw new DomainException('sender');
        $profile = ['protocol'=>'smtp','from_address'=>$sender,'from_name'=>$name,'reply_to'=>$reply];
        if ($mode==='yunohost') return Ynh_mail::profile($profile);
        if ($mode==='local') {
            // Fixed loopback only. The optional local port is supplied by the server, never the request.
            return $profile + ['smtp_host'=>'127.0.0.1','smtp_port'=>(int)(config('rdv_local_port') ?: 25),
                'smtp_crypto'=>'','smtp_auth'=>false,'smtp_user'=>'','smtp_pass'=>''];
        }
        $host = strtolower(trim($input['host']??''));
        $user = trim($input['username']??'');
        $pass = $input['password']??'';
        $security = $input['security']??'';
        if ($mode!=='external' || !in_array($security,['tls','ssl'],true) ||
            !filter_var($host,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) ||
            !preg_match('/\.[a-z]{2,63}$/D',$host) || preg_match('/\.(invalid|local|localhost|internal)$/D',$host) ||
            !$user || $pass==='' || strlen($user)>254 || strlen($pass)>2048 || preg_match('/[\r\n\x00]/',$user.$pass)) {
            throw new DomainException('relay');
        }
        return $profile + ['smtp_host'=>$host,'smtp_port'=>$security==='ssl'?465:587,
            'smtp_crypto'=>$security,'smtp_auth'=>true,'smtp_user'=>$user,'smtp_pass'=>$pass];
    }

    public static function switches(array $input): array
    {
        $switches=[];
        foreach (self::WORKERS as $name=>$seconds) $switches[$name]=(int)(($input[$name]??null)==='1');
        return $switches;
    }

    public static function write(array $data): void
    {
        $db = get_instance()->db;
        if (!$db->update('rdv_operations',$data,['id'=>1])) throw new RuntimeException('Could not save operations.');
    }

    public static function status(array $row): array
    {
        $result=[];
        foreach (self::WORKERS as $name=>$seconds) {
            $path=FCPATH.'storage/cache/rdv-'.$name.'-tick.stamp';
            $tick=is_file($path)?filemtime($path):0;
            $result[$name]=['interval'=>$seconds,'enabled'=>!empty($row[$name]),'last'=>$tick,'recent'=>$tick && time()-$tick<=$seconds*2+120];
        }
        return $result;
    }
}
