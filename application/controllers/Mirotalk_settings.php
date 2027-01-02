<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH.'libraries/Mirotalk_booking.php';

final class Mirotalk_settings extends EA_Controller
{
    public function __construct()
    {
        parent::__construct();
        if (!session('user_id') || cannot('edit', PRIV_SYSTEM_SETTINGS)) show_error('Forbidden',403);
        $this->load->model('services_model');
        $this->load->library('accounts');
        $this->output->set_header('Cache-Control: no-store, private');
    }

    private function services(): array
    {
        return $this->db->select('id,name')->order_by('name')->get('services')->result_array();
    }

    public function index(): void
    {
        method('get');
        $services=$this->services();
        foreach ($services as &$service) {
            $service['mode']=setting('owavi_mirotalk_service_'.$service['id'],'onsite');
        }
        unset($service);
        html_vars(['page_title'=>'MiroTalk','active_menu'=>PRIV_SYSTEM_SETTINGS,
            'user_display_name'=>$this->accounts->get_user_display_name(session('user_id')),
            'miro'=>['services'=>$services,'active'=>setting('owavi_mirotalk_enabled','0')==='1',
                'url'=>setting('owavi_mirotalk_base',Mirotalk_booking::DEFAULT_URL),
                'jitsi'=>setting('jitsi_enabled','0')==='1','result'=>$this->session->flashdata('miro_saved')]]);
        $this->load->view('pages/mirotalk_settings');
    }

    public function save(): void
    {
        if ($this->input->method()!=='post') {show_error('Method not allowed',405);return;}
        $result='invalid';
        $db=$this->db;
        $started=false;
        try {
            $input=$this->input->post(null,false);
            $enabled=$input['enabled']??'0';
            $modes=$input['modes']??[];
            $services=$this->services();
            if (!in_array($enabled,['0','1'],true) || !is_array($modes) || count($services)!==count($modes)
                || !is_string($input['base']??null) || ($input['complete']??'')!=='1') throw new InvalidArgumentException();
            $settings=['owavi_mirotalk_enabled'=>$enabled,'owavi_mirotalk_base'=>Mirotalk_booking::base($input['base'])];
            foreach ($services as $service) {
                $id=(int)$service['id'];
                if (!in_array($modes[$id]??null,Mirotalk_booking::MODES,true)) throw new InvalidArgumentException();
                $settings['owavi_mirotalk_service_'.$id]=$modes[$id];
            }
            if (!$db->trans_begin()) throw new RuntimeException();
            $started=true;
            setting($settings);
            if (!$db->trans_status() || !$db->trans_commit()) throw new RuntimeException();
            $result='ok';
        } catch (Throwable $e) {
            if ($started) $db->trans_rollback();
        }
        $this->session->set_flashdata('miro_saved',$result);
        redirect('mirotalk_settings','location',303);
    }
}
