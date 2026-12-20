<?php defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Protocol-independent business rules for synchronizing calendar events.
 *
 * A missing remote event must be established by a successful, complete read
 * by the calendar connector before passing NULL to this policy.
 */
class Calendar_sync_policy
{
    public const KEEP = 'keep';
    public const REMOVE_BUSY = 'remove_busy';
    public const REVIEW = 'review';

    public static function remote_availability_action(bool $is_unavailability, ?array $event): string
    {
        if ($event === null || strcasecmp((string) ($event['status'] ?? ''), 'CANCELLED') === 0) {
            return $is_unavailability ? self::REMOVE_BUSY : self::REVIEW;
        }

        if ($is_unavailability && strcasecmp((string) ($event['transparency'] ?? ''), 'TRANSPARENT') === 0) {
            return self::REMOVE_BUSY;
        }

        return self::KEEP;
    }
}
