<?php

declare(strict_types=1);

namespace FormLogic\Services;

use PDO;
use Throwable;

/**
 * Read one day of actual commitments from the native app. This can veto a
 * proposed appointment. It never allocates resources or changes a schedule.
 */
final class NativeAppointmentConflicts
{
    // Table, date, start, end (or duration), optional buffer or status columns.
    // Grooming includes bath through styling, interpreting includes travel,
    // and booth hire includes bump-in through packdown. Only the two legacy
    // manifests without IDs are selected by their exact name.
    private const SCHEDULES = [
        'fl-004-costume-hire' => ['fittings', 'fitting_date', 'start_time', 'end_time'],
        'fl-036-loading-dock-appointments' => ['bookings', 'booking_date', 'start_min', 'end_min'],
        'fl-041-car-detailing-bookings' => ['bookings', 'booking_date', 'start_minute', 'end_minute'],
        'fl-043-vehicle-sales-enquiries' => ['drives', 'drive_date', 'start_min', 'end_min'],
        'fl-056-open-home-follow-up' => ['inspections', 'inspection_date', 'start_time', 'end_time'],
        'fl-063-guided-tour-departures' => ['departures', 'departure_date', 'start_time', 'end_time'],
        'fl-067-group-retreat-planner' => ['sessions', 'session_date', 'start_time', 'end_time'],
        'fl-132-pet-grooming-styles' => ['appointments', 'booking_date', 'bath_start_min', 'groom_end_min'],
        'fl-133-horse-riding-lessons' => ['lessons', 'lesson_date', 'start_min', 'end_min'],
        'fl-141-allied-health-waitlist' => ['slots', 'slot_date', 'start_time', 'duration_minutes'],
        'fl-145-home-support-visits' => ['visits', 'visit_date', 'scheduled_start_at', 'scheduled_end_at'],
        'fl-146-interpreter-health-bookings' => ['bookings', 'session_date', 'effective_start_min', 'effective_end_min'],
        'fl-152-nail-art-design-quotes' => ['appointments', 'appointment_date', 'start_time', 'end_time'],
        'fl-154-tattoo-enquiries-deposits' => ['sessions', 'session_date', 'start_min', 'end_min'],
        'fl-157-spa-packages-vouchers' => ['bookings', 'booking_date', 'start_time', 'duration_minutes'],
        'fl-160-made-to-measure-suits' => ['fittings', 'fitting_date', 'start_time', 'duration_min'],
        'fl-161-dance-school-costumes' => ['rehearsals', 'rehearsal_date', 'start_time', 'end_time'],
        'fl-162-driving-lesson-packages' => ['lessons', 'lesson_date', 'start_min', 'end_min', 'travel_buffer_minutes'],
        'fl-166-exam-invigilation-seating' => ['sessions', 'exam_date', 'start_min', 'end_min'],
        'fl-169-short-course-waitlists' => ['sessions', 'session_date', 'start_time', 'duration_min'],
        'fl-175-martial-arts-grading' => ['gradings', 'grading_date', 'start_time', 'end_time'],
        'fl-188-community-hall-bookings' => ['sessions', 'session_date', 'start_min', 'end_min'],
        'fl-190-community-radio-roster' => ['slots', 'broadcast_date', 'start_time', 'end_time'],
        'fl-194-stage-crew-cues' => ['calls', 'call_date', 'call_time', 'duration_min', 'ack_status'],
        'fl-195-conference-programme' => ['sessions', 'session_date', 'start_min', 'end_min'],
        'fl-196-party-entertainment' => ['bookings', 'party_date', 'start_min', 'end_min', 'setup_mins', 'packdown_mins'],
        'Photo Booth Hire & Event Templates' => ['events', 'event_date', 'bump_in_min', 'packdown_min'],
        'fl-200-escape-room-sessions' => ['sessions', 'session_date', 'start_min', 'end_min'],
        'fl-210-recording-studio-mixes' => ['sessions', 'session_date', 'start_time', 'end_time'],
        'Meeting Room AV Support & Equipment Checks' => ['events', 'event_date', 'start_time', 'end_time', 'prep_check_time'],
        'fl-226-research-interview-management' => ['sessions', 'scheduled_date', 'scheduled_time', 'duration_minutes'],
        'fl-230-induction-mentoring-programmes' => ['meetings', 'scheduled_date', 'scheduled_time', 'duration_mins', 'attendance_status'],
        'fl-245-appointment-cancellation-waitlist' => ['bookings', 'slot_date', 'start_time', 'end_time'],
    ];

    private static function schedule(array $manifest): ?array
    {
        $id = $manifest['id'] ?? null;
        // The native runner assigns an installation-specific ID to legacy
        // packages. Require the original slug and name in this case.
        if (is_string($id) && preg_match('/^formlogic\.app\.[a-f0-9-]{36}$/D', $id)) {
            $legacy = match ($manifest['slug'] ?? '') {
                'fl-197-photo-booth-hire' => 'Photo Booth Hire & Event Templates',
                'fl-219-meeting-room-av-checks' => 'Meeting Room AV Support & Equipment Checks',
                default => null,
            };
            return $legacy && ($manifest['name'] ?? null) === $legacy ? self::SCHEDULES[$legacy] : null;
        }
        if ($id === null) {
            $id = $manifest['name'] ?? null;
            if (!is_string($id) || str_starts_with($id, 'fl-')) return null;
        } elseif (!is_string($id) || !str_starts_with($id, 'fl-')) {
            return null;
        }
        return self::SCHEDULES[$id] ?? null;
    }

    public static function supports(array $manifest): bool
    {
        return self::schedule($manifest) !== null;
    }

    private static function minute(mixed $value, string $date, bool $end = false): ?int
    {
        if (is_int($value)) return $value >= 0 && $value <= 1440 ? $value : null;
        if (!is_string($value)) return null;
        // Home Support stores the displayed visit date and clock together.
        if ($date !== '') {
            if (!str_starts_with($value, $date) || !preg_match('/^T(\d\d:\d\d):([0-5]\d)Z$/D', substr($value, 10), $iso)) return null;
            $value = $iso[1];
            $round = $end && $iso[2] !== '00' ? 1 : 0;
        }
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $value, $m)) return null;
        return (int)$m[1] * 60 + (int)$m[2] + ($round ?? 0);
    }

    public static function busy(NativeAppService $native, string $target, array $manifest, string $date, string $time, int $minutes): bool
    {
        $schedule = self::schedule($manifest);
        if (!$schedule) return false;
        $start = self::minute($time, '');
        if ($start === null || strlen($time) !== 5 || $minutes < 1 || $start + $minutes > 1440 ||
            !preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return true;
        }
        try {
            return $native->withDatabase($target, static function (PDO $db) use ($schedule, $date, $start, $minutes): bool {
                // Every identifier comes from SCHEDULES. Require an ordinary
                // table with the original column types, never a view.
                [$table, $day, $from, $to] = $schedule;
                $columns = [...array_slice($schedule, 2), 'status', 'is_demo'];
                $types = $db->query("SELECT c.name, c.type FROM pragma_table_list t
                    JOIN pragma_table_xinfo(t.name, 'main') c
                    WHERE t.schema='main' AND t.type='table' AND t.name='$table' AND c.hidden=0")->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach ([$day, ...$columns] as $field) {
                    $integer = $field === 'is_demo' || preg_match('/_(?:min|mins|minute|minutes)$/D', $field);
                    if (($types[$field] ?? '') !== ($integer ? 'INTEGER' : 'TEXT')) return true;
                }
                $query = $db->prepare('SELECT ' . implode(',', $columns) . " FROM main.$table
                    WHERE $day = ? AND is_demo IS NOT 1 AND COALESCE(status,'') NOT IN
                    ('cancelled','cancelled_vehicle_sold','archived','rescheduled','no_show','declined','released','draft','completed')
                    LIMIT 201");
                $query->execute([$date]);
                $count = 0;
                $visitDay = $from === 'scheduled_start_at' ? $date : '';
                while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                    if (++$count > 200 || $row['is_demo'] !== 0 || !$row['status']) return true;
                    // A vacant waitlist opening is not an appointment.
                    if (($table === 'slots' && $row['status'] === 'open') ||
                        ($row['ack_status'] ?? '') === 'declined' ||
                        in_array($row['attendance_status'] ?? '', ['cancelled','rescheduled','no_show'], true)) continue;
                    $a = self::minute($row[$from], $visitDay);
                    if ($a === null) return true;
                    if (str_starts_with($to, 'duration_')) {
                        if (!is_int($row[$to]) || $row[$to] <= 0 || $row[$to] > 1440) return true;
                        $b = $a + $row[$to];
                    } else {
                        $b = self::minute($row[$to], $visitDay, true);
                    }
                    if ($b === null || $b <= $a || $b > 1440) return true;
                    if (($row['prep_check_time'] ?? '') !== '') {
                        $prep = self::minute($row['prep_check_time'], '');
                        if ($prep === null || $prep > $a) return true;
                        $a = $prep;
                    }
                    foreach (['setup_mins','packdown_mins','travel_buffer_minutes'] as $buffer) {
                        if (!array_key_exists($buffer, $row)) continue;
                        $length = $row[$buffer];
                        if (!is_int($length) || $length < 0 || $length > 1440) return true;
                        if ($buffer === 'setup_mins') $a -= $length;
                        else $b += $length;
                    }
                    if ($a < $start + $minutes && $start < $b) return true;
                }
                return false;
            }) !== false;
        } catch (Throwable) {
            // Missing app, unavailable database or changed schema. No customer
            // details or backend errors are returned to the caller.
            return true;
        }
    }
}
