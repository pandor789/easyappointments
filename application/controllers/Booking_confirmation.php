<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.5.0
 * ---------------------------------------------------------------------------- */

/**
 * Booking confirmation controller.
 *
 * Handles the booking confirmation related operations.
 *
 * @package Controllers
 */
require_once APPPATH.'libraries/Appointment_calendar.php';

class Booking_confirmation extends EA_Controller
{
    /**
     * Booking_confirmation constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->load->model('appointments_model');
        $this->load->model('providers_model');
        $this->load->model('services_model');
        $this->load->model('customers_model');

        $this->load->library('google_sync');
    }

    /**
     * Display the appointment registration success page.
     *
     * @throws Exception
     */
    public function of(): void
    {
        $appointment_hash = $this->uri->segment(3);
        $this->output->set_header('Cache-Control: no-store');
        $this->output->set_header('Referrer-Policy: no-referrer');

        allow_iframe_embedding(); // Reached from the booking page which may be embedded in an iframe.

        $occurrences = $this->appointments_model->get(['hash' => $appointment_hash]);

        if (empty($occurrences)) {
            redirect('appointments'); // The appointment does not exist.

            return;
        }

        $appointment = $occurrences[0];

        $add_to_google_url = $this->google_sync->get_add_to_google_url($appointment['id']);

        html_vars([
            'page_title' => lang('success'),
            'company_color' => setting('company_color'),
            // Never disclose a booking capability to analytics.
            'google_analytics_code' => '',
            'matomo_analytics_url' => '',
            'matomo_analytics_site_id' => '',
            'add_to_google_url' => $add_to_google_url,
            'appointment_hash' => $appointment['hash'],
            'appointment_download_url' => site_url('booking_confirmation/calendar/' . $appointment['hash']),
            'appointment_manage_url' => empty($this->services_model->find($appointment['id_services'])['is_private'])
                ? site_url('booking/reschedule/' . $appointment['hash']) : null,
            'confirmation_details' => [
                'service' => $this->services_model->find($appointment['id_services'])['name'],
                'start' => $appointment['start_datetime'], 'end' => $appointment['end_datetime'],
                'timezone' => $this->providers_model->find($appointment['id_users_provider'])['timezone'],
                'meeting_link' => $appointment['meeting_link'] ?? '',
            ],
            'display_add_to_google_calendar' => setting('display_add_to_google_calendar', '1'),
        ]);

        $customer = $this->customers_model->find($appointment['id_users_customer']);
        $localZone = new DateTimeZone($this->providers_model->find($appointment['id_users_provider'])['timezone']);
        try { $zone = new DateTimeZone((string) request('zone',$customer['timezone'] ?: $localZone->getName())); }
        catch (Throwable) { $zone = $localZone; }
        $start = (new DateTimeImmutable($appointment['start_datetime'], $localZone))->setTimezone($zone);
        $end = (new DateTimeImmutable($appointment['end_datetime'], $localZone))->setTimezone($zone);
        html_vars(['owavi_start'=>$start, 'owavi_end'=>$end]);
        $this->load->view('pages/owavi_confirmation');
    }

    /** A single booked appointment, not the provider subscription. GET/HEAD only. */
    public function calendar(string $hash = ''): void
    {
        $this->output->set_header('Cache-Control: no-store, private, max-age=0');
        $this->output->set_header('Referrer-Policy: no-referrer');
        $this->output->set_header('X-Robots-Tag: noindex, nofollow, noarchive');
        $method = $this->input->method();
        if (!in_array($method, ['get', 'head'], true)) {
            $this->output->set_header('Allow: GET, HEAD')->set_status_header(405);
            return;
        }
        if (!preg_match('/^[A-Za-z0-9]{12}$/D', $hash)) {
            $this->output->set_status_header(404); return;
        }
        $rows = $this->appointments_model->get(['hash' => $hash]);
        if (count($rows) !== 1) { $this->output->set_status_header(404); return; }
        $appointment = $rows[0];
        $provider = $this->providers_model->find($appointment['id_users_provider']);
        $service = $this->services_model->find($appointment['id_services']);
        $this->load->library('ics_file');
        $customer=$this->customers_model->find((int)$appointment['id_users_customer']);
        $filename=Appointment_calendar::filename($appointment,$provider,$customer);
        $ics = $this->ics_file->download_stream($appointment, $service, $provider);
        $this->output->set_content_type('text/calendar', 'utf-8')
            ->set_header(Appointment_calendar::disposition($filename))
            ->set_output($method === 'head' ? '' : $ics);
    }

}
