<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Validate a narrow payload prepared by a reviewed adapter. No row filtering,
 * automatic conversions, default values, persistence or permission decisions.
 */
final class FieldContract
{
    // JSON consumers must also be able to represent integers exactly.
    private const MAX_INTEGER = 9007199254740991;

    // Reviewed currencies shared by existing quarry and timesheet projects.
    private const SCALES = ['AUD'=>2, 'NZD'=>2, 'USD'=>2, 'GBP'=>2, 'EUR'=>2, 'CAD'=>2, 'SGD'=>2];

    /**
     * Compile a reviewed subset of a design row. The adapter must supply its
     * own origins, semantic classes, vocabularies, bounds and precisions.
     * This does not confer registration, eligibility or a grant.
     */
    public static function fromDesign(
        array $entry,
        array $dictionary,
        array $bindings,
        array $required,
        array $windows = []
    ): array {
        $maximum = self::names($entry['fields'] ?? null);
        $fields = self::names(array_keys($bindings));
        self::contract($fields !== [] && !array_diff($fields, $maximum)
            && !array_diff(self::names($required), $fields)
            && ($entry['enabled'] ?? null) === false && ($entry['verification'] ?? null) === 'brief-only'
            && is_string($entry['id'] ?? null) && preg_match('/^C[0-9]{3}$/D', $entry['id']) === 1
            && self::reference($entry['source'] ?? null) && self::reference($entry['destination'] ?? null)
            && $entry['source'] !== $entry['destination']);
        RoutePolicy::validateDesign($entry);
        $types = [];
        foreach ($bindings as $name => $definition) {
            self::contract(is_array($definition) && !array_key_exists('type', $definition));
            $kind = $dictionary[$name] ?? null;
            $asAlias = array_key_exists('as_alias', $definition);
            if ($asAlias) {
                self::contract($definition['as_alias'] === true && $kind === 'reference'
                    && in_array('private', $entry['policies'], true));
                unset($definition['as_alias']);
            }
            $type = match ($kind) {
                'reference' => $asAlias ? 'alias' : 'reference',
                'alias','code','integer','decimal','minor','instant','date' => $kind,
                'boolean' => 'flag',
                'text' => match ($name) {
                    'serial_no', 'isbn_no' => 'serial',
                    'year_no' => 'identifier',
                    default => throw new PolicyFailure('free_text_not_permitted', 422),
                },
                'unit','currency' => 'code',
                default => throw new PolicyFailure('unknown_field_type', 422),
            };
            if ($kind === 'unit' || $kind === 'currency') {
                self::contract($name === $kind && ($definition['class'] ?? null) === $kind);
            }
            $types[$name] = ['type'=>$type] + $definition;
            self::checkDefinition($types[$name]);
        }
        foreach ($types as $spec) {
            if ($spec['type'] === 'decimal' || $spec['type'] === 'minor') {
                $key = $spec['type'] === 'decimal' ? 'unit' : 'currency';
                self::contract(($dictionary[$key] ?? null) === $key && ($types[$key]['origin'] ?? null) === 'source'
                    && in_array($spec[$key], $types[$key]['values'], true));
            }
        }
        $route = ['id'=>$entry['id'], 'source'=>$entry['source'], 'destination'=>$entry['destination'],
            'mode'=>$entry['mode'], 'policies'=>$entry['policies'], 'fields'=>$fields,
            'field_types'=>$types, 'required'=>$required, 'windows'=>$windows];
        self::checkWindows($route, []);
        return $route;
    }

    /**
     * Input fields are an explicit selection. Local mappings have their own provenance.
     * @return array{source:array,local:array}
     */
    public static function project(array $route, array $selected, array $source, array $local = []): array
    {
        $fields = self::names($route['fields'] ?? null);
        $required = self::names($route['required'] ?? null);
        $types = $route['field_types'] ?? null;
        self::contract($fields !== [] && is_array($types) && self::sameKeys($types, $fields)
            && !array_diff($required, $fields));
        foreach ($types as $type) {
            self::contract(is_array($type));
            self::checkDefinition($type);
            if ($type['type'] === 'instant' && $type['origin'] === 'local') {
                self::contract(is_array($route['policies'] ?? null) && in_array('handoff', $route['policies'], true)
                    && $type['class'] === 'instant');
            }
        }

        self::names($selected);
        PolicyFailure::check($selected !== [] && !array_diff($selected, $fields)
            && !array_diff($required, $selected), 'invalid_selection', 422);

        $expectedSource = $expectedLocal = [];
        foreach ($selected as $key) {
            if ($types[$key]['origin'] === 'source') {
                $expectedSource[] = $key;
            } else {
                $expectedLocal[] = $key;
            }
        }
        PolicyFailure::check($expectedSource !== [] && self::sameKeys($source, $expectedSource),
            'invalid_payload', 422);
        PolicyFailure::check(self::sameKeys($local, $expectedLocal), 'missing_mapping', 409);

        $payload = [];
        $mappings = [];
        foreach ($expectedSource as $key) {
            $spec = $types[$key];
            // Flat wire values use explicit, separately selected companions.
            if ($spec['type'] === 'decimal' && isset($types['unit'])) {
                self::companion($types, $source, 'unit', $spec['unit']);
                $payload[$key] = self::value($spec, ['value'=>$source[$key], 'unit'=>$source['unit']])['value'];
            } elseif ($spec['type'] === 'minor') {
                self::companion($types, $source, 'currency', $spec['currency']);
                PolicyFailure::check(self::integer($source[$key]), 'invalid_field', 422);
                $payload[$key] = $source[$key];
            } else {
                $payload[$key] = self::value($spec, $source[$key]);
            }
            if ($spec['type'] === 'amount_minor' && isset($source['currency'])) {
                self::companion($types, $source, 'currency', $spec['currency']);
            }
        }
        foreach ($expectedLocal as $key) {
            $entry = $local[$key];
            PolicyFailure::check(is_array($entry) && self::sameKeys($entry, ['value','authority','revision'])
                && self::reference($entry['authority']) && self::integer($entry['revision']) && $entry['revision'] > 0,
                'invalid_mapping', 409);
            $mappings[$key] = [
                'value' => self::value($types[$key], $entry['value']),
                'authority' => $entry['authority'],
                'revision' => $entry['revision'],
            ];
        }
        self::checkWindows($route, $payload);
        return ['source'=>$payload, 'local'=>$mappings];
    }

    private static function contract(bool $condition): void
    {
        PolicyFailure::check($condition, 'invalid_contract', 422);
    }

    private static function names(mixed $keys): array
    {
        self::contract(is_array($keys) && array_is_list($keys));
        $seen = [];
        foreach ($keys as $key) {
            self::contract(is_string($key) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $key) === 1
                && !isset($seen[$key]));
            $seen[$key] = true;
        }
        return $keys;
    }

    private static function sameKeys(array $object, array $keys): bool
    {
        return count($object) === count($keys) && !array_diff_key($object, array_fill_keys($keys, true));
    }

    private static function companion(array $types, array $source, string $key, string $expected): void
    {
        PolicyFailure::check(($types[$key]['class'] ?? null) === $key && ($types[$key]['type'] ?? null) === 'code'
            && ($source[$key] ?? null) === $expected, 'incompatible_measure', 422);
    }

    private static function checkDefinition(array $spec): void
    {
        $type = $spec['type'] ?? null;
        $origin = $spec['origin'] ?? null;
        self::contract(is_string($spec['class'] ?? null) && $spec['class'] !== ''
            && ($origin === 'source' || ($origin === 'local' && in_array($type, ['reference','code','identifier','instant'], true))));
        $extra = match ($type) {
            'integer' => ['min','max'],
            'decimal' => ['unit','scale'],
            'minor', 'amount_minor' => ['currency','scale'],
            'code' => ['values'],
            'flag', 'date', 'instant', 'alias', 'reference', 'serial', 'identifier' => [],
            default => throw new PolicyFailure('unknown_field_type', 422),
        };
        self::contract(self::sameKeys($spec, ['type', 'class', 'origin', ...$extra]));
        if ($type === 'integer') {
            self::contract(self::integer($spec['min']) && self::integer($spec['max']) && $spec['min'] <= $spec['max']);
        } elseif ($type === 'decimal') {
            self::contract(is_int($spec['scale']) && $spec['scale'] >= 0 && $spec['scale'] <= 18
                && is_string($spec['unit']) && preg_match('/^[a-zA-Z0-9%][a-zA-Z0-9%._\/²³-]{0,23}$/uD', $spec['unit']) === 1);
        } elseif ($type === 'minor' || $type === 'amount_minor') {
            self::contract(is_string($spec['currency']) && isset(self::SCALES[$spec['currency']])
                && self::SCALES[$spec['currency']] === $spec['scale']);
        } elseif ($type === 'code') {
            $values = $spec['values'];
            self::contract(is_array($values) && array_is_list($values) && $values !== []);
            foreach ($values as $value) {
                self::contract(self::reference($value));
            }
            self::contract(count($values) === count(array_unique($values)));
        }
    }

    private static function integer(mixed $value): bool
    {
        return is_int($value) && $value >= -self::MAX_INTEGER && $value <= self::MAX_INTEGER;
    }

    private static function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._:\-\/]{0,127}$/D', $value) === 1;
    }

    private static function value(array $spec, mixed $value): mixed
    {
        if ($spec['type'] === 'instant') {
            return self::instant($value);
        }
        $valid = match ($spec['type']) {
            'reference','serial','identifier' => self::reference($value),
            'alias' => is_string($value) && preg_match('/^[a-zA-Z0-9_-]{22,128}$/D', $value) === 1,
            'code' => in_array($value, $spec['values'], true),
            'integer' => self::integer($value) && $value >= $spec['min'] && $value <= $spec['max'],
            'flag' => is_bool($value),
            'date' => is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match) === 1
                && checkdate((int)$match[2], (int)$match[3], (int)$match[1]),
            'amount_minor' => is_array($value) && self::sameKeys($value, ['minor','currency','scale'])
                && self::integer($value['minor']) && $value['currency'] === $spec['currency']
                && $value['scale'] === $spec['scale'],
            'decimal' => is_array($value) && self::sameKeys($value, ['value','unit'])
                && $value['unit'] === $spec['unit'] && is_string($value['value'])
                && preg_match('/^-?(?:0|[1-9][0-9]{0,17})(?:\.([0-9]{1,18}))?$/D', $value['value'], $match) === 1
                && strlen($match[1] ?? '') <= $spec['scale'] && !preg_match('/^-0(?:\.0+)?$/D', $value['value']),
            default => false,
        };
        PolicyFailure::check($valid, 'invalid_field', 422);
        return $value;
    }

    /** Validate the offset against the source's own clock including gaps and repeated hours. */
    private static function instant(mixed $input): array
    {
        PolicyFailure::check(is_array($input) && self::sameKeys($input, ['value','zone'])
            && is_string($input['zone']) && is_string($input['value'])
            && in_array($input['zone'], DateTimeZone::listIdentifiers(), true), 'invalid_instant', 422);
        PolicyFailure::check(preg_match('/^(\d{4})-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})$/D',
                $input['value'], $match) === 1 && $match[1] !== '0000' && $match[3] !== '-00:00',
            'invalid_instant', 422);
        $format = 'Y-m-d\TH:i:s.uP';
        $stamp = substr($input['value'], 0, 19) . '.' . str_pad($match[2], 6, '0')
            . ($match[3] === 'Z' ? '+00:00' : $match[3]);
        $date = DateTimeImmutable::createFromFormat('!' . $format, $stamp);
        PolicyFailure::check($date !== false && $date->setTimezone(new DateTimeZone($input['zone']))->format($format) === $stamp,
            'invalid_instant', 422);
        $utc = $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        PolicyFailure::check(strlen($utc) === 27 && !str_starts_with($utc, '0000'), 'invalid_instant', 422);
        return ['utc'=>$utc, 'zone'=>$input['zone']];
    }

    private static function checkWindows(array $route, array $payload): void
    {
        $ranges = array_key_exists('windows', $route) ? $route['windows'] : [];
        self::contract(is_array($ranges) && array_is_list($ranges));
        $types = $route['field_types'];
        $covered = [];
        foreach ([['start_at','end_at'], ['start_date','end_date']] as [$start, $end]) {
            if (isset($types[$start], $types[$end]) && !in_array([$start, $end], $ranges, true)) {
                $ranges[] = [$start, $end];
            }
        }
        foreach ($ranges as $pair) {
            self::contract(count(self::names($pair)) === 2);
            [$start, $end] = $pair;
            $type = $types[$start]['type'] ?? null;
            self::contract(in_array($type, ['instant','date'], true) && $type === ($types[$end]['type'] ?? null));
            $covered[$start] = $covered[$end] = true;
            if (!isset($payload[$start]) && !isset($payload[$end])) {
                continue;
            }
            PolicyFailure::check(isset($payload[$start], $payload[$end]), 'incomplete_window', 422);
            $a = $payload[$start];
            $b = $payload[$end];
            PolicyFailure::check($type === 'instant' ? $a['utc'] < $b['utc'] : $a < $b, 'invalid_window', 422);
        }
        foreach ($types as $key => $spec) {
            self::contract($spec['class'] !== 'window' || isset($covered[$key]));
        }
    }
}
