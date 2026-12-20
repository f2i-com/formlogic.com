<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\NativeAppService;
use FormLogic\Services\NativeAppointmentConflicts as Conflicts;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NativeAppointmentConflictsTest extends TestCase
{
    private PDO $db;
    private NativeAppService $native;
    private const DAY = '2027-02-01';
    private const FITTINGS = ['id' => 'fl-004-costume-hire'];

    protected function setUp(): void
    {
        $this->db = new PDO('sqlite::memory:');
        $this->native = $this->createMock(NativeAppService::class);
        $this->native->method('withDatabase')->with('target', self::isInstanceOf(\Closure::class))
            ->willReturnCallback(fn($target, $use) => $use($this->db));
    }

    private function busy(array $manifest, string $time): bool
    {
        return Conflicts::busy($this->native, 'target', $manifest, self::DAY, $time, 30);
    }

    public function testOnlyExactKnownSchedulesAreRead(): void
    {
        $this->native->expects(self::never())->method('withDatabase');
        foreach ([[], ['id'=>'dog-walking'], ['id'=>'fl-151-barber-walk-in-queue'], ['id'=>'fl-004'],
            ['id'=>'other','name'=>'Photo Booth Hire & Event Templates'], ['name'=>'fl-004-costume-hire']] as $manifest) {
            self::assertFalse(Conflicts::supports($manifest));
            self::assertFalse($this->busy($manifest,'10:00'));
        }
    }

    public function testLegacyRunnerIdsRequireBothNameAndSlug(): void
    {
        $generated = 'formlogic.app.49f18148-29a2-41d1-9608-e3a54c028e1d';
        foreach (['fl-197-photo-booth-hire' => 'Photo Booth Hire & Event Templates',
            'fl-219-meeting-room-av-checks' => 'Meeting Room AV Support & Equipment Checks'] as $slug => $name) {
            self::assertTrue(Conflicts::supports(['id' => $generated, 'slug' => $slug, 'name' => $name]));
            self::assertFalse(Conflicts::supports(['id' => $generated, 'slug' => 'other', 'name' => $name]));
            self::assertFalse(Conflicts::supports(['id' => $generated, 'slug' => $slug, 'name' => 'Other']));
        }
    }

    public function testOnlyRealActiveRowsOnTheDayCount(): void
    {
        $this->db->exec("CREATE TABLE fittings(fitting_date TEXT,start_time TEXT,end_time TEXT,status TEXT,is_demo INTEGER);
            INSERT INTO fittings VALUES ('2027-02-01','10:00','11:00','scheduled',0),
            ('2027-02-01','09:00','16:00','scheduled',1), ('2027-02-01','09:00','16:00','cancelled',0),
            ('2027-02-02','09:00','16:00','scheduled',0); PRAGMA query_only=ON");
        self::assertFalse($this->busy(self::FITTINGS, '09:30'));
        self::assertTrue($this->busy(self::FITTINGS, '09:31'));
        self::assertTrue($this->busy(self::FITTINGS, '10:59'));
        self::assertFalse($this->busy(self::FITTINGS, '11:00'));
    }

    #[TestWith(['fl-162-driving-lesson-packages', 'lessons', 'lesson_date TEXT,start_min INTEGER,end_min INTEGER,travel_buffer_minutes INTEGER', "600,660,15", '11:15'])]
    #[TestWith(['fl-145-home-support-visits', 'visits', 'visit_date TEXT,scheduled_start_at TEXT,scheduled_end_at TEXT', "'2027-02-01T10:00:00Z','2027-02-01T11:00:00Z'", '11:00'])]
    #[TestWith(['fl-226-research-interview-management', 'sessions', 'scheduled_date TEXT,scheduled_time TEXT,duration_minutes INTEGER', "'10:00',75", '11:15'])]
    #[TestWith(['Photo Booth Hire & Event Templates', 'events', 'event_date TEXT,bump_in_min INTEGER,packdown_min INTEGER', "600,690", '11:30'])]
    #[TestWith(['Meeting Room AV Support & Equipment Checks', 'events', 'event_date TEXT,start_time TEXT,end_time TEXT,prep_check_time TEXT', "'10:30','11:00','10:00'", '11:00'])]
    public function testNativeIntervalsIncludePreparationAndTravel(string $id, string $table, string $fields, string $values, string $end): void
    {
        $this->db->exec("CREATE TABLE $table ($fields, status TEXT,is_demo INTEGER);
            INSERT INTO $table VALUES('2027-02-01',$values,'scheduled',0); PRAGMA query_only=ON");
        $manifest = [str_starts_with($id, 'fl-') ? 'id' : 'name' => $id];
        self::assertTrue(Conflicts::supports($manifest));
        self::assertFalse($this->busy($manifest,'09:30'));
        self::assertTrue($this->busy($manifest,'10:00'));
        self::assertTrue($this->busy($manifest,'10:59'));
        self::assertFalse($this->busy($manifest,$end));
    }

    public function testOpenWaitlistSlotsDoNotReserveTimeUntilHeldOrBooked(): void
    {
        $manifest = ['id' => 'fl-141-allied-health-waitlist'];
        $this->db->exec("CREATE TABLE slots(slot_date TEXT,start_time TEXT,duration_minutes INTEGER,status TEXT,is_demo INTEGER);
            INSERT INTO slots VALUES ('2027-02-01','10:00',30,'open',0),
                ('2027-02-01','11:00',30,'held',0), ('2027-02-01','12:00',30,'booked',0); PRAGMA query_only=ON");
        self::assertFalse($this->busy($manifest, '10:00'));
        self::assertTrue($this->busy($manifest, '11:00'));
        self::assertTrue($this->busy($manifest, '12:00'));
    }

    public function testUnexpectedColumnTypeOrDatabaseErrorBlocksTheSlot(): void
    {
        $this->db->exec("CREATE TABLE fittings(fitting_date TEXT,start_time INTEGER,end_time TEXT,status TEXT,is_demo INTEGER)");
        self::assertTrue($this->busy(self::FITTINGS, '09:30'));
        $native = $this->createMock(NativeAppService::class);
        $native->method('withDatabase')->willThrowException(new \RuntimeException('Database unavailable'));
        self::assertTrue(Conflicts::busy($native, 'target', self::FITTINGS, self::DAY, '09:30', 30));
    }

    public function testMissingSchemaViewsAndMalformedTimesNeverOfferAVacancy(): void
    {
        self::assertTrue($this->busy(self::FITTINGS,'11:00'));
        $this->db->exec("CREATE TABLE raw(fitting_date TEXT,start_time TEXT,end_time TEXT,status TEXT,is_demo INTEGER);
            CREATE VIEW fittings AS SELECT * FROM raw");
        self::assertTrue($this->busy(self::FITTINGS,'11:00'));
        $this->db->exec("DROP VIEW fittings; ALTER TABLE raw RENAME TO fittings;
            INSERT INTO fittings VALUES ('2027-02-01','09:30','bad','scheduled',0)");
        self::assertTrue($this->busy(self::FITTINGS,'11:00'));
    }
}
