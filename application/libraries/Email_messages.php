<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.4.0
 * ---------------------------------------------------------------------------- */

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

require_once APPPATH . 'libraries/Rdv_operations.php';
require_once __DIR__.'/Appointment_letter.php';

/**
 * Email messages library.
 *
 * Handles the email messaging related functionality.
 *
 * @package Libraries
 */
class Email_messages
{
    /**
     * @var EA_Controller|CI_Controller
     */
    protected EA_Controller|CI_Controller $CI;

    /**
     * Email_messages constructor.
     */
    public function __construct()
    {
        $this->CI = &get_instance();

        $this->CI->load->model('admins_model');
        $this->CI->load->model('appointments_model');
        $this->CI->load->model('providers_model');
        $this->CI->load->model('secretaries_model');
        $this->CI->load->model('secretaries_model');
        $this->CI->load->model('settings_model');

        $this->CI->load->library('email');
        $this->CI->load->library('ics_file');
        $this->CI->load->library('timezones');
    }

    /**
     * Send an email with the appointment details.
     *
     * @param array $appointment Appointment data.
     * @param array $provider Provider data.
     * @param array $service Service data.
     * @param array $customer Customer data.
     * @param array $settings App settings.
     * @param string $subject Email subject.
     * @param string $message Email message.
     * @param string $appointment_link Appointment unique URL.
     * @param string $recipient_email Recipient email address.
     * @param string $ics_stream ICS file contents.
     * @param string|null $timezone Custom timezone.
     *
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws Exception
     */
    public function send_appointment_saved(
        array $appointment,
        array $provider,
        array $service,
        array $customer,
        array $settings,
        string $subject,
        string $message,
        string $appointment_link,
        string $recipient_email,
        string $ics_stream,
        ?string $timezone = null,
        string $audience = 'customer',
        bool $changed = false,
    ): void {
        $language = config('language');
        $plain = null;
        $attachment='invitation.ics';
        if ($audience==='customer') {
            $attachment=Appointment_calendar::filename($appointment,$provider,$customer);
            $settings['ics_url']=trusted_site_url('booking_confirmation/calendar/'.$appointment['hash']);
        }
        if (in_array($language,['french','english'],true)) {
            [$subject,$html,$plain] = Appointment_letter::compose(
                $appointment, $provider, $service, $customer, $settings, $language, $audience,
                $changed ? 'update' : 'create', $timezone, $appointment_link
            );
        } else {
            $googleDraft=$audience==='customer'?Appointment_calendar::google($appointment,$provider,$service):null;
            // Preserve native templates for other installed language packs.
            $appointment_timezone = new DateTimeZone($provider['timezone']);

            $appointment_start = new DateTime($appointment['start_datetime'], $appointment_timezone);

            $appointment_end = new DateTime($appointment['end_datetime'], $appointment_timezone);

            if ($timezone && $timezone !== $provider['timezone']) {
                $custom_timezone = new DateTimeZone($timezone);

                $appointment_start->setTimezone($custom_timezone);
                $appointment['start_datetime'] = $appointment_start->format('Y-m-d H:i:s');

                $appointment_end->setTimezone($custom_timezone);
                $appointment['end_datetime'] = $appointment_end->format('Y-m-d H:i:s');
            }

            $html = $this->CI->load->view(
                'emails/appointment_saved_email',
                [
                    'subject' => $subject,
                    'message' => $message,
                    'appointment' => $appointment,
                    'service' => $service,
                    'provider' => $provider,
                    'customer' => $customer,
                    'settings' => $settings,
                    'timezone' => $timezone,
                    'appointment_link' => $appointment_link,
                    'calendar_download' => $audience==='customer'?$settings['ics_url']:null,
                    'google_draft' => $audience==='customer'?$googleDraft:null,
                ],
                true,
            );
        }

        $php_mailer = $this->get_php_mailer($recipient_email, $subject, $html, null, $plain);

        if ($ics_stream !== '') {
            $php_mailer->addStringAttachment($ics_stream, $attachment, PHPMailer::ENCODING_BASE64, 'text/calendar');
        }

        $php_mailer->send();
    }

    /** Reuse the current management link, without another calendar request or new RSVP. */
    public function send_reminder(array $a,array $provider,array $service,array $customer,array $settings,string $link): void
    {
        $settings['ics_url']=trusted_site_url('booking_confirmation/calendar/'.$a['hash']);
        [$subject,$html,$plain]=Appointment_letter::compose($a,$provider,$service,$customer,$settings,
            $customer['language']??'french','customer','reminder',$customer['timezone']??null,$link);
        $mailer=$this->get_php_mailer($customer['email'],$subject,$html,null,$plain);
        $mailer->Timeout=12;
        if (!$mailer->send()) throw new RuntimeException('Reminder delivery unconfirmed.');
    }

    /**
     * Send an email with the appointment removal details.
     *
     * @param array $appointment Appointment data.
     * @param array $provider Provider data.
     * @param array $service Service data.
     * @param array $customer Customer data.
     * @param array $settings App settings.
     * @param string $recipient_email Recipient email address.
     * @param string|null $reason Removal reason.
     * @param string|null $timezone Custom timezone.
     *
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws Exception
     */
    public function send_appointment_deleted(
        array $appointment,
        array $provider,
        array $service,
        array $customer,
        array $settings,
        string $recipient_email,
        ?string $reason = null,
        ?string $timezone = null,
        string $audience = 'customer',
    ): void {
        $language = config('language');
        $plain = null;
        if (in_array($language,['french','english'],true)) {
            [$subject,$html,$plain] = Appointment_letter::compose(
                $appointment, $provider, $service, $customer, $settings, $language, $audience,
                'cancel', $timezone, '', $reason
            );
        } else {
            // Preserve native templates for other installed language packs.
            $appointment_timezone = new DateTimeZone($provider['timezone']);

            $appointment_start = new DateTime($appointment['start_datetime'], $appointment_timezone);

            $appointment_end = new DateTime($appointment['end_datetime'], $appointment_timezone);

            if ($timezone && $timezone !== $provider['timezone']) {
                $custom_timezone = new DateTimeZone($timezone);

                $appointment_start->setTimezone($custom_timezone);
                $appointment['start_datetime'] = $appointment_start->format('Y-m-d H:i:s');

                $appointment_end->setTimezone($custom_timezone);
                $appointment['end_datetime'] = $appointment_end->format('Y-m-d H:i:s');
            }

            $html = $this->CI->load->view(
                'emails/appointment_deleted_email',
                [
                    'appointment' => $appointment,
                    'service' => $service,
                    'provider' => $provider,
                    'customer' => $customer,
                    'settings' => $settings,
                    'timezone' => $timezone,
                    'reason' => $reason,
                ],
                true,
            );

            $subject = lang('appointment_cancelled_title');
        }

        $php_mailer = $this->get_php_mailer($recipient_email, $subject, $html, null, $plain);

        $php_mailer->send();
    }

    /**
     * Send the account recovery details.
     *
     * @param string $password New password.
     * @param string $recipient_email Recipient email address.
     * @param array $settings App settings.
     *
     * @throws Exception
     */
    public function send_password(string $password, string $recipient_email, array $settings): void
    {
        $html = $this->CI->load->view(
            'emails/account_recovery_email',
            [
                'subject' => lang('new_account_password'),
                'message' => str_replace('$password', '<strong>' . $password . '</strong>', lang('new_password_is')),
                'settings' => $settings,
            ],
            true,
        );

        $subject = lang('new_account_password');

        $php_mailer = $this->get_php_mailer($recipient_email, $subject, $html);

        $php_mailer->send();
    }

    /**
     * Send the password reset link.
     *
     * @param string $reset_link The password reset URL.
     * @param string $recipient_email Recipient email address.
     * @param array $settings App settings.
     *
     * @throws Exception
     */
    public function send_password_reset_link(string $reset_link, string $recipient_email, array $settings): void
    {
        $html = $this->CI->load->view(
            'emails/password_reset_email',
            [
                'subject' => lang('password_reset_request'),
                'message' => lang('password_reset_email_message'),
                'reset_link' => $reset_link,
                'settings' => $settings,
            ],
            true,
        );

        $subject = lang('password_reset_request');

        $php_mailer = $this->get_php_mailer($recipient_email, $subject, $html);

        $php_mailer->send();
    }

    /** Uses the same sender and SMTP credentials, without touching appointments or the queue. */
    public function send_admin_probe(string $address, int $number, ?array $candidate = null): void
    {
        if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Invalid SMTP test configuration.');
        }
        $fr = config('language') === 'french';
        $body = $fr ? 'Test de messagerie demandé depuis votre compte administrateur. Aucun rendez-vous ne sera créé.'
            : 'Mail test requested from your administrator account. No appointment will be created.';
        $mailer = $this->get_php_mailer($address, 'Gestionnaire de RDV · Test SMTP #' . $number, $body, $candidate);
        $mailer->Timeout = 12;
        if (!$mailer->send()) throw new RuntimeException('SMTP handoff not confirmed.');
    }

    /**
     * Create PHP Mailer instance based on the email configuration.
     *
     * @param string|null $recipient_email
     * @param string|null $subject
     * @param string|null $html
     *
     * @return PHPMailer
     *
     * @throws Exception
     */
    private function get_php_mailer(
        ?string $recipient_email = null,
        ?string $subject = null,
        ?string $html = null,
        ?array $candidate = null,
        ?string $plain = null,
    ): PHPMailer {
        $php_mailer = new PHPMailer(true);

        $php_mailer->CharSet = 'UTF-8';
        // Never expose SMTP dialogue or credentials in browser responses or worker output.
        $php_mailer->SMTPDebug = SMTP::DEBUG_OFF;

        $profile = $candidate ?? Rdv_operations::read(Rdv_operations::row());
        $get = static fn($key)=>$profile[$key] ?? config($key);
        if ($get('protocol') === 'smtp') {
            $php_mailer->isSMTP();
            $php_mailer->Host = (string)$get('smtp_host');
            $php_mailer->SMTPAuth = (bool)$get('smtp_auth');
            $php_mailer->Username = (string)$get('smtp_user');
            $php_mailer->Password = (string)$get('smtp_pass');
            $php_mailer->SMTPSecure = (string)$get('smtp_crypto');
            $php_mailer->Port = (int)$get('smtp_port');
            $php_mailer->Timeout = 12;
            if (($profile['relay']??'')==='yunohost') Ynh_mail::authenticate($php_mailer);
            // Do not negotiate opportunistic TLS against a certificate issued for the public mail hostname on loopback.
            if ($php_mailer->Host==='127.0.0.1' && !$php_mailer->SMTPAuth && !$php_mailer->SMTPSecure) {
                $php_mailer->SMTPAutoTLS = false;
            }
        }

        $from_name = $get('from_name') ?: setting('company_name');
        $from_address = $get('from_address') ?: setting('company_email');
        $reply_to_address = $get('reply_to') ?: setting('company_email');

        // With managed SMTP, never let a configurable header replace the authenticated MAIL FROM.
        $php_mailer->setFrom($from_address, $from_name, ($profile['relay']??'')!=='yunohost');
        $php_mailer->addReplyTo($reply_to_address);

        if ($recipient_email) {
            $php_mailer->addAddress($recipient_email);
        }

        if ($subject) {
            $php_mailer->Subject = $subject;
        }

        if ($html) {
            $plain_text = $plain ?? str_replace(["\n\n", "\n\n\n"], '', strip_tags($html));

            if (config('mailtype') === 'html') {
                $php_mailer->isHTML();
            } else {
                $html = $plain_text;
            }

            $php_mailer->Body = $html;
            $php_mailer->AltBody = $plain_text;
        }

        if (str_contains($html ?? '', 'cid:logo.png')) {
            $php_mailer->addEmbeddedImage(FCPATH . 'assets/img/logo.png', 'logo.png', 'logo.png', 'base64', 'image/png');
        }

        return $php_mailer;
    }
}
