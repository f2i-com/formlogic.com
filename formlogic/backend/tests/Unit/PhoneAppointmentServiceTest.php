<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\PhoneAppointmentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PhoneAppointmentServiceTest extends TestCase
{
    private const DESK = 'da5e1208-cdaa-4e9a-bd1a-3885b29d9452';
    private const APP = '711ac0fc-5f67-4dc9-8d22-e8b7213cb367';
    private const MONDAY = '2026-12-21';
    private const BRIEF = "[FormLogic Appointments v1: " . self::DESK . "]\n"
        . "[Appointment app: " . self::APP . "]\n"
        . "[Appointment service: Cut & Colour | 45]\n"
        . "[Appointment hours: 12345 | 09:00 | 17:00 | Australia/Sydney]";

    private static function schedule(array $override = []): array
    {
        return $override + PhoneAppointmentService::parse(self::BRIEF, self::DESK);
    }

    private static function row(array $fields): array
    {
        return ['answers' => $fields + ['date' => self::MONDAY, 'status' => 'confirmed']];
    }

    public function testOnlyTheDeskHeaderSelectsTheApplicationAndService(): void
    {
        $brief = str_replace("\n", "\r\n", self::BRIEF) . "\r\nAsk for the caller's name.\r\n";
        $this->assertSame([
            'app' => self::APP, 'service' => 'Cut & Colour', 'minutes' => 45,
            'days' => '12345', 'start' => '09:00', 'end' => '17:00', 'timezone' => 'Australia/Sydney',
        ], PhoneAppointmentService::parse($brief, self::DESK));
        $this->assertNull(PhoneAppointmentService::parse($brief, self::APP));
        foreach (explode("\n", self::BRIEF) as $line) {
            $this->assertNull(PhoneAppointmentService::parse(self::BRIEF . "\nNote\n" . $line, self::DESK), $line);
            $this->assertNull(PhoneAppointmentService::parse(str_replace($line, '', self::BRIEF), self::DESK), $line);
        }
    }

    private static function selection(string $kind, string $ids): ?array
    {
        return PhoneAppointmentService::parse(self::BRIEF . "\n[Appointment resource: $kind | " . self::APP . " | $ids]", self::DESK);
    }

    #[TestWith(['fl-001-equipment-hire', 'hire', 'asset_3 | - | -'])]
    #[TestWith(['fl-149-practice-room-bookings', 'room', 'room:2 | person_1 | projector_1'])]
    #[TestWith(['fl-149-practice-room-bookings', 'room', '3 | 1 | -'])]
    #[TestWith(['fl-188-community-hall-bookings', 'room', 'annex | group-4 | -'])]
    #[TestWith(['fl-210-recording-studio-mixes', 'room', 'booth | project | -'])]
    #[TestWith(['fl-219-meeting-room-av-checks', 'room', 'large | - | -'])]
    public function testNativeBindingsAreLimitedToTheOwnersSavedResource(string $id, string $kind, string $ids): void
    {
        $cfg = self::selection($kind, $ids);
        $this->assertSame("$kind | " . self::APP . " | $ids", $cfg['resource']);
        $this->assertSame(str_replace(' | -', ' | ', $ids), implode(' | ', $cfg['selection']));
        $this->assertTrue(PhoneAppointmentService::acceptsSelection(['id' => $id], $cfg));
        $this->assertFalse(PhoneAppointmentService::acceptsSelection(['id' => 'other', 'slug' => $id], $cfg));
        $cfg['kind'] = $kind === 'hire' ? 'room' : 'hire';
        $this->assertFalse(PhoneAppointmentService::acceptsSelection(['id' => $id], $cfg));
    }

    public function testIncompleteOrCrossAppInstructionsNeverFallBackToAStaffBooking(): void
    {
        $marker = "\n[Appointment resource: room | " . self::APP . " | a | b | -]";
        foreach ([$marker . $marker, "\nExtra" . $marker, str_replace(self::APP, self::DESK, $marker),
                  str_replace('| a |', '| - |', $marker), substr($marker, 0, -1)] as $broken) {
            $this->assertNull(PhoneAppointmentService::parse(self::BRIEF . $broken, self::DESK));
        }
        $this->assertFalse(PhoneAppointmentService::acceptsSelection(['id' => 'fl-149-practice-room-bookings'], self::selection('room', '1 | - | 2')));
        $this->assertFalse(PhoneAppointmentService::acceptsSelection(['id' => 'fl-210-recording-studio-mixes'], self::selection('room', '1 | 2 | 3')));
        $legacy = ['name' => 'Meeting Room AV Support & Equipment Checks', 'slug' => 'fl-219-meeting-room-av-checks'];
        $meeting = self::selection('room', '1 | - | -');
        $this->assertTrue(PhoneAppointmentService::acceptsSelection($legacy, $meeting));
        $this->assertFalse(PhoneAppointmentService::acceptsSelection($legacy + ['id' => 'formlogic.app.' . self::DESK], $meeting));
    }

    public function testOnlyOverlappingConfirmedPhoneMirrorsCanBeReleasedByNativeCancellation(): void
    {
        $entry = ['time' => '11:00', 'duration_minutes' => '30', 'request_id' => 'slot_' . str_repeat('a', 32), 'source' => 'call'];
        $count = 0;
        $released = static function () use (&$count) { ++$count; return true; };
        $result = static fn(array $row) => PhoneAppointmentService::availability(self::schedule(), self::MONDAY, '11:00', [self::row($row + $entry)], 0, $released);
        $this->assertSame('unavailable', $result(['source' => 'manual']));
        $this->assertSame('unavailable', $result(['status' => 'requested']));
        $this->assertSame('unavailable', $result(['request_id' => '../']));
        $this->assertSame('available', $result(['time' => '10:30']));
        $this->assertSame(0, $count);
        $this->assertSame('available', $result([]));
        $this->assertSame(1, $count);
    }

    public static function badBriefs(): iterable
    {
        yield 'desk cannot be its own destination' => [self::APP, self::DESK];
        yield 'non-hex target' => [self::APP, str_repeat('x', 36)];
        yield 'invalid UUID layout' => [self::APP, str_repeat('-', 36)];
        yield 'single-character label' => ['Cut & Colour', 'x'];
        yield 'long label' => ['Cut & Colour', str_repeat('a', 65)];
        yield 'label not trimmed' => ['Cut & Colour', 'Cut '];
        yield 'label control character' => ['Cut & Colour', "Cut\tColour"];
        yield 'extra separator' => ['Cut & Colour', 'Cut | Colour'];
        yield 'bracket in label' => ['Cut & Colour', 'Hair [short]'];
        yield 'missing duration' => [' | 45]', ']'];
        yield 'too short' => [' | 45]', ' | 9]'];
        yield 'too long' => [' | 45]', ' | 241]'];
        yield 'non-integer' => [' | 45]', ' | 45.5]'];
        yield 'noncanonical duration' => [' | 45]', ' | 045]'];
        yield 'bad weekday number' => ['12345', '01234'];
        yield 'empty week' => ['12345', ''];
        yield 'bad start' => ['09:00', '9:00'];
        yield 'bad end' => ['17:00', '17:60'];
        yield 'end before start' => ['17:00', '08:00'];
        yield 'service longer than opening window' => ['17:00', '09:44'];
        yield 'unknown zone' => ['Australia/Sydney', 'Australia/Not_Real'];
        yield 'numeric offset' => ['Australia/Sydney', '+10:00'];
    }

    #[DataProvider('badBriefs')]
    public function testMalformedSettingsDisableDirectBooking(string $find, string $replacement): void
    {
        $brief = str_replace($find, $replacement, self::BRIEF);
        $this->assertNull(PhoneAppointmentService::parse($brief, self::DESK));
    }

    #[TestWith([10, '09:10'])]
    #[TestWith([240, '13:00'])]
    public function testBoundaryDurationsMayExactlyFillTheOpeningWindow(int $minutes, string $close): void
    {
        $brief = str_replace(['Cut & Colour | 45', '17:00'], ["Café visit | $minutes", $close], self::BRIEF);
        $cfg = PhoneAppointmentService::parse($brief, self::DESK);
        $this->assertSame($minutes, $cfg['minutes']);
        $this->assertSame('available', PhoneAppointmentService::availability($cfg, self::MONDAY, '09:00', [], 0));
        $this->assertSame('unavailable', PhoneAppointmentService::availability($cfg, self::MONDAY, '09:01', [], 0));
    }

    #[TestWith(['2026-02-29', '10:00', 'invalid'])]
    #[TestWith(['2028-02-29', '10:00', 'available'])]
    #[TestWith(['2026-04-31', '10:00', 'invalid'])]
    #[TestWith(['2026-1-01', '10:00', 'invalid'])]
    #[TestWith([self::MONDAY, '9:00', 'invalid'])]
    #[TestWith([self::MONDAY, '24:00', 'invalid'])]
    #[TestWith([self::MONDAY, '12:60', 'invalid'])]
    #[TestWith([self::MONDAY, "14:00\n", 'invalid'])]
    #[TestWith(['2026-12-20', '10:00', 'unavailable'])]
    #[TestWith([self::MONDAY, '08:59', 'unavailable'])]
    #[TestWith([self::MONDAY, '09:00', 'available'])]
    #[TestWith([self::MONDAY, '16:15', 'available'])]
    #[TestWith([self::MONDAY, '16:16', 'unavailable'])]
    public function testLocalDateTimeAndBusinessHours(string $date, string $time, string $expected): void
    {
        $this->assertSame($expected, PhoneAppointmentService::availability(self::schedule(), $date, $time, [], 0));
    }

    public function testTheSameLocalStartCanBePastOrFutureDependingOnTheBusinessZone(): void
    {
        // 09:00 in Sydney is still Sunday in UTC. The local weekday controls opening.
        $start = strtotime('2026-12-20T22:00:00Z');
        $sydney = self::schedule();
        $this->assertSame('available', PhoneAppointmentService::availability($sydney, self::MONDAY, '09:00', [], $start - 1));
        $this->assertSame('unavailable', PhoneAppointmentService::availability($sydney, self::MONDAY, '09:00', [], $start));
        $this->assertSame('unavailable', PhoneAppointmentService::availability($sydney, self::MONDAY, '09:00', [], $start + 1));
        $utc = self::schedule(['timezone' => 'UTC']);
        $this->assertSame('available', PhoneAppointmentService::availability($utc, self::MONDAY, '09:00', [], $start + 1));
    }

    #[TestWith(['Australia/Sydney', '2026-10-04', '01:30', 'available'])]
    #[TestWith(['Australia/Sydney', '2026-10-04', '01:31', 'unavailable'])]
    #[TestWith(['Australia/Sydney', '2026-10-04', '02:15', 'invalid'])]
    #[TestWith(['Australia/Sydney', '2026-10-04', '03:00', 'available'])]
    #[TestWith(['Australia/Sydney', '2026-04-05', '01:31', 'unavailable'])]
    #[TestWith(['Australia/Sydney', '2026-04-05', '02:15', 'unavailable'])]
    #[TestWith(['Australia/Sydney', '2026-04-05', '03:00', 'available'])]
    #[TestWith(['Australia/Lord_Howe', '2026-10-04', '02:15', 'invalid'])]
    #[TestWith(['Australia/Lord_Howe', '2026-10-04', '02:30', 'available'])]
    #[TestWith(['Australia/Lord_Howe', '2026-04-05', '01:30', 'unavailable'])]
    #[TestWith(['Australia/Lord_Howe', '2026-04-05', '02:00', 'available'])]
    public function testSkippedAndRepeatedHoursIncludingHalfHourChanges(string $timezone, string $date, string $time, string $expected): void
    {
        $cfg = self::schedule(['timezone' => $timezone, 'minutes' => 30, 'days' => '7', 'start' => '00:00']);
        $this->assertSame($expected, PhoneAppointmentService::availability($cfg, $date, $time, [], 0));
    }

    #[TestWith(['09:15', 'available'])]
    #[TestWith(['09:16', 'unavailable'])]
    #[TestWith(['10:00', 'unavailable'])]
    #[TestWith(['10:20', 'unavailable'])]
    #[TestWith(['10:59', 'unavailable'])]
    #[TestWith(['11:00', 'available'])]
    #[TestWith(['11:01', 'unavailable'])]
    public function testAppointmentsMayTouchButMayNotOverlap(string $time, string $expected): void
    {
        $day = [
            self::row(['time' => '11:45', 'duration_minutes' => 15, 'status' => 'requested']),
            self::row(['time' => '10:00', 'duration_minutes' => '60', 'service' => 'Another service']),
        ];
        $this->assertSame($expected, PhoneAppointmentService::availability(self::schedule(), self::MONDAY, $time, $day, 0));
    }

    public function testOnlyCancelledAndNoShowEntriesReleaseTime(): void
    {
        $cfg = self::schedule();
        $day = [self::row(['status' => 'cancelled']), self::row(['status' => 'no-show'])];
        $this->assertSame('available', PhoneAppointmentService::availability($cfg, self::MONDAY, '10:00', $day, 0));
        $day[] = self::row(['time' => '10:10', 'duration_minutes' => '10', 'status' => 'pending']);
        $this->assertSame('unavailable', PhoneAppointmentService::availability($cfg, self::MONDAY, '10:00', $day, 0));
    }

    #[TestWith([[]])]
    #[TestWith([['duration_minutes' => '']])]
    #[TestWith([['duration_minutes' => 0]])]
    #[TestWith([['duration_minutes' => -1]])]
    #[TestWith([['duration_minutes' => '30 minutes']])]
    #[TestWith([['duration_minutes' => true]])]
    public function testUnknownFinishingTimeBlocksTheRestOfTheDay(array $duration): void
    {
        $cfg = self::schedule();
        $day = [self::row(['time' => '11:00'] + $duration)];
        $this->assertSame('available', PhoneAppointmentService::availability($cfg, self::MONDAY, '10:15', $day, 0));
        $this->assertSame('unavailable', PhoneAppointmentService::availability($cfg, self::MONDAY, '10:16', $day, 0));
        $this->assertSame('unavailable', PhoneAppointmentService::availability($cfg, self::MONDAY, '16:00', $day, 0));
    }

    public function testMissingStartBlocksTheWholeDayButWrongDayDataCannotBeTrusted(): void
    {
        $cfg = self::schedule();
        foreach ([[], ['time' => ''], ['time' => '25:00']] as $badStart) {
            $this->assertSame('unavailable', PhoneAppointmentService::availability($cfg, self::MONDAY, '09:00', [self::row($badStart)], 0));
        }
        $wrongDay = self::row(['date' => '2026-12-22', 'time' => '11:00', 'duration_minutes' => '20']);
        $this->assertSame('unknown', PhoneAppointmentService::availability($cfg, self::MONDAY, '09:00', [$wrongDay], 0));
        $this->assertSame('unknown', PhoneAppointmentService::availability($cfg, self::MONDAY, '09:00', [['answers' => []]], 0));
    }
}
