<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Calendar_subscription.php';

/** The only token-accessible endpoint. No mutation, DAV methods or mail operations. */
final class Calendar_feed extends EA_Controller
{
    public function read(): void
    {
        $this->output->set_header('Cache-Control: no-store, private, max-age=0');
        $this->output->set_header('Referrer-Policy: no-referrer');
        $this->output->set_header('X-Robots-Tag: noindex, nofollow, noarchive');
        $method = $this->input->method();
        if (!in_array($method, ['get', 'head'], true)) {
            $this->output->set_header('Allow: GET, HEAD');
            $this->output->set_status_header(405)->set_content_type('text/plain')->set_output('Method not allowed.');
            return;
        }
        $id = $this->input->get('provider_id');
        $token = $this->input->get('token');
        if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id) ||
            !is_string($token) || !Calendar_subscription::authorized((int) $id, $token)) {
            $this->output->set_status_header(404)->set_content_type('text/plain')->set_output('Calendar unavailable.');
            return;
        }
        try {
            $this->load->model('providers_model');
            $provider = $this->providers_model->find((int) $id);
            if ((int) $provider['id_roles'] !== $this->providers_model->get_provider_role_id()) {
                throw new RuntimeException('Invalid provider.');
            }
            $ics = Calendar_subscription::read($provider);
            // Do not return an obsolete read if the capability was revoked concurrently.
            if (!Calendar_subscription::authorized((int) $id, $token)) {
                $this->output->set_status_header(404)->set_content_type('text/plain')->set_output('Calendar unavailable.');
                return;
            }
            $this->output->set_content_type('text/calendar', 'utf-8')
                ->set_header('Content-Disposition: inline; filename="easyappointments.ics"')
                ->set_output($method === 'head' ? '' : $ics);
        } catch (Throwable $e) {
            $this->output->set_status_header(503)->set_content_type('text/plain')->set_output('Calendar temporarily unavailable.');
        }
    }
}
