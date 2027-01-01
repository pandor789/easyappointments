<?php defined('BASEPATH') or exit('No direct script access allowed');

/** A YunoHost system_user can only authenticate from loopback. Keep its secret out of profiles. */
final class Ynh_mail
{
    private const DIRECTORY = '/etc/easyappointments-lab';
    private const ACCOUNT = 'easyappointments-lab';

    public static function managed(): bool
    {
        return FCPATH === '/var/www/easyappointments-lab/' || is_dir(self::DIRECTORY);
    }

    public static function address(): string
    {
        $domain = strtolower((string)parse_url(Config::BASE_URL, PHP_URL_HOST));
        if (!filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($domain,'.')) {
            throw new RuntimeException('Invalid application domain.');
        }
        return self::ACCOUNT.'@'.$domain;
    }

    /** The verified transport account is independent of the RFC 5322 From header.
     * Legacy ~ynh25 profiles have no from_address. Never borrow OWAVI's domain on another installation.
     */
    public static function visibleSender(?string $value=null): string
    {
        $technical = self::address();
        $default = $technical==='easyappointments-lab@rdv-test.owavi.com' ? 'rdv@owavi.com' : $technical;
        $value ??= $default;
        if ($value===$technical) return $technical;
        $domain = explode('@',$default,2)[1];
        if (strlen($value)>254 || !filter_var($value,FILTER_VALIDATE_EMAIL) ||
            !preg_match('/^[a-zA-Z0-9._+%-]+@'.preg_quote($domain,'/').'$/iD',$value)) {
            throw new DomainException('sender_domain');
        }
        return $value;
    }

    public static function reply(): string
    {
        return self::address() === 'easyappointments-lab@rdv-test.owavi.com' ? 'rdv@owavi.com' : (string)setting('company_email');
    }

    private static function identity(): array
    {
        $path = self::DIRECTORY.'/smtp';
        clearstatcache(true, $path);
        if (!is_file($path) || is_link($path) || fileowner($path)!==0 || (fileperms($path)&0037)!==0) {
            throw new RuntimeException('Private SMTP configuration unavailable.');
        }
        $parts = @file($path, FILE_IGNORE_NEW_LINES);
        if (!$parts || count($parts)!==3 || $parts[0]!==self::address() ||
            !filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) ||
            !str_contains($parts[1],'.') || strlen($parts[2])<16) {
            throw new RuntimeException('Invalid application SMTP identity.');
        }
        return $parts;
    }

    public static function profile(array $settings=[]): array
    {
        [, $peer] = self::identity();
        $sender = self::visibleSender($settings['from_address']??null);
        return ['relay'=>'yunohost','protocol'=>'smtp','from_address'=>$sender,
            'from_name'=>($settings['from_name']??'') ?: 'Gestionnaire de RDV',
            'reply_to'=>($settings['reply_to']??'') ?: self::reply(),
            'smtp_host'=>'127.0.0.1','smtp_port'=>587,'smtp_crypto'=>'tls',
            'smtp_auth'=>true,'smtp_user'=>self::ACCOUNT,'peer'=>$peer];
    }

    public static function authenticate(PHPMailer\PHPMailer\PHPMailer $mailer): void
    {
        [$sender, $peer, $secret] = self::identity();
        $mailer->Host = '127.0.0.1';
        $mailer->Port = 587;
        $mailer->SMTPSecure = 'tls';
        $mailer->SMTPAuth = true;
        $mailer->Username = self::ACCOUNT;
        $mailer->Password = $secret;
        $mailer->Sender = $sender;
        $mailer->SMTPOptions = ['ssl'=>['peer_name'=>$peer,'SNI_enabled'=>true,
            'verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]];
    }
}
