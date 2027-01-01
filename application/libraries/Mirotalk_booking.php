<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Operator-owned MiroTalk P2P URL and opaque rooms; no network calls or client-controlled URLs. */
final class Mirotalk_booking
{
    public const DEFAULT_URL = 'https://visioconf.owavi.com';
    public const MODES = ['onsite', 'choice', 'video'];

    public static function base(string $value): string
    {
        $url = rtrim(trim($value), '/');
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts) ||
            ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) ||
            isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['pass']) ||
            isset($parts['query']) || isset($parts['fragment']) || !empty($parts['path'])) {
            throw new InvalidArgumentException('MiroTalk requires an HTTPS origin, without credentials or path.');
        }
        return $url;
    }

    public static function mode(int $serviceId): string
    {
        if (setting('owavi_mirotalk_enabled', '0') !== '1') return 'onsite';
        $mode = setting('owavi_mirotalk_service_' . $serviceId, 'onsite');
        return in_array($mode, self::MODES, true) ? $mode : 'onsite';
    }

    public static function isRoom(string $url, string $base): bool
    {
        if (!str_starts_with($url, $base . '/join?')) return false;
        $query = parse_url($url, PHP_URL_QUERY);
        parse_str($query ?? '', $args);
        return is_string($args['room'] ?? null) && preg_match('/^owavi-[a-f0-9]{32}$/D', $args['room']) === 1;
    }

    public static function room(string $base): string
    {
        return self::base($base) . '/join?' . http_build_query([
            'room' => 'owavi-' . bin2hex(random_bytes(16)), 'name' => 'random',
            'audio' => 0, 'video' => 0,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public static function selection(string $mode, mixed $requested): bool
    {
        if ($requested !== null && !in_array($requested, ['onsite', 'video'], true)) {
            throw new InvalidArgumentException('Invalid appointment meeting format.');
        }
        if ($mode === 'video') {
            if ($requested === 'onsite') throw new InvalidArgumentException('This service is video only.');
            return true;
        }
        if ($mode === 'onsite' && $requested === 'video') {
            throw new InvalidArgumentException('Video is not offered for this service.');
        }
        return $mode === 'choice' && $requested === 'video';
    }
}
