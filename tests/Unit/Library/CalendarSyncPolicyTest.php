<?php

namespace Tests\Unit\Library;

use Calendar_sync_policy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CalendarSyncPolicyTest extends TestCase
{
    #[DataProvider('remoteAvailabilityProvider')]
    public function testRemoteAvailabilityAction(bool $is_unavailability, ?array $event, string $expected): void
    {
        require_once APPPATH . 'libraries/Calendar_sync_policy.php';

        $this->assertSame($expected, Calendar_sync_policy::remote_availability_action($is_unavailability, $event));
    }

    public static function remoteAvailabilityProvider(): array
    {
        return [
            'missing client appointment' => [false, null, 'review'],
            'cancelled client appointment' => [false, ['status' => 'CANCELLED'], 'review'],
            'transparent client appointment' => [false, ['transparency' => 'TRANSPARENT'], 'keep'],
            'confirmed client appointment' => [false, ['status' => 'CONFIRMED'], 'keep'],
            'missing busy period' => [true, null, 'remove_busy'],
            'cancelled busy period' => [true, ['status' => 'cancelled'], 'remove_busy'],
            'transparent busy period' => [true, ['transparency' => 'transparent'], 'remove_busy'],
            'opaque busy period' => [true, ['transparency' => 'OPAQUE'], 'keep'],
        ];
    }
}
