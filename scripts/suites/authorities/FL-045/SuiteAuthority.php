<?php
declare(strict_types=1);

namespace App;

use SlimCompat\App;
use SlimCompat\Psr7\Response;
use SlimCompat\Psr7\ServerRequest;
use SoftnKit\AppKernel;
use SoftnKit\AuditLog;
use SoftnKit\Db;
use SoftnKit\HttpException;
use SoftnKit\TrustedContext;

/** Local C075 evidence only. No warehouse, dispatch or inventory operations. */
final class SuiteAuthority
{
    private const VERSIONS = ['load_version', 'job_version', 'part_version', 'van_version', 'vehicle_version'];
    private const TEXT = ['load_id', 'job_id', 'part_id', 'van_id', 'service_date', 'sku'];

    public static function register(App $app, Db $db): void
    {
        $path = '/api/van-loads/{id}/route';
        $app->get($path, static function (ServerRequest $request, Response $response, array $args) use ($db): Response {
            return self::handle($request, $response, $db, $args['id'], 'inspect');
        });
        foreach (['assign', 'withdraw'] as $action) {
            $app->post($path . '/' . $action, static function (ServerRequest $request, Response $response, array $args) use ($db, $action): Response {
                return self::handle($request, $response, $db, $args['id'], $action);
            });
        }
    }

    private static function handle(ServerRequest $request, Response $response, Db $db, string $id, string $action): Response
    {
        $actor = AppKernel::actor($request);
        TrustedContext::requireOwner($actor);
        if ($actor['hostMode'] !== 'formlogic' || $actor['appId'] === '' || $actor['isSandboxDemo']) {
            HttpException::forbidden('Use the installed app as its signed-in owner.');
        }
        $response = $response->withHeader('Cache-Control', 'no-store');
        try {
            $result = $db->transaction(static function () use ($request, $db, $actor, $id, $action) {
                // One database per installed app. A copied receipt must not travel with a clone.
                if ($db->first('SELECT 1 FROM van_route_receipts WHERE app_id <> ? LIMIT 1', [$actor['appId']])) {
                    HttpException::forbidden('This route history belongs to another installation.');
                }
                $latest = $db->first('SELECT * FROM van_route_receipts WHERE load_id = ? ORDER BY version DESC LIMIT 1', [$id]);
                $version = (int) ($latest['version'] ?? 0);
                if ($action === 'inspect') {
                    return self::inspect($db, $id, $version, $latest);
                }

                $key = $request->getHeaderLine('Idempotency-Key');
                if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{7,95}$/D', $key) !== 1) {
                    HttpException::unprocessable('Supply a unique Idempotency-Key.', 'Idempotency-Key');
                }
                $input = self::validate($action, AppKernel::input($request));
                $hash = hash('sha256', json_encode([$id, $action, $input], JSON_THROW_ON_ERROR));
                $prior = $db->first('SELECT * FROM van_route_receipts WHERE app_id = ? AND request_key = ?', [$actor['appId'], $key]);
                if ($prior !== null) {
                    if ($prior['actor_id'] !== $actor['userId'] || $prior['request_hash'] !== $hash) {
                        HttpException::conflict('This key was used for another decision.', 'idempotency_conflict');
                    }
                    // Historical acknowledgement only. A replay cannot renew an approval.
                    return self::receipt($prior, true);
                }
                if ($input['version'] !== $version) {
                    HttpException::conflict('Reload the route decision before continuing.', 'decision_changed');
                }
                $assigned = ($latest['action'] ?? '') === 'assign';
                if ($action === 'assign') {
                    if ($assigned) {
                        HttpException::conflict('Withdraw the previous assignment first.', 'already_assigned');
                    }
                    $source = self::source($db, $id);
                    if ($source === null || $input['source'] !== $source) {
                        HttpException::conflict('The reservation changed. Review the current load.', 'reservation_changed');
                    }
                    $route = $input['route_ref'];
                } else {
                    // Also allow the owner to retire evidence after a reservation went stale.
                    if (!$assigned) {
                        HttpException::conflict('There is no assignment to withdraw.', 'no_assignment');
                    }
                    $source = $latest;
                    $route = $latest['route_ref'];
                }

                $db->execute('INSERT INTO van_route_receipts
                    (app_id, actor_id, request_key, request_hash, action, version, load_id, load_version,
                     job_id, job_version, part_id, part_version, van_id, van_version, vehicle_version,
                     service_date, quantity, sku, route_ref, unit, recorded_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                    $actor['appId'], $actor['userId'], $key, $hash, $action, $version + 1, $id, $source['load_version'],
                    $source['job_id'], $source['job_version'], $source['part_id'], $source['part_version'],
                    $source['van_id'], $source['van_version'], $source['vehicle_version'], $source['service_date'],
                    $source['quantity'], $source['sku'], $route, 'pane', gmdate('Y-m-d\TH:i:s\Z'),
                ]);
                $row = $db->first('SELECT * FROM van_route_receipts WHERE load_id = ? AND version = ?', [$id, $version + 1]);
                if (!$row || $row['request_hash'] !== $hash || ($action === 'assign'
                    && !$db->first('SELECT 1 FROM suite_active_authorities WHERE id = ?', [$row['id']]))) {
                    HttpException::conflict('Reload this reservation.', 'decision_changed');
                }
                $result = self::receipt($row, false);
                AuditLog::record($db, $actor, 'van_route.' . $action, 'van_load', $id,
                    $action === 'assign' ? 'Approved a van route.' : 'Withdrew a van route.', null, $result['receipt']);
                return $result;
            });
            return $response->withJson($result);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Exception $e) {
            if (Db::isUniqueConstraint($e) || str_contains(strtolower(Db::errorMessage($e)), 'database is locked')) {
                HttpException::conflict('Retry with the same key.', 'decision_conflict');
            }
            HttpException::fail(500, 'route_unavailable', 'Unable to verify or save this route.');
        }
    }

    private static function inspect(Db $db, string $id, int $version, ?array $latest): array
    {
        $source = self::source($db, $id);
        if ($latest === null && $source === null) {
            HttpException::notFound('No eligible reservation.');
        }
        $route = $db->first('SELECT route_ref, unit, recorded_at FROM suite_active_authorities WHERE load_id = ?', [$id]);
        $state = $route ? 'assigned' : (($latest['action'] ?? '') === 'assign' ? 'stale' : ($latest ? 'withdrawn' : 'unassigned'));
        return ['version' => $version, 'state' => $state, 'source' => $source, 'route' => $route];
    }

    private static function source(Db $db, string $id): ?array
    {
        $source = $db->first('SELECT * FROM suite_reserved_loads WHERE load_id = ?', [$id]);
        if ($source !== null) {
            foreach (array_merge(self::VERSIONS, ['quantity']) as $field) {
                $source[$field] = (int) $source[$field];
            }
            ksort($source);
        }
        return $source;
    }

    private static function validate(string $action, array $input): array
    {
        $fields = $action === 'assign' ? ['version', 'confirmed', 'route_ref', 'unit', 'source'] : ['version', 'confirmed'];
        if (array_diff(array_keys($input), $fields) || !is_int($input['version'] ?? null)
            || $input['version'] < 0 || ($input['confirmed'] ?? null) !== true) {
            HttpException::unprocessable('Confirm this decision against the current version.');
        }
        if ($action === 'assign') {
            if (!is_string($input['route_ref'] ?? null)
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $input['route_ref']) !== 1) {
                HttpException::unprocessable('Enter the dispatch route reference.', 'route_ref');
            }
            $source = $input['source'] ?? null;
            if (($input['unit'] ?? '') !== 'pane' || !is_array($source)
                || array_diff(array_keys($source), array_merge(self::TEXT, self::VERSIONS, ['quantity']))
                || !is_int($source['quantity'] ?? null) || $source['quantity'] < 1 || $source['quantity'] > 10) {
                HttpException::unprocessable('Approve the full reservation in panes.', 'source');
            }
            foreach (self::VERSIONS as $field) {
                if (!is_int($source[$field] ?? null) || $source[$field] < 1) {
                    HttpException::unprocessable('Supply the current record versions.', $field);
                }
            }
            foreach (self::TEXT as $field) {
                if (!is_string($source[$field] ?? null) || trim($source[$field]) === '') {
                    HttpException::unprocessable('Supply the original reservation details.', $field);
                }
            }
            ksort($input['source']);
        }
        ksort($input);
        return $input;
    }

    private static function receipt(array $row, bool $replay): array
    {
        return [
            'receipt' => [
                'id' => (int) $row['id'], 'version' => (int) $row['version'],
                'action' => $row['action'], 'recorded_at' => $row['recorded_at'],
            ],
            'idempotent_replay' => $replay,
        ];
    }
}
