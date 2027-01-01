<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Local attribution page for the management console. No remote feed or tracking. */
final class Credits extends EA_Controller
{
    public function index(): void
    {
        method('get');
        if (!session('user_id')) {
            session(['dest_url'=>site_url('credits')]);
            redirect('login');
            return;
        }
        $this->load->library('accounts');
        $this->output->set_header('Cache-Control: no-store, private');
        html_vars([
            'page_title' => config('language') === 'french' ? 'Crédits' : 'Credits',
            'active_menu' => PRIV_USER_SETTINGS,
            'user_display_name' => $this->accounts->get_user_display_name(session('user_id')),
        ]);
        $this->load->view('pages/credits');
    }
}
