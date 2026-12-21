<?php

declare(strict_types=1);

namespace FormLogic\Services;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Constants\AppPermissions;

/**
 * A single appointment diary per dedicated Aokie desk. The attached form is
 * the diary, including records entered by staff. It does not represent stock,
 * tickets or rental capacity. Resource-specific adapters must also commit to
 * the resource's own calendar before the caller can hear "booked".
 */
final class PhoneAppointmentService
{
    public function __construct(
        private AppService $apps,
        private AppUserService $members,
        private FormService $forms,
        private ResponseService $responses,
        private NativeAppService $native
    ) {}

    private static function ids(array $forms): array
    {
        $ids = [];
        foreach ($forms as $form) {
            $name = $form['settings']['packFormId'] ?? '';
            if (!in_array($name, ['calls', 'appointments', 'receptionist-settings'], true)) continue;
            if (isset($ids[$name]) || $form['formStatus'] === 'archived') return [];
            $ids[$name] = $form['formId'];
        }
        return $ids;
    }

    private function rows(string $form, array $where = [], int $limit = 2): array
    {
        return $this->responses->getFormResponses($form, ['answersEq' => $where, 'limit' => $limit]);
    }

    /** The owner-approved settings, never the caller's prompt, select the destination. */
    public static function parse(string $text, string $desk): ?array
    {
        $text = trim(str_replace("\r\n", "\n", $text));
        foreach (['[FormLogic Appointments v1:', '[Appointment app:', '[Appointment service:', '[Appointment hours:'] as $marker) {
            if (substr_count($text, $marker) !== 1) return null;
        }
        $lines = explode("\n", $text, 6);
        if (($lines[0] ?? null) !== '[FormLogic Appointments v1: ' . $desk . ']' ||
            !preg_match('/^\[Appointment app: ([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})\]$/D', $lines[1] ?? '', $target) ||
            !preg_match('/^\[Appointment service: ([^\p{C}\[\]|]{2,64}) \| ([1-9][0-9]{1,2})\]$/uD', $lines[2] ?? '', $service) ||
            !preg_match('~^\[Appointment hours: ([1-7]{1,7}) \| (\d\d:\d\d) \| (\d\d:\d\d) \| ([A-Za-z_0-9/+-]{1,64})\]$~D', $lines[3] ?? '', $hours) ||
            trim($service[1]) !== $service[1] || (int)$service[2] > 240 || $target[1] === $desk ||
            !in_array($hours[4], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) ||
            self::clock($hours[2]) === null || self::clock($hours[3]) === null ||
            self::clock($hours[3]) - self::clock($hours[2]) < (int)$service[2]) return null;
        $config = ['app' => $target[1], 'service' => $service[1], 'minutes' => (int)$service[2],
            'days' => $hours[1], 'start' => $hours[2], 'end' => $hours[3], 'timezone' => $hours[4]];
        // Fail closed on incomplete or duplicate resource lines. In particular
        // never turn a failed reservation into an ordinary staff appointment.
        if (str_contains($text, '[Appointment resource')) {
            if (substr_count($text, '[Appointment resource') !== 1 ||
                !preg_match('/^\[Appointment resource: ((hire|room) \| ([a-f0-9-]{36}) \| ([\w.:-]{1,96}) \| ([\w.:-]{1,96}) \| ([\w.:-]{1,96}))\]$/D', $lines[4] ?? '', $m) ||
                $m[3] !== $target[1] || $m[4] === '-') return null;
            $config['resource'] = $m[1];
            $config['kind'] = $m[2];
            $config['selection'] = ['resource_id' => $m[4], 'account_id' => $m[5] === '-' ? '' : $m[5],
                'extra_id' => $m[6] === '-' ? '' : $m[6]];
        }
        return $config;
    }

    public static function acceptsSelection(array $manifest, array $cfg): bool
    {
        $id = $manifest['id'] ?? '';
        // FL-219 shipped before manifest IDs were required.
        if (($id === '' || $id === 'formlogic.app.' . $cfg['app']) &&
            ($manifest['name'] ?? '') === 'Meeting Room AV Support & Equipment Checks' &&
            ($manifest['slug'] ?? '') === 'fl-219-meeting-room-av-checks') $id = $manifest['slug'];
        $room = $cfg['kind'] === 'room';
        $account = $cfg['selection']['account_id'] !== '';
        $extra = $cfg['selection']['extra_id'] !== '';
        return match ($id) {
            'fl-001-equipment-hire' => $cfg['kind'] === 'hire' && !$account && !$extra,
            'fl-149-practice-room-bookings' => $room && $account,
            'fl-188-community-hall-bookings', 'fl-210-recording-studio-mixes' => $room && $account && !$extra,
            'fl-219-meeting-room-av-checks' => $room && !$account && !$extra,
            default => false,
        };
    }

    private static function clock(mixed $time): ?int
    {
        if (!is_string($time) || !preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/D', $time, $m)) return null;
        return (int)$m[1] * 60 + (int)$m[2];
    }

    public static function availability(array $cfg, string $date, string $time, array $day, ?int $now = null, ?callable $released = null): string
    {
        $start = self::clock($time);
        if ($start === null || !preg_match('/^\d{4}-\d\d-\d\d$/D', $date)) return 'invalid';
        $zone = new DateTimeZone($cfg['timezone']);
        $local = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date $time", $zone);
        if (!$local || $local->format('Y-m-d H:i') !== "$date $time") return 'invalid';
        $stamp = $local->getTimestamp();
        if ($stamp <= ($now ?? time())) return 'unavailable';
        $end = $start + $cfg['minutes'];
        if (!str_contains($cfg['days'], $local->format('N')) || $time < $cfg['start'] ||
            $end > self::clock($cfg['end'])) return 'unavailable';
        // Decline appointments which cross or fall in a skipped/repeated hour.
        $transitions = $zone->getTransitions($stamp - 86400, $stamp + 86400);
        $offset = null;
        foreach ($transitions ?: [] as $change) {
            if ($offset !== null) {
                $lo = $change['ts'] + min($offset, $change['offset']);
                $hi = $change['ts'] + max($offset, $change['offset']);
                $wall = $stamp + $local->getOffset();
                if ($wall < $hi && $wall + 60 * $cfg['minutes'] > $lo) return 'unavailable';
            }
            $offset = $change['offset'];
        }
        foreach ($day as $row) {
            $a = $row['answers'] ?? [];
            if (($a['date'] ?? null) !== $date) return 'unknown';
            if (in_array($a['status'] ?? '', ['cancelled', 'no-show'], true)) continue;
            $other = self::clock($a['time'] ?? '');
            // A date-only request or legacy record with no known finish time
            // needs review. Never assume a short duration and sell that time.
            if ($other === null) return 'unavailable';
            $length = $a['duration_minutes'] ?? null;
            $duration = is_string($length) || is_int($length) ? filter_var($length, FILTER_VALIDATE_INT) : false;
            $until = $duration && $duration > 0 ? $other + $duration : 1440;
            if ($other < $end && $start < $until) {
                if ($released && ($a['source'] ?? '') === 'call' && ($a['status'] ?? '') === 'confirmed'
                    && is_string($a['request_id'] ?? null) && preg_match('/^slot_[a-f0-9]{32}$/D', $a['request_id'])
                    && $released($a)) continue;
                return 'unavailable';
            }
        }
        return 'available';
    }

    private function nativeRequest(string $target, string $user, string $action, array $payload = []): array
    {
        $result = $this->native->containerRequest($target, [
            'method' => $payload ? 'POST' : 'GET', 'path' => '/api/aokie/' . $action, 'query' => '',
            'headers' => (object)['content-type' => 'application/json'],
            'bodyBase64' => $payload ? base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)) : '',
        ], ['formlogic' => ['appId' => $target, 'userId' => $user, 'roleId' => 'owner']]);
        $data = json_decode((string)base64_decode($result['bodyBase64'], true), true, 32, JSON_THROW_ON_ERROR);
        return [$result['status'], $data];
    }

    public function handle(array $desk, string $user, array $q, callable $submit): array
    {
        $disabled = ['status' => 'disabled'];
        $unknown = ['status' => 'unknown'];
        if (!$user || $user !== ($desk['ownerId'] ?? null) || ($desk['settings']['aokieWorkspace'] ?? false) !== true ||
            $desk['status'] === 'archived' || NativeAppService::hasSandboxRootOverrides()) return $disabled;
        $ids = self::ids($this->apps->getAppForms($desk['id']));
        if (count($ids) !== 3) return $disabled;
        $form = $ids['appointments'];
        foreach ($ids as $id) {
            if (!$this->members->hasPermission($desk['id'], $user, AppPermissions::VIEW_ALL_RESPONSES, $id)) return $disabled;
        }
        if (!$this->members->hasPermission($desk['id'], $user, AppPermissions::SUBMIT_RESPONSES, $form)) return $disabled;
        $fields = $this->forms->getForm($form)['fields'] ?? [];
        if (!in_array('duration_minutes', array_column($fields, 'id'), true)) return $disabled;
        $lock = $this->responses->acquireFormLock($form, 2);
        if ($lock === null) return $unknown;
        try {
            $rows = $this->rows($ids['receptionist-settings']);
            $settings = $rows[0]['answers'] ?? [];
            if (count($rows) !== 1 || ($settings['active'] ?? '') !== 'yes' || ($settings['call_route'] ?? '') !== 'oaiy' ||
                !empty($settings['order_app_id'])) return $disabled;
            $brief = (string)($settings['instructions'] ?? '');
            if (str_contains($brief, '[FormLogic Review only v1]')) return $disabled;
            $cfg = self::parse($brief, $desk['id']);
            if (!$cfg || ($q['deskId'] ?? '') !== $desk['id']) return $disabled;
            $target = $cfg['app'];
            $app = $this->apps->getApp($target);
            if (!$app || $app['ownerId'] !== $user || $app['status'] === 'archived' || !empty($app['settings']['aokieWorkspace'])) return $disabled;
            $shared = self::ids($this->apps->getAppForms($target));
            foreach (['appointments', 'calls'] as $name) {
                if (($shared[$name] ?? '') !== $ids[$name]) return $disabled;
            }
            $manifest = $this->native->installedManifest($target);
            if (!$manifest || in_array($manifest['id'] ?? '', ['food-orders', 'dog-walking'], true)) return $disabled;
            $barber = ($manifest['id'] ?? '') === 'fl-151-barber-walk-in-queue';
            $resource = isset($cfg['resource']);
            if (($q['resource'] ?? null) !== ($cfg['resource'] ?? null) ||
                ($resource && !self::acceptsSelection($manifest, $cfg))) return $disabled;
            $direct = $barber || $resource;
            $op = $q['operation'] ?? '';
            $date = $q['date'] ?? null;
            $time = $q['time'] ?? null;
            $call = $q['callId'] ?? null;
            $from = $q['from'] ?? null;
            $at = is_string($q['at'] ?? null) ? strtotime($q['at']) : false;
            if (!in_array($op, ['check', 'book'], true) || !is_string($date) || !is_string($time) ||
                !is_string($call) || !preg_match('/^[\w-]{1,128}$/D', $call) ||
                !is_string($from) || !preg_match('/^\+?\d[\d ()-]{4,24}$/D', $from) ||
                !$at || $at > time() + 1 || time() - $at > 12 ||
                ($q['service'] ?? null) !== $cfg['service'] || ($q['minutes'] ?? null) !== $cfg['minutes']) return ['status' => 'invalid'];
            $calls = $this->rows($ids['calls'], ['call_id' => $call]);
            $a = $calls[0]['answers'] ?? [];
            if (count($calls) !== 1 || ($a['call_id'] ?? null) !== $call || !empty($a['ended_at']) ||
                !in_array($a['status'] ?? null, ['incoming', 'answered'], true) || ($a['caller_phone'] ?? null) !== $from) return $disabled;

            $slot = ['date' => $date, 'time' => $time, 'service' => $cfg['service'], 'minutes' => $cfg['minutes']] + ($cfg['selection'] ?? []);
            $prior = $this->rows($form, ['call_id' => $call]);
            $book = $op === 'book';
            if ($book) {
                $request = $q['requestId'] ?? null;
                $name = $q['callerName'] ?? null;
                $notes = $q['notes'] ?? '';
                if (!is_string($request) || !preg_match('/^slot_[a-f0-9]{32}$/D', $request) ||
                    !is_string($name) || !$name || trim($name) !== $name || mb_strlen($name) > 100 ||
                    !is_string($notes) || mb_strlen($notes) > 500 || preg_match('/[\p{C}]/u', $name . $notes) ||
                    !is_int($q['agreementTurn'] ?? null) || $q['agreementTurn'] < 1) return ['status' => 'invalid'];
                $answers = ['caller_name' => $name, 'phone' => $from, 'source' => 'call', 'call_id' => $call,
                    'request_id' => $request, 'date' => $date, 'time' => $time, 'service' => $cfg['service'],
                    'duration_minutes' => (string)$cfg['minutes'], 'status' => 'confirmed', 'notes' => $notes];
            }
            if ($prior) {
                if (!$book || count($prior) !== 1 || !self::matches($prior[0]['answers'] ?? [], $answers)) return $unknown;
                if ($direct && !$this->nativeSaved($target, $user, $request, $slot, $answers)) return $unknown;
                return ['status' => 'booked'];
            }

            $day = $this->rows($form, ['date' => $date], 200);
            if (count($day) >= 200) return $unknown;
            // Only a matching native cancellation can release an overlapping
            // phone mirror. Manual holds and uncertain records stay blocking.
            $released = null;
            if ($direct) {
                $released = function (array $row) use ($target, $user): bool {
                    return $this->nativeCancelled($target, $user, $row);
                };
            }
            $status = self::availability($cfg, $date, $time, $day, null, $released);
            if ($status !== 'available') return ['status' => $status];
            if (!$direct && NativeAppointmentConflicts::busy($this->native, $target, $manifest, $date, $time, $cfg['minutes'])) {
                return ['status' => 'unavailable'];
            }
            $revision = hash('sha256', $brief);
            $occupied = false;
            if ($direct) {
                [$code, $check] = $this->nativeRequest($target, $user, 'availability', $slot);
                if ($code !== 200 || !is_int($check['settings_version'] ?? null) || ($check['timezone'] ?? '') !== $cfg['timezone']) return $unknown;
                if (($check['reason'] ?? '') === 'disabled') return $disabled;
                $occupied = ($check['available'] ?? false) !== true;
                if ($occupied && !$book) return ['status' => 'unavailable'];
                $revision .= '-' . $check['settings_version'];
            }
            if (!$book) return ['status' => 'available', 'revision' => $revision];
            if (($q['revision'] ?? '') !== $revision || time() - $at > 11) return $unknown;
            if ($direct) {
                $payload = $slot + ['settings_version' => $check['settings_version'], 'source_id' => $request,
                    'caller_name' => $name, 'phone' => $from, 'notes' => $notes];
                // A previous attempt may have saved the native reservation
                // and failed before submitting its diary mirror. Never issue
                // a new reservation for an occupied slot on retry.
                if (!$occupied) {
                    try {
                        [$code] = $this->nativeRequest($target, $user, 'book', $payload);
                        $occupied = $code === 409;
                    } catch (\Throwable) { /* Resolve ambiguous saves by reading the app's own record. */ }
                }
                if (!$this->nativeSaved($target, $user, $request, $slot, $answers)) {
                    return $occupied ? ['status' => 'unavailable'] : $unknown;
                }
            }
            $result = $submit($form, $answers, 'phone-slot-' . $call);
            $saved = $result['payload']['response']['id'] ?? null;
            if (is_string($saved) && self::matches($this->responses->getResponse($form, $saved)['answers'] ?? [], $answers)) {
                return ['status' => 'booked'];
            }
            return $unknown;
        } finally {
            $this->responses->releaseFormLock($lock);
        }
    }

    private function nativeCancelled(string $target, string $user, array $row): bool
    {
        [$code, $result] = $this->nativeRequest($target, $user, 'booking/' . $row['request_id']);
        $booking = $result['booking'] ?? null;
        if ($code !== 200 || !is_array($booking) || empty($booking['id'])) return false;
        return self::matches($booking, [
            'source_id' => $row['request_id'], 'status' => 'cancelled', 'date' => $row['date'],
            'time' => $row['time'], 'minutes' => $row['duration_minutes'] ?? null,
            'service' => $row['service'] ?? null, 'phone' => $row['phone'] ?? null,
            'caller_name' => $row['caller_name'] ?? null,
        ]);
    }

    private function nativeSaved(string $target, string $user, string $request, array $slot, array $answers): bool
    {
        [$code, $result] = $this->nativeRequest($target, $user, 'booking/' . $request);
        $booking = $result['booking'] ?? null;
        if ($code !== 200 || !is_array($booking) || empty($booking['id']) ||
            array_diff_key($slot, $booking)) return false;
        return self::matches($booking, $slot + [
            'source_id' => $request, 'status' => 'confirmed', 'caller_name' => $answers['caller_name'],
            'phone' => $answers['phone'], 'notes' => $answers['notes'],
        ]);
    }

    private static function matches(array $record, array $expected): bool
    {
        foreach ($expected as $key => $value) {
            $field = $record[$key] ?? '';
            if (!is_scalar($field) || (string)$field !== (string)$value) return false;
        }
        return true;
    }
}
