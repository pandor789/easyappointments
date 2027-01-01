<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Provider-scoped display preferences. Names and templates never change UID, credentials or availability. */
final class Calendar_identity
{
    private const DEFAULTS = ['ea_name' => 'Easy!Appointments', 'format' => 'service', 'baikal_name' => 'Baïkal', 'outlook_name' => 'Outlook'];
    private const FORMATS = ['service', 'service_client', 'client_service', 'private'];

    public static function name(mixed $value, string $fallback): string
    {
        if (!is_string($value)) throw new InvalidArgumentException('Invalid calendar name.');
        $value = trim($value);
        if ($value === '') return $fallback;
        if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > 60 || preg_match('/[\p{C}<>]/u', $value)) {
            throw new InvalidArgumentException('Calendar name must be plain text, up to 60 characters.');
        }
        return $value;
    }

    private static function key(int $id): string { return 'owavi_calendar_identity_' . $id; }
    private static function raw(int $id): array
    {
        $raw = json_decode((string) setting(self::key($id), ''), true);
        return is_array($raw) ? $raw : [];
    }

    public static function preferences(array $provider, ?string $outlookGeneration = null): array
    {
        $raw = self::raw((int) $provider['id']);
        $source = !empty($provider['settings']['caldav_sync']) ? Caldav_journal::source($provider['settings']) : null;
        return [
            'ea_name' => self::name((string) ($raw['ea_name'] ?? ''), self::DEFAULTS['ea_name']),
            'format' => in_array($raw['format'] ?? '', self::FORMATS, true) ? $raw['format'] : 'service',
            'baikal_name' => $source && ($raw['baikal_source'] ?? '') === $source ?
                self::name((string) ($raw['baikal_name'] ?? ''), 'Baïkal') : 'Baïkal',
            'outlook_name' => $outlookGeneration && ($raw['outlook_generation'] ?? '') === $outlookGeneration ?
                self::name((string) ($raw['outlook_name'] ?? ''), 'Outlook') : 'Outlook',
        ];
    }

    /** Caller holds the common calendar lock and has reloaded the authorized provider. */
    public static function saveLocal(array $provider, mixed $ea, mixed $format, mixed $baikal): void
    {
        if (!in_array($format, self::FORMATS, true)) throw new InvalidArgumentException('Unknown appointment title format.');
        $id = (int) $provider['id'];
        $raw = self::raw($id);
        $raw['ea_name'] = self::name($ea, 'Easy!Appointments');
        $raw['format'] = $format;
        if (!empty($provider['settings']['caldav_sync'])) {
            $raw['baikal_name'] = self::name($baikal, 'Baïkal');
            $raw['baikal_source'] = Caldav_journal::source($provider['settings']);
        }
        setting([self::key($id) => json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    /** Caller holds the common calendar lock; generation ties the name to the current subscription. */
    public static function saveOutlook(int $id, string $generation, mixed $name): void
    {
        $raw = self::raw($id);
        $raw['outlook_name'] = self::name($name, 'Outlook');
        $raw['outlook_generation'] = $generation;
        setting([self::key($id) => json_encode($raw, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }

    public static function label(string $kind, string $name): string
    {
        $base = ['ea' => 'Easy!Appointments', 'baikal' => 'Baïkal', 'outlook' => 'Outlook'][$kind];
        return $name === $base ? $base : $base . ' · ' . $name;
    }

    /** The caller passes the provider's preferences; no arbitrary template evaluation. */
    public static function appointmentTitle(array $prefs, array $service, array $customer): string
    {
        $title = (string) ($service['name'] ?? '');
        $client = trim((string) ($customer['first_name'] ?? '') . ' ' . (string) ($customer['last_name'] ?? ''));
        $content = match ($prefs['format']) {
            'service_client' => implode(' · ', array_filter([$title, $client], fn($v) => $v !== '')),
            'client_service' => implode(' · ', array_filter([$client, $title], fn($v) => $v !== '')),
            'private' => 'Rendez-vous',
            default => $title,
        };
        return self::label('ea', $prefs['ea_name']) . ' · ' . ($content === '' ? 'Rendez-vous' : $content);
    }
}
