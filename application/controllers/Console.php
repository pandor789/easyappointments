<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.3.2
 * ---------------------------------------------------------------------------- */

use Jsvrcek\ICS\Exception\CalendarEventException;

require_once APPPATH . 'libraries/Rdv_operations.php';
require_once __DIR__ . '/Google.php';
require_once __DIR__ . '/Caldav.php';

/**
 * Console controller.
 *
 * Handles all the Console related operations.
 */
class Console extends EA_Controller
{
    /**
     * Console constructor.
     */
    public function __construct()
    {
        if (!is_cli()) {
            exit('No direct script access allowed');
        }

        parent::__construct();

        $this->load->dbutil();

        $this->load->library('instance');
        $this->load->library('cleanup');

        $this->load->model('admins_model');
        $this->load->model('customers_model');
        $this->load->model('providers_model');
        $this->load->model('services_model');
        $this->load->model('settings_model');
    }

    /**
     * Perform a console installation.
     *
     * Use this method to install Easy!Appointments directly from the terminal.
     *
     * Usage:
     *
     * php index.php console install
     *
     * @throws Exception
     */
    public function install(): void
    {
        $this->instance->migrate('fresh');

        $password = $this->instance->seed();

        response(
            PHP_EOL . '⇾ Installation completed, login with "administrator" / "' . $password . '".' . PHP_EOL . PHP_EOL,
        );
    }

    /**
     * Migrate the database to the latest state.
     *
     * Use this method to upgrade an Easy!Appointments instance to the latest database state.
     *
     * Notice:
     *
     * Do not use this method to install the app as it will not seed the database with the initial entries (admin,
     * provider, service, settings etc.).
     *
     * Usage:
     *
     * php index.php console migrate
     *
     * php index.php console migrate fresh
     *
     * @param string $type
     */
    public function migrate(string $type = ''): void
    {
        $this->instance->migrate($type);
    }

    /**
     * Seed the database with test data.
     *
     * Use this method to add test data to your database
     *
     * Usage:
     *
     * php index.php console seed
     * @throws Exception
     */
    public function seed(): void
    {
        $this->instance->seed();
    }

    /**
     * Create a database backup file.
     *
     * Use this method to back up your Easy!Appointments data.
     *
     * Usage:
     *
     * php index.php console backup
     *
     * php index.php console backup /path/to/backup/folder
     *
     * @throws Exception
     */
    public function backup(): void
    {
        $this->instance->backup($GLOBALS['argv'][3] ?? null);
    }

    /**
     * Trigger the synchronization of all provider calendars with Google Calendar.
     *
     * Use this method in a cronjob to automatically sync events between Easy!Appointments and Google Calendar.
     *
     * Notice:
     *
     * Google syncing must first be enabled for each individual provider from inside the backend calendar page.
     *
     * Usage:
     *
     * php index.php console sync
     *
     * @throws CalendarEventException
     * @throws Exception
     * @throws Throwable
     */
    public function sync(): void
    {
        $providers = $this->providers_model->get();

        foreach ($providers as $provider) {
            if (filter_var($provider['settings']['google_sync'], FILTER_VALIDATE_BOOLEAN)) {
                Google::sync((string) $provider['id']);
            }

            if (filter_var($provider['settings']['caldav_sync'], FILTER_VALIDATE_BOOLEAN)) {
                Caldav::sync((string) $provider['id']);
            }
        }
    }

    /** Poll subscribed Outlook sources; never write to Outlook or Baikal. */
    public function outlook_sync(): void
    {
        foreach ($this->providers_model->get() as $provider) {
            try {
                Outlook_calendar_store::refresh($provider);
            } catch (Throwable $e) {
                log_message('error', 'Outlook snapshot worker failed for provider ' . (int) $provider['id']);
            }
        }
        response('Outlook poll completed. Inspect individual subscription status in Integrations.' . PHP_EOL);
    }

    /** Read-only audit of held old mappings. No remote request, no cleanup. */
    public function caldav_held_inventory(string $provider_id): void
    {
        $provider = $this->providers_model->find((int) $provider_id);
        $rows = array_map(fn($row) => array_intersect_key($row, array_flip([
            'appointment_id', 'source_key', 'uid', 'record_kind', 'ownership', 'state', 'reason', 'remote_etag',
        ])), Caldav_journal::heldRecords($provider));
        response(json_encode($rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    /** Systemd wakes up automatically. Only tasks enabled by the administrator run. */
    public function scheduled(string $name = ''): void
    {
        if (!isset(Rdv_operations::WORKERS[$name])) throw new InvalidArgumentException('Unknown task.');
        $control = Rdv_operations::row();
        if (!$control) return;
        touch(FCPATH.'storage/cache/rdv-'.$name.'-tick.stamp');
        if (empty($control[$name])) return;
        switch ($name) {
            case 'sync': $this->sync(); break;
            case 'outlook': $this->outlook_sync(); break;
            case 'notifications':
                if (empty($control['profile'])) throw new RuntimeException('Select a verified relay first.');
                $this->appointment_notifications();
                break;
        }
    }

    /** Execute the durable email worker frequently (e.g. every 15 seconds). */
    public function appointment_notifications(): void
    {
        $profile = Rdv_operations::read(Rdv_operations::row());
        $host = strtolower(trim((string)($profile['smtp_host'] ?? config('smtp_host')), " .\t\n\r"));
        if (($profile['protocol'] ?? config('protocol')) === 'smtp' && ($host === '' || str_ends_with($host, '.invalid'))) {
            fwrite(STDERR, "SMTP relay not configured. Notification queue left untouched.\n");
            exit(1);
        }
        Appointment_notification_outbox::process();
        Appointment_reminder::process();
        // Keep only recent technical metadata. Never delete or replay queue items here.
        $this->db->where('created_at <',gmdate('Y-m-d H:i:s', time()-30*86400))->delete('mail_attempts');
        touch(FCPATH . 'storage/cache/rdv-mail-worker.stamp');
    }

    /** Inspect email jobs without exposing customer data or cancellation reasons. */
    public function appointment_notification_status(): void
    {
        $rows = $this->db->select('appointment_id,provider_id,kind,state,verified_at,updated_at')
            ->where_in('state', ['waiting', 'verified', 'sending', 'uncertain'])
            ->get('appointment_notification_outbox')->result_array();
        response(json_encode($rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    /** Show pending and conflicted journal rows for a provider (no credentials or event content). */
    public function caldav_journal(string $provider_id): void
    {
        $provider = $this->providers_model->find((int) $provider_id);
        $rows = array_values(array_filter(Caldav_journal::entries($provider),
            fn($row) => in_array($row['state'], ['pending', 'conflict'], true)));
        response(json_encode(array_map(fn($row) => array_intersect_key($row, array_flip([
            'appointment_id', 'uid', 'state', 'action', 'attempts', 'retry_at', 'reason', 'updated_at',
        ])), $rows), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    /** Explicitly choose the local or remote revision of a conflicted record. */
    public function caldav_resolve(string $provider_id, string $appointment_id, string $choice): void
    {
        $provider = $this->providers_model->find((int) $provider_id);
        if (empty($provider['settings']['caldav_sync'])) {
            throw new RuntimeException('Calendar source is disabled.');
        }
        Caldav_journal::resolve($provider, (int) $appointment_id, $choice);
        $state = Caldav_journal::row($provider, (int) $appointment_id);
        response('CalDAV journal state: ' . ($state['state'] ?? 'released') . PHP_EOL);
    }

    /**
     * Clean up old customer data based on data retention settings.
     *
     * Use this method in a cronjob to automatically delete customer data older than the configured retention period.
     *
     * Usage:
     *
     * php index.php console cleanup
     *
     * @throws Exception
     */
    public function cleanup(): void
    {
        $this->cleanup->run();
    }

    /**
     * Show help information about the console capabilities.
     *
     * Use this method to see the available commands.
     *
     * Usage:
     *
     * php index.php console help
     */
    public function help(): void
    {
        $help = [
            '',
            'Easy!Appointments ' . config('version'),
            '',
            'Usage:',
            '',
            '⇾ php index.php console [command] [arguments]',
            '',
            'Commands:',
            '',
            '⇾ php index.php console migrate',
            '⇾ php index.php console migrate fresh',
            '⇾ php index.php console migrate up',
            '⇾ php index.php console migrate down',
            '⇾ php index.php console seed',
            '⇾ php index.php console install',
            '⇾ php index.php console backup',
            '⇾ php index.php console sync',
            '⇾ php index.php console outlook_sync',
            '⇾ php index.php console caldav_held_inventory <provider_id>',
            '⇾ php index.php console caldav_journal <provider_id>',
            '⇾ php index.php console caldav_resolve <provider_id> <appointment_id> <local|remote>',
            '⇾ php index.php console cleanup    (cleans sessions, logs, cache, and customer data)',
            '',
            '',
        ];

        response(implode(PHP_EOL, $help));
    }
}

