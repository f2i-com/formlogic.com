<?php
declare(strict_types=1);

namespace App;

use SlimCompat\App;
use SlimCompat\Psr7\Response;
use SlimCompat\Psr7\ServerRequest;
use SoftnKit\AppKernel;
use SoftnKit\Db;
use SoftnKit\HttpException;
use SoftnKit\Idempotency;
use SoftnKit\TrustedContext;

/** Private C281 owner attestations. No tender or submission state is changed here. */
final class SuiteAuthority
{
    private const BASE = '/api/suite-authorities/C281';
    private const FIELDS = [
        'tender_id', 'tender_version', 'pack_id', 'pack_version', 'requirement_id', 'requirement_version',
        'award_ref', 'awarded_at', 'evidence_ref', 'signed_at', 'delivery_date',
        'confirmed_award', 'confirmed_signed', 'confirmed_delivery',
    ];

    public static function register(App $app, Db $db): void
    {
        $app->post(self::BASE, static function (ServerRequest $req, Response $res) use ($db): Response {
            return self::mutate($db, $req, $res, null);
        });
        $app->get(self::BASE . '/{id}', static function (ServerRequest $req, Response $res, array $args) use ($db): Response {
            $actor = self::owner($req);
            return $res->withJson(['authority' => self::read($db, $actor, $args['id'])]);
        });
        $app->post(self::BASE . '/{id}/revoke', static function (ServerRequest $req, Response $res, array $args) use ($db): Response {
            return self::mutate($db, $req, $res, $args['id']);
        });
    }

    private static function owner(ServerRequest $req): array
    {
        $actor = AppKernel::actor($req);
        TrustedContext::requireAuthenticated($actor);
        if ($actor['hostMode'] !== 'formlogic' || !$actor['isOwner'] || $actor['isSandboxDemo']
            || !self::isId($actor['appId']) || !self::isId($actor['userId'])) {
            HttpException::forbidden('A signed-in owner of this installation is required.');
        }
        return $actor;
    }

    private static function isId(mixed $id): bool
    {
        return is_string($id) && preg_match('~^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$~D', $id) === 1;
    }

    private static function positive(mixed $number, string $field): void
    {
        if (!is_int($number) || $number < 1) {
            HttpException::unprocessable('A positive integer version is required.', $field);
        }
    }

    private static function validate(array $body, string $now): void
    {
        foreach (['tender','pack','requirement'] as $record) {
            if (!self::isId($body[$record.'_id'] ?? null)) {
                HttpException::unprocessable('Select the exact submitted records.', $record.'_id');
            }
            self::positive($body[$record.'_version'] ?? null, $record.'_version');
        }
        foreach (['confirmed_award','confirmed_signed','confirmed_delivery'] as $field) {
            if (($body[$field] ?? null) !== true) {
                HttpException::unprocessable('Confirm the award, signed evidence and binding delivery date separately.', $field);
            }
        }
        foreach (['award_ref','evidence_ref'] as $field) {
            if (!is_string($body[$field] ?? null) || !preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D', $body[$field])) {
                HttpException::unprocessable('A local document code is required.', $field);
            }
        }
        if (strcasecmp($body['award_ref'], $body['evidence_ref']) === 0) {
            HttpException::unprocessable('Use distinct award and signed evidence references.', 'evidence_ref');
        }
        foreach (['awarded_at','signed_at'] as $field) {
            if (!is_string($body[$field] ?? null) ||
                !preg_match('~^\d{4}-\d\d-\d\dT(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\dZ$~D', $body[$field])) {
                HttpException::unprocessable('Use a complete UTC timestamp including seconds.', $field);
            }
            TenderUtils::toDays(substr($body[$field], 0, 10), $field);
        }
        if (!is_string($body['delivery_date'] ?? null) ||
            !preg_match('~^\d{4}-\d\d-\d\d$~D', $body['delivery_date'])) {
            HttpException::unprocessable('A signed contractual delivery date is required.', 'delivery_date');
        }
        TenderUtils::toDays($body['delivery_date'], 'delivery_date');
        if ($body['awarded_at'] > $body['signed_at'] || $body['signed_at'] > $now) {
            HttpException::unprocessable('Check the award and signing times.', 'signed_at');
        }
        if ($body['delivery_date'] <= substr($now,0,10)) {
            HttpException::unprocessable('Only future contractual delivery dates can be proposed.', 'delivery_date');
        }
    }

    private static function mutate(Db $db, ServerRequest $req, Response $res, ?string $id): Response
    {
        $actor = self::owner($req);
        $body = AppKernel::input($req);
        $allowed = $id === null ? self::FIELDS : ['version'];
        $allowed[] = 'idempotency_key';
        if (array_diff(array_keys($body), $allowed)) {
            HttpException::unprocessable('Remove unrelated fields.');
        }
        $key = Idempotency::extractKey($req, $body);
        if ($key === null || !preg_match('~^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$~D', $key) ||
            (array_key_exists('idempotency_key', $body) && $body['idempotency_key'] !== $key)) {
            HttpException::unprocessable('Supply one consistent idempotency key.', 'idempotency_key');
        }
        if ($id !== null && !self::isId($id)) {
            HttpException::notFound();
        }
        // Use the same database clock as the eligibility view, including at second boundaries.
        $now = (string)$db->scalar("SELECT strftime('%Y-%m-%dT%H:%M:%SZ','now')");
        // Validate before any replay. Generic JSON normalisation can erase the distinction
        // between 1.0 and an integer version 1 when calculating the request hash.
        if ($id === null) {
            self::validate($body, $now);
        } else {
            self::positive($body['version'] ?? null, 'version');
        }
        $scope = 'suite.C281.' . $actor['appId'] . ($id === null ? '.record' : '.revoke.' . $id);
        $result = Idempotency::execute($db, $req, $scope, $actor['userId'], $body,
            static function (Db $db) use ($actor, $id, $body, $now): array {
                if ($id === null) {
                    $record = self::record($db, $actor, $body, $now);
                } else {
                    self::revoke($db, $actor, $id, $body, $now);
                    $record = $id;
                }
                $db->execute(
                    "INSERT INTO audit_log(actor_id,actor_role,action,entity_type,entity_id,summary,created_at)
                     VALUES(?,'owner',?,'suite_authority',?,?,?)",
                    [$actor['userId'], $id === null ? 'C281.record' : 'C281.revoke', $record,
                     $id === null ? 'Recorded signed award evidence' : 'Revoked award evidence', $now]
                );
                // Replay stores only the identifier. It must never resurrect revoked or stale evidence.
                return ['status' => $id === null ? 201 : 200, 'body' => ['id' => $record]];
            });
        $state = self::read($db, $actor, $result['body']['id']);
        if ($id === null && $state['status'] !== 'active') {
            HttpException::conflict('The recorded authority has been revoked.', 'authority_revoked');
        }
        return $res->withJson(['authority' => $state, 'replayed' => $result['replayed']], $result['status']);
    }

    private static function record(Db $db, array $actor, array $body, string $now): string
    {
        $source = $db->first(
            'SELECT t.tender_code,t.submission_receipt_ref,p.pack_code,r.requirement_code
             FROM tenders t JOIN submission_packs p ON p.tender_id=t.id JOIN requirements r ON r.tender_id=t.id
             WHERE t.id=? AND t.version=? AND p.id=? AND p.version=? AND r.id=? AND r.version=?',
            [$body['tender_id'], $body['tender_version'], $body['pack_id'], $body['pack_version'],
             $body['requirement_id'], $body['requirement_version']]
        );
        if (!$source) {
            HttpException::conflict('Refresh the submitted records and check the selected versions.', 'stale_submission');
        }
        foreach ($source as $code) {
            if (strcasecmp(trim((string)$code), $body['award_ref']) === 0 ||
                strcasecmp(trim((string)$code), $body['evidence_ref']) === 0) {
                HttpException::unprocessable('Submission identifiers do not prove an award.', 'award_ref');
            }
        }
        if ($db->first("SELECT id FROM suite_authorities WHERE app_id=? AND requirement_id=?
                        AND (status='active' OR evidence_ref=?)",
            [$actor['appId'], $body['requirement_id'], $body['evidence_ref']])) {
            HttpException::conflict('Revoke existing authority and use fresh signed evidence.', 'authority_exists');
        }
        $id = 'award-' . substr(hash('sha256', $actor['appId'].'|'.$body['requirement_id'].'|'.$body['evidence_ref']), 0, 32);
        $db->execute(
            'INSERT INTO suite_authorities(id,app_id,created_by,tender_id,tender_version,pack_id,pack_version,
             requirement_id,requirement_version,award_ref,awarded_at,evidence_ref,signed_at,delivery_date,created_at)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$id, $actor['appId'], $actor['userId'], $body['tender_id'], $body['tender_version'],
             $body['pack_id'], $body['pack_version'], $body['requirement_id'], $body['requirement_version'],
             $body['award_ref'], $body['awarded_at'], $body['evidence_ref'], $body['signed_at'],
             $body['delivery_date'], $now]
        );
        self::read($db, $actor, $id); // Same current-evidence checks at registration and every read.
        return $id;
    }

    private static function read(Db $db, array $actor, string $id): array
    {
        $key = [$id, $actor['appId'], $actor['userId']];
        $row = $db->first('SELECT * FROM suite_active_authorities WHERE id=? AND app_id=? AND created_by=?', $key);
        if ($row) {
            foreach (['version','tender_version','pack_version','requirement_version'] as $field) {
                $row[$field] = (int)$row[$field];
            }
            return $row;
        }
        $state = $db->first('SELECT status FROM suite_authorities WHERE id=? AND app_id=? AND created_by=?', $key);
        if (!$state) {
            HttpException::notFound();
        }
        if ($state['status'] === 'revoked') {
            return ['id' => $id, 'status' => 'revoked', 'version' => 2];
        }
        HttpException::conflict('The exact submitted pack, approved requirement and award must still be current.', 'stale_submission');
    }

    private static function revoke(Db $db, array $actor, string $id, array $body, string $now): void
    {
        $row = $db->first('SELECT status,version FROM suite_authorities WHERE id=? AND app_id=? AND created_by=?',
            [$id, $actor['appId'], $actor['userId']]);
        if (!$row) {
            HttpException::notFound();
        }
        if ($row['status'] !== 'active' || (int)$row['version'] !== $body['version']) {
            HttpException::conflict('The authority version has changed.', 'version_conflict');
        }
        $db->execute("UPDATE suite_authorities SET status='revoked',version=version+1,revoked_by=?,revoked_at=?
                      WHERE id=? AND app_id=? AND created_by=? AND status='active' AND version=?",
            [$actor['userId'], $now, $id, $actor['appId'], $actor['userId'], $body['version']]);
    }
}
