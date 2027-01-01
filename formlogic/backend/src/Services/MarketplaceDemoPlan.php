<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Support\Environment;

/** Only provision an internal, disposable template. Pack prices and installed ledgers never enter this path. */
final class MarketplaceDemoPlan
{
    private const QUARRY = 'fl-112-quarry-weighbridge-dockets';
    /** Minimum native sample rows from the reviewed pilot schemas. Not a claim of a live connection. */
    private const PILOTS = [
        'fl-111-mine-shift-handover' => ['actions' => 4],
        self::QUARRY => ['dockets' => 5],
        'fl-113-mining-component-rebuilds' => ['machines' => 2, 'rebuilds' => 1],
        'fl-115-ore-stockpile-reconciliation' => ['piles' => 5, 'movements' => 7],
        'fl-116-haul-road-maintenance' => ['sections' => 3, 'requests' => 5, 'work_orders' => 1],
        'fl-117-heavy-equipment-standby' => ['assets' => 4, 'events' => 6],
    ];
    /** These setup handlers require the local trading name before their sample loader can run. */
    private const NAME_FIELDS = [
        'fl-001-equipment-hire' => 'depot_name',
        'fl-024-concrete-pour-bookings' => 'company_name',
        'fl-032-skip-bin-hire' => 'company_name',
        'fl-040-freight-damage-claims' => 'company_name',
        'fl-047-marina-berth-allocation' => 'marina_name',
        'fl-054-physical-key-register' => 'office_name',
        'fl-125-environmental-sample-custody' => 'org_name',
        'fl-153-mobile-wedding-beauty' => 'organisation_name',
        'fl-226-research-interview-management' => 'organisation_name',
        'fl-234-timesheet-project-allocation' => 'organisation_name',
    ];
    /** Check the initial settings revision on a freshly installed, unpublished template only. */
    private const FIRST_VERSION = [
        'fl-186-community-garden-plots' => 1,
        'fl-191-wedding-seating-guests' => 1,
        'fl-193-live-music-bookings' => 1,
        'fl-202-photography-selections' => 1,
        'fl-209-advertising-insertion-orders' => 1,
        'fl-215-computer-deployment-handover' => 1,
        'fl-222-legal-intake-conflict-review' => 1,
        'fl-223-translation-bilingual-delivery' => 1,
        'fl-228-interior-furniture-procurement' => 1,
        'fl-235-new-starter-desk-access' => 1,
        'fl-245-appointment-cancellation-waitlist' => 1,
    ];
    // These seeders populate operational settings (bin sizes, service zones,
    // carrier lists, dock and berth dimensions) only on an empty workspace.
    private const SELF_CONFIGURING = [
        'fl-032-skip-bin-hire', 'fl-036-loading-dock-appointments',
        'fl-040-freight-damage-claims', 'fl-047-marina-berth-allocation',
    ];
    // Creating live resources before their samples are loaded can leave the
    // first screen on an empty live schedule. Use the apps' wizard option.
    private const WIZARD_SAMPLE = [
        'fl-130-appliance-reuse-donation', 'fl-197-photo-booth-hire',
        'fl-219-meeting-room-av-checks', 'fl-231-staff-rostering-swaps', 'fl-239-work-vehicle-pool',
    ];
    private const QUARRY_DEFAULTS = [
        'currency' => 'AUD', 'locale' => 'en-AU', 'timezone' => 'Australia/Sydney',
        'units' => 't', 'dateFormat' => 'DD/MM/YYYY',
    ];

    /** Names a browser may still give a time zone, and today's for it. */
    private const ZONES_RENAMED = [
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires', 'America/Catamarca' => 'America/Argentina/Catamarca',
        'America/Cordoba' => 'America/Argentina/Cordoba', 'America/Godthab' => 'America/Nuuk',
        'America/Indianapolis' => 'America/Indiana/Indianapolis', 'America/Jujuy' => 'America/Argentina/Jujuy',
        'America/Louisville' => 'America/Kentucky/Louisville', 'America/Mendoza' => 'America/Argentina/Mendoza',
        'Asia/Calcutta' => 'Asia/Kolkata', 'Asia/Katmandu' => 'Asia/Kathmandu', 'Asia/Rangoon' => 'Asia/Yangon',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh', 'Atlantic/Faeroe' => 'Atlantic/Faroe', 'Europe/Kiev' => 'Europe/Kyiv',
        'Pacific/Enderbury' => 'Pacific/Kanton', 'Pacific/Ponape' => 'Pacific/Pohnpei', 'Pacific/Truk' => 'Pacific/Chuuk',
    ];

    /** @param array<string, string> $defaults @param array<string, int> $expectedRows */
    private function __construct(
        public readonly array $defaults,
        public readonly string $seed,
        public readonly array $expectedRows,
        private readonly ?string $nameField,
        private readonly ?int $setupVersion,
        public readonly string $setupPath,
        public readonly bool $wizardSample,
        public readonly bool $sessionSample,
        private readonly bool $seedApplianceCategories,
        private readonly bool $skipPhotoBoothStarterKits,
        private readonly bool $zoneIsSet,
    ) {}

    public static function fromPack(string $slug, ?string $archive): self
    {
        $meta = [];
        if ($archive !== null) {
            $path = dirname($archive) . '/pack.json';
            if (is_file($path) && !is_link($path)) {
                $meta = json_decode((string) file_get_contents($path), true);
                if (!is_array($meta)) throw new MarketplaceDemoFailure('configuration');
            }
        }
        $operator = Environment::nonEmpty('MARKETPLACE_DEMO_DEFAULTS');
        $options = $operator === null ? [] : json_decode($operator, true);
        if (!is_array($options) || (isset($meta['demo']) && !is_array($meta['demo']))) {
            throw new MarketplaceDemoFailure('configuration');
        }
        return self::resolve($slug, $meta['demo'] ?? [], $options);
    }

    /** @param array<string,mixed> $demo @param array<string,mixed> $operator */
    public static function resolve(string $slug, array $demo = [], array $operator = []): self
    {
        $quarry = $slug === self::QUARRY;
        $declared = $demo['defaults'] ?? [];
        if (!is_array($declared)) throw new MarketplaceDemoFailure('configuration');
        $set = $declared + ($quarry ? self::QUARRY_DEFAULTS : []) + $operator;
        $defaults = $set + ['currency' => 'USD', 'timezone' => 'UTC'];
        foreach ($defaults as $key => $value) {
            if (!is_string($value) || !match ($key) {
                'currency' => in_array($value, ['AUD','NZD','USD','GBP','EUR','CAD','SGD','JPY','INR','CHF','ZAR'], true),
                'timezone' => in_array($value, \DateTimeZone::listIdentifiers(), true),
                'locale' => preg_match('/^[a-z]{2,3}(?:-[A-Z][a-z]{3})?(?:-[A-Z]{2})?$/D', $value) === 1,
                'units' => in_array($value, ['t','kg','lb','metric','imperial'], true),
                'dateFormat' => in_array($value, ['DD/MM/YYYY','MM/DD/YYYY','YYYY-MM-DD'], true),
                default => false,
            }) throw new MarketplaceDemoFailure('configuration');
        }
        $seed = $demo['seed'] ?? (isset(self::PILOTS[$slug]) ? 'required' : 'optional');
        $expectedRows = $demo['expectedRows'] ?? ($seed === 'required' ? (self::PILOTS[$slug] ?? []) : []);
        if (!in_array($seed, ['required','empty','optional'], true) || !is_array($expectedRows)
            || count($expectedRows) > 16 || ($seed === 'required') !== ($expectedRows !== [])) {
            throw new MarketplaceDemoFailure('configuration');
        }
        foreach ($expectedRows as $table => $rows) {
            if (!is_string($table) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,62}$/D', $table)
                || str_starts_with(strtolower($table), 'sqlite_') || !is_int($rows) || $rows < 1 || $rows > 100000) {
                throw new MarketplaceDemoFailure('configuration');
            }
        }
        $sampleFirst = $seed === 'optional' && !$operator && !$declared && in_array($slug, self::SELF_CONFIGURING, true);
        $wizardSample = $seed === 'optional' && in_array($slug, self::WIZARD_SAMPLE, true);
        ksort($defaults);
        ksort($expectedRows);
        return new self(
            $defaults, $seed, $expectedRows, self::NAME_FIELDS[$slug] ?? null, self::FIRST_VERSION[$slug] ?? null,
            $sampleFirst ? '/api/demo/load' : ($slug === 'fl-248-branch-opening-checklists' ? '/api/setup/complete' : '/api/setup'),
            $wizardSample, $slug === 'fl-149-practice-room-bookings' && $seed !== 'empty',
            $wizardSample && $slug === 'fl-130-appliance-reuse-donation',
            $wizardSample && $slug === 'fl-197-photo-booth-hire',
            isset($set['timezone']),
        );
    }

    /**
     * The same plan in the visitor's time zone: an app that keeps one for the business counts its
     * days and hours by it, and in UTC an Australian morning was yesterday evening. A zone the pack
     * or this site names stays. Only for a visitor's copy: the shared template is one for everybody.
     */
    public function forZone(?string $said): self
    {
        if ($this->zoneIsSet || $said === null) return $this;
        foreach ([$said, self::ZONES_RENAMED[$said] ?? ''] as $zone) {
            if (!in_array($zone, \DateTimeZone::listIdentifiers(), true)) continue;
            return new self(
                ['timezone' => $zone] + $this->defaults, $this->seed, $this->expectedRows, $this->nameField, $this->setupVersion,
                $this->setupPath, $this->wizardSample, $this->sessionSample, $this->seedApplianceCategories,
                $this->skipPhotoBoothStarterKits, $this->zoneIsSet,
            );
        }
        return $this;
    }

    public function revision(): string
    {
        if ($this->sessionSample) {
            // The shared template now contains setup only. Leave prior sessions intact.
            return ':session-sample-v1:' . hash('sha256', json_encode([$this->defaults, $this->seed, $this->expectedRows], JSON_THROW_ON_ERROR));
        }
        if ($this->wizardSample) {
            return ($this->seedApplianceCategories ? ':workshop-sample-v2:' : ':wizard-sample-v2:') . hash('sha256', json_encode($this->defaults, JSON_THROW_ON_ERROR));
        }
        // Preserve the old cache for unchanged legacy apps. New settings must never update the previous template.
        if (($this->nameField !== null || $this->setupVersion !== null || $this->setupPath !== '/api/setup') && $this->seed !== 'empty') {
            return ':setup-demo-v1:' . hash('sha256', json_encode([
                $this->nameField, $this->setupVersion, $this->setupPath, $this->defaults, $this->seed, $this->expectedRows,
            ], JSON_THROW_ON_ERROR));
        }
        if ($this->seed === 'optional' && $this->defaults === ['currency' => 'USD', 'timezone' => 'UTC']) return '';
        return ':demo-v1:' . hash('sha256', json_encode([$this->defaults, $this->seed, $this->expectedRows], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function setup(string $businessName): array
    {
        if ($this->setupPath === '/api/demo/load') return [];
        $payload = [
            'business_name' => $businessName !== '' ? $businessName : 'Demo Workspace',
            'owner_name' => 'Demo Owner',
            // A declared pack gets a separate, checked sample request.
            'load_sample' => $this->seed === 'optional',
        ];
        if ($this->wizardSample) $payload['load_demo'] = true;
        // Photo Booth defaults to live when setup creates even one live
        // booth or layout. Match the sample option in its own setup wizard.
        if ($this->skipPhotoBoothStarterKits) $payload['seed_starter_kits'] = false;
        if ($this->seedApplianceCategories) {
            // Mirror the workshop's three setup categories. Without these the
            // intake selector has no standard options for a new donation.
            foreach ([
                ['CAT-WHITE', 'Whitegoods & Laundry', 'whitegoods_fixed', 58000],
                ['CAT-KITCH', 'Small Kitchen Appliances', 'portable_class_1', 4500],
                ['CAT-FLOOR', 'Floor Care & Vacuums', 'double_insulated_class_2', 5500],
            ] as [$code, $name, $class, $grams]) {
                $payload['initial_categories'][] = [
                    'category_code' => $code, 'name' => $name, 'appliance_class' => $class,
                    'requires_electrical_test' => true, 'default_weight_grams' => $grams,
                ];
            }
        }
        if ($this->nameField !== null) $payload[$this->nameField] = $payload['business_name'];
        if ($this->setupVersion !== null) $payload['version'] = $this->setupVersion;
        foreach ($this->defaults as $k => $v) {
            $payload[$k === 'dateFormat' ? 'date_format' : $k] = $v;
            if ($k === 'units' && in_array($v, ['t', 'kg'], true)) $payload['weight_unit'] = $v;
        }
        return $payload;
    }

    public function verifyRows(string $database): void
    {
        if (!$this->expectedRows) return;
        if (!is_file($database) || is_link($database)) throw new MarketplaceDemoFailure('partial');
        if (!$this->rowsPresent($database)) throw new MarketplaceDemoFailure('partial');
    }

    // Return from the database context before raising an error. Debuggers can retain open handles in exception traces.
    private function rowsPresent(string $database): bool
    {
        try {
            $db = new \PDO('sqlite:' . $database, null, null, [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY]);
            foreach ($this->expectedRows as $table => $min) {
                // Identifiers are restricted above. Read only real tables, never a pack-supplied view.
                $check = $db->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
                $check->execute([$table]);
                $isTable = (bool) $check->fetchColumn();
                $check->closeCursor();
                if (!$isTable) return false;
                $count = $db->query("SELECT count(*) FROM (SELECT 1 FROM \"$table\" LIMIT $min)");
                $actual = (int) $count->fetchColumn();
                $count->closeCursor();
                if ($actual < $min) return false;
            }
            return true;
        } catch (\PDOException) {
            return false;
        }
    }
}
