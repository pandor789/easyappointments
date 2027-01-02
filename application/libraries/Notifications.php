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

/**
 * Notifications library.
 *
 * Handles the notifications related functionality.
 *
 * @package Libraries
 */
require_once APPPATH . 'libraries/Appointment_notification_outbox.php';
require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Mail_attempt.php';

class Notifications
{
    /**
     * @var EA_Controller|CI_Controller
     */
    protected EA_Controller|CI_Controller $CI;

    /**
     * Notifications constructor.
     */
    public function __construct()
    {
        $this->CI = &get_instance();

        $this->CI->load->model('admins_model');
        $this->CI->load->model('appointments_model');
        $this->CI->load->model('providers_model');
        $this->CI->load->model('secretaries_model');
        $this->CI->load->model('settings_model');

        $this->CI->load->library('email_messages');
        $this->CI->load->library('ics_file');
        $this->CI->load->library('timezones');
    }

    /**
     * Send the required notifications, related to an appointment creation/modification.
     *
     * @param array $appointment Appointment data.
     * @param array $service Service data.
     * @param array $provider Provider data.
     * @param array $customer Customer data.
     * @param array $settings Required settings.
     * @param bool|false $manage_mode Manage mode.
     */
    public function notify_appointment_saved(
        array $appointment,
        array $service,
        array $provider,
        array $customer,
        array $settings,
        bool $manage_mode = false,
    ): void {
        if (!empty($provider['settings']['google_sync']) && empty($provider['settings']['caldav_sync'])) {
            $this->send_appointment_saved_now($appointment, $service, $provider, $customer, $settings, $manage_mode);
            return;
        }
        Appointment_notification_outbox::enqueue($appointment, 'save', $manage_mode);
    }

    public function send_appointment_saved_now(
        array $appointment,
        array $service,
        array $provider,
        array $customer,
        array $settings,
        bool $manage_mode = false,
        int $moveId = 0,
        ?string $resend = null,
        array $claims = [],
    ): bool {
        if (!empty($appointment['is_unavailability'])) return $resend===null;
        $delivered = false;
        $failed = false;
        try {
            $current_language = config('language');

            // Emailed links: root at operator base URL, not the client Host header.
            $customer_link = trusted_site_url('booking/reschedule/' . $appointment['hash']);

            $provider_link = trusted_site_url('calendar/reschedule/' . $appointment['hash']);

            $ics_stream = $resend==='provider' && !empty($provider['settings']['caldav_sync']) ? '' :
                $this->CI->ics_file->get_stream($appointment, $service, $provider, $customer, true);

            // Notify customer.
            $send_customer =
                filter_var($customer['email']??'',FILTER_VALIDATE_EMAIL) && filter_var(setting('customer_notifications'), FILTER_VALIDATE_BOOLEAN);

            if (!$send_customer && !$resend && !isset($claims['customer'])) {
                Mail_attempt::skipped((int)$appointment['id'],$manage_mode?'update':'create','customer',null,
                    filter_var($customer['email']??'',FILTER_VALIDATE_EMAIL)?'disabled':'no_address');
            }
            if ($send_customer === true && !isset($claims['customer']) && (!$resend || $resend==='customer')) {
                config(['language' => $customer['language']]);
                $this->CI->lang->load('translations');
                $subject = $manage_mode ? lang('appointment_details_changed') : lang('appointment_booked');
                $message = $manage_mode ? '' : lang('thank_you_for_appointment');

                try {
                    if ($moveId) Move_history::state($moveId,'started',true);
                    Mail_attempt::deliver((int)$appointment['id'], ($resend ? 'resend' : ($manage_mode ? 'update' : 'create')), 'customer', null,
                        fn() => $this->CI->email_messages->send_appointment_saved(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $subject,
                            $message,
                            $customer_link,
                            $customer['email'],
                            $ics_stream,
                            $customer['timezone'],
                            'customer', $manage_mode,
                        ));
                    Appointment_reminder::accepted($appointment,$provider,$customer,'customer');
                    $delivered = true;
                    if ($moveId) Move_history::state($moveId,'accepted');
                } catch (Throwable $e) {
                    if ($moveId) Move_history::state($moveId,'uncertain');
                    $failed = true;
                    $this->log_exception($e, 'appointment-saved to customer', $appointment['id'] ?? null);
                }
            }

            // Notify provider.
            $send_provider = filter_var($provider['email']??'',FILTER_VALIDATE_EMAIL) && filter_var(
                array_key_exists('settings',$provider) ? ($provider['settings']['notifications']??false) : $this->CI->providers_model->get_setting($provider['id'], 'notifications'),
                FILTER_VALIDATE_BOOLEAN,
            );

            if (!$send_provider && !$resend && !isset($claims['provider'])) {
                Mail_attempt::skipped((int)$appointment['id'],$manage_mode?'update':'create','provider',(int)$provider['id'],
                    filter_var($provider['email']??'',FILTER_VALIDATE_EMAIL)?'disabled':'no_address');
            }
            if ($send_provider === true && !isset($claims['provider']) && (!$resend || $resend==='provider')) {
                config(['language' => $provider['language']]);
                $this->CI->lang->load('translations');
                $subject = $manage_mode ? lang('appointment_details_changed') : lang('appointment_added_to_your_plan');
                $message = $manage_mode ? '' : lang('appointment_link_description');

                try {
                    Mail_attempt::deliver((int)$appointment['id'], ($resend ? 'resend' : ($manage_mode ? 'update' : 'create')), 'provider', (int)$provider['id'],
                        fn() => $this->CI->email_messages->send_appointment_saved(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $subject,
                            $message,
                            $provider_link,
                            $provider['email'],
                            // Baikal already has the provider's appointment: avoid
                            // a second calendar invitation for that same provider.
                            !empty($provider['settings']['caldav_sync']) ? '' : $ics_stream,
                            $provider['timezone'],
                            'provider', $manage_mode,
                        ));
                    Appointment_reminder::accepted($appointment,$provider,$customer,'provider');
                    $delivered = true;
                } catch (Throwable $e) {
                    $failed = true;
                    $this->log_exception($e, 'appointment-saved to provider', $appointment['id'] ?? null);
                }
            }

            // Explicit resend never expands to other audiences or changes an appointment.
            if ($resend!==null) return $delivered && !$failed;

            // Notify admins.
            $admins = $this->CI->admins_model->get();

            foreach ($admins as $admin) {
                if ($admin['settings']['notifications'] === '0') {
                    continue;
                }

                config(['language' => $admin['language']]);
                $this->CI->lang->load('translations');
                $subject = $manage_mode ? lang('appointment_details_changed') : lang('appointment_added_to_your_plan');
                $message = $manage_mode ? '' : lang('appointment_link_description');

                try {
                    Mail_attempt::deliver((int)$appointment['id'], ($manage_mode ? 'update' : 'create'), 'admin', (int)$admin['id'],
                        fn() => $this->CI->email_messages->send_appointment_saved(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $subject,
                            $message,
                            $provider_link,
                            $admin['email'],
                            !empty($provider['settings']['caldav_sync']) ? '' : $ics_stream,
                            $admin['timezone'],
                            'admin', $manage_mode,
                        ));
                    Appointment_reminder::accepted($appointment,$provider,$customer,'admin');
                } catch (Throwable $e) {
                    $failed = true;
                    $this->log_exception($e, 'appointment-saved to admin', $appointment['id'] ?? null);
                }
            }

            // Notify secretaries.
            $secretaries = $this->CI->secretaries_model->get();

            foreach ($secretaries as $secretary) {
                if ($secretary['settings']['notifications'] === '0') {
                    continue;
                }

                if (!in_array($provider['id'], $secretary['providers'])) {
                    continue;
                }

                config(['language' => $secretary['language']]);
                $this->CI->lang->load('translations');
                $subject = $manage_mode ? lang('appointment_details_changed') : lang('appointment_added_to_your_plan');
                $message = $manage_mode ? '' : lang('appointment_link_description');

                try {
                    Mail_attempt::deliver((int)$appointment['id'], ($manage_mode ? 'update' : 'create'), 'secretary', (int)$secretary['id'],
                        fn() => $this->CI->email_messages->send_appointment_saved(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $subject,
                            $message,
                            $provider_link,
                            $secretary['email'],
                            !empty($provider['settings']['caldav_sync']) ? '' : $ics_stream,
                            $secretary['timezone'],
                            'secretary', $manage_mode,
                        ));
                    Appointment_reminder::accepted($appointment,$provider,$customer,'secretary');
                } catch (Throwable $e) {
                    $failed = true;
                    $this->log_exception($e, 'appointment-saved to secretary', $appointment['id'] ?? null);
                }
            }
        } catch (Throwable $e) {
            $failed = true;
            $this->log_exception($e, 'appointment-saved (general exception)', $appointment['id'] ?? null);
        } finally {
            config(['language' => $current_language ?? 'english']);
            $this->CI->lang->load('translations');
        }
        return !$failed;
    }

    /**
     * Send the required notifications, related to an appointment removal.
     *
     * @param array $appointment Appointment data.
     * @param array $service Service data.
     * @param array $provider Provider data.
     * @param array $customer Customer data.
     * @param array $settings Required settings.
     */
    public function notify_appointment_deleted(
        array $appointment,
        array $service,
        array $provider,
        array $customer,
        array $settings,
        string $cancellation_reason = '',
    ): void {
        if (!empty($provider['settings']['google_sync']) && empty($provider['settings']['caldav_sync'])) {
            $this->send_appointment_deleted_now($appointment, $service, $provider, $customer, $settings, $cancellation_reason);
            return;
        }
        Appointment_notification_outbox::enqueue($appointment, 'delete', true, $cancellation_reason);
    }

    /** A single customer envelope after erasure, or an explicit action from history. */
    public function notifyCancellation(array $booking,array $service,array $provider,array $customer): bool
    {
        $zone = new DateTimeZone($provider['timezone']);
        if (new DateTimeImmutable($booking['start_datetime'],$zone) <= new DateTimeImmutable('now',$zone) ||
            !filter_var($customer['email'] ?? '',FILTER_VALIDATE_EMAIL)) return false;
        $color = setting('company_color');
        $settings = ['company_name'=>setting('company_name'),'company_link'=>setting('company_link'),
            'company_email'=>setting('company_email'),'company_color'=>$color && $color!==DEFAULT_COMPANY_COLOR ? $color : null,
            'date_format'=>setting('date_format'),'time_format'=>setting('time_format')];
        return $this->send_appointment_deleted_now($booking,$service,$provider,$customer,$settings,'',true);
    }

    public function send_appointment_deleted_now(
        array $appointment,
        array $service,
        array $provider,
        array $customer,
        array $settings,
        string $cancellation_reason = '',
        bool $customerOnly = false,
    ): bool {
        if (!empty($appointment['is_unavailability'])) return true;
        $failed = false;
        try {
            $current_language = config('language');

            // Notify provider.
            $send_provider = !$customerOnly && !empty($provider['email']) && filter_var(
                $this->CI->providers_model->get_setting($provider['id'], 'notifications'),
                FILTER_VALIDATE_BOOLEAN,
            );

            if ($send_provider === true) {
                config(['language' => $provider['language']]);
                $this->CI->lang->load('translations');

                try {
                    Mail_attempt::deliver((int)$appointment['id'], 'delete', 'provider', (int)$provider['id'],
                        fn() => $this->CI->email_messages->send_appointment_deleted(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $provider['email'],
                            $cancellation_reason,
                            $provider['timezone'],
                            'provider',
                        ));
                } catch (Throwable $e) {
                    $failed = true;
                    $this->log_exception($e, 'appointment-deleted to provider', $appointment['id'] ?? null);
                }
            }

            // Notify customer.
            $send_customer =
                !empty($customer['email']) && filter_var(setting('customer_notifications'), FILTER_VALIDATE_BOOLEAN);

            if ($send_customer === true) {
                config(['language' => $customer['language']]);
                $this->CI->lang->load('translations');

                try {
                    Mail_attempt::deliver((int)$appointment['id'], 'delete', 'customer', null,
                        fn() => $this->CI->email_messages->send_appointment_deleted(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $customer['email'],
                            $cancellation_reason,
                            $customer['timezone'],
                            'customer',
                        ));
                } catch (Throwable $e) {
                    $failed = true;
                    $this->log_exception($e, 'appointment-deleted to customer', $appointment['id'] ?? null);
                }
            }

            if ($customerOnly) return $send_customer && !$failed;

            // Notify admins.
            $admins = $this->CI->admins_model->get();

            foreach ($admins as $admin) {
                if ($admin['settings']['notifications'] === '0') {
                    continue;
                }

                config(['language' => $admin['language']]);
                $this->CI->lang->load('translations');

                try {
                    Mail_attempt::deliver((int)$appointment['id'], 'delete', 'admin', (int)$admin['id'],
                        fn() => $this->CI->email_messages->send_appointment_deleted(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $admin['email'],
                            $cancellation_reason,
                            $admin['timezone'],
                            'admin',
                        ));
                } catch (Throwable $e) {
                    $failed = true;
                    $this->log_exception($e, 'appointment-deleted to admin', $appointment['id'] ?? null);
                }
            }

            // Notify secretaries.
            $secretaries = $this->CI->secretaries_model->get();

            foreach ($secretaries as $secretary) {
                if ($secretary['settings']['notifications'] === '0') {
                    continue;
                }

                if (!in_array($provider['id'], $secretary['providers'])) {
                    continue;
                }

                config(['language' => $secretary['language']]);
                $this->CI->lang->load('translations');

                try {
                    Mail_attempt::deliver((int)$appointment['id'], 'delete', 'secretary', (int)$secretary['id'],
                        fn() => $this->CI->email_messages->send_appointment_deleted(
                            $appointment,
                            $provider,
                            $service,
                            $customer,
                            $settings,
                            $secretary['email'],
                            $cancellation_reason,
                            $secretary['timezone'],
                            'secretary',
                        ));
                } catch (Throwable $e) {
                    $failed = true;
                    $this->log_exception($e, 'appointment-deleted to secretary', $appointment['id'] ?? null);
                }
            }
        } catch (Throwable $e) {
            $failed = true;
            log_message(
                'error',
                'Notifications - Could not email cancellation details of appointment (' .
                    ($appointment['id'] ?? '-') .
                    ') : ' .
                    get_class($e),
            );
        } finally {
            config(['language' => $current_language ?? 'english']);
            $this->CI->lang->load('translations');
        }
        return !$failed;
    }

    private function log_exception(Throwable $e, string $message, ?int $appointment_id): void
    {
        log_message(
            'error',
            'Notifications - Could not email ' . $message . ' (' . ($appointment_id ?? '-') . ') : ' . get_class($e),
        );
    }
}
