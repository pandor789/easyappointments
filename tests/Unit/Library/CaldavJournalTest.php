<?php

namespace Tests\Unit\Library;

use Caldav_journal;
use Tests\TestCase;

class CaldavJournalTest extends TestCase
{
    public function testFingerprintIgnoresBookkeepingAndCasts(): void
    {
        require_once APPPATH . 'libraries/Caldav_journal.php';
        $row = ['id' => 1, 'is_unavailability' => '0', 'start_datetime' => '2027-01-01 10:00:00',
            'end_datetime' => '2027-01-01 10:30:00', 'id_users_provider' => '2', 'notes' => 'test'];
        $cast = array_merge($row, ['id_users_provider' => 2, 'is_unavailability' => false,
            'id_caldav_calendar' => 'uid', 'update_datetime' => '2027-01-01 12:00:00']);
        $this->assertSame(Caldav_journal::localHash($row), Caldav_journal::localHash($cast));
        $cast['notes'] = 'edited';
        $this->assertNotSame(Caldav_journal::localHash($row), Caldav_journal::localHash($cast));
    }

    public function testSourceIdentityIgnoresPasswordButNotAccountOrCalendar(): void
    {
        require_once APPPATH . 'libraries/Caldav_journal.php';
        $settings = ['caldav_url' => 'https://example.org/default/', 'caldav_username' => 'a', 'caldav_password' => 'old'];
        $this->assertSame(Caldav_journal::source($settings), Caldav_journal::source(array_merge($settings, ['caldav_password' => 'new'])));
        $this->assertNotSame(Caldav_journal::source($settings), Caldav_journal::source(array_merge($settings, ['caldav_username' => 'b'])));
        $this->assertNotSame(Caldav_journal::source($settings), Caldav_journal::source(array_merge($settings, ['caldav_url' => 'https://example.org/other/'])));
    }

    public function testBackoffGrowsAndIsBounded(): void
    {
        require_once APPPATH . 'libraries/Caldav_journal.php';
        $this->assertSame(30, Caldav_journal::retryDelay(1));
        $this->assertSame(60, Caldav_journal::retryDelay(2));
        $this->assertSame(3600, Caldav_journal::retryDelay(100));
    }
}
