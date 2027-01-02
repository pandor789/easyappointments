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
 * About controller.
 *
 * Handles about settings related operations.
 *
 * @package Controllers
 */
class About extends EA_Controller
{
    public function index(): void
    {
        method('get');
        if (!session('user_id')) {
            session(['dest_url'=>site_url('about')]);
            redirect('login');
            return;
        }
        $this->load->library('accounts');
        $this->output->set_header('Cache-Control: no-store, private');
        html_vars(['page_title'=>config('language')==='french'?'À propos':'About',
            'active_menu'=>PRIV_USER_SETTINGS,'user_display_name'=>$this->accounts->get_user_display_name(session('user_id'))]);
        $this->load->view('pages/about');
    }
}
