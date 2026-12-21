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

/** Private C260 owner attestations. No manuscript or print-job state is changed here. */
final class SuiteAuthority
{
    private const BASE = '/api/suite-authorities/C260';
    private const FIELDS = [
        'book_id','book_version','manifest_sha256','edition_ref','proof_ref','evidence_ref',
        'quantity','unit','approved_at','expires_at','confirmed_manifest','confirmed_edition',
        'confirmed_proof','confirmed_quantity','confirmed_private',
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
        if (!self::isId($body['book_id'] ?? null)) {
            HttpException::unprocessable('Select the delivered book.', 'book_id');
        }
        self::positive($body['book_version'] ?? null, 'book_version');
        if (!is_string($body['manifest_sha256'] ?? null) || !preg_match('~^[a-f0-9]{64}$~D', $body['manifest_sha256'])) {
            HttpException::unprocessable('Check the exact final manifest digest.', 'manifest_sha256');
        }
        foreach (['confirmed_manifest','confirmed_edition','confirmed_proof','confirmed_quantity','confirmed_private'] as $field) {
            if (($body[$field] ?? null) !== true) {
                HttpException::unprocessable('Explicit owner approval is required for each decision.', $field);
            }
        }
        $codes = [];
        foreach (['edition_ref','proof_ref','evidence_ref'] as $field) {
            if (!is_string($body[$field] ?? null) || !preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D', $body[$field])) {
                HttpException::unprocessable('A local reference code is required.', $field);
            }
            $codes[] = strtolower($body[$field]);
        }
        if (count(array_unique($codes)) !== 3) {
            HttpException::unprocessable('Use distinct edition, proof and signed evidence references.');
        }
        if (!is_int($body['quantity'] ?? null) || $body['quantity'] < 1 || $body['quantity'] > 1000000) {
            HttpException::unprocessable('Enter a whole number of copies from 1 to 1000000.', 'quantity');
        }
        if (($body['unit'] ?? null) !== 'copies') {
            HttpException::unprocessable('Only an explicit quantity in copies is supported.', 'unit');
        }
        foreach (['approved_at','expires_at'] as $field) {
            if (!is_string($body[$field] ?? null) ||
                !preg_match('~^(\d{4})-(\d\d)-(\d\d)T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\dZ$~D', $body[$field], $parts)
                || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
                HttpException::unprocessable('Use a complete UTC timestamp including seconds.', $field);
            }
        }
        if ($body['approved_at'] > $now || $body['expires_at'] <= $now) {
            HttpException::unprocessable('Check the approval time and expiry.');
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
        $scope = 'suite.C260.' . $actor['appId'] . ($id === null ? '.record' : '.revoke.' . $id);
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
                    [$actor['userId'], $id === null ? 'C260.record' : 'C260.revoke', $record,
                     $id === null ? 'Recorded signed proof-run authority' : 'Revoked proof-run authority', $now]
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
        $book = $db->first("SELECT book_code,final_manifest_sha256,final_manifest_json FROM books
                            WHERE id=? AND version=? AND status='delivered' AND is_demo=0",
            [$body['book_id'], $body['book_version']]);
        if (!$book || $body['manifest_sha256'] !== $book['final_manifest_sha256']
            || $body['manifest_sha256'] !== hash('sha256', $book['final_manifest_json'])) {
            HttpException::conflict('Refresh the original delivered manuscript and verify its digest.', 'stale_manifest');
        }
        foreach (['edition_ref','proof_ref','evidence_ref'] as $field) {
            if (strcasecmp($book['book_code'], $body[$field]) === 0) {
                HttpException::unprocessable('The book code alone is not evidence of an approved proof run.', $field);
            }
        }
        if ($db->first("SELECT id FROM suite_authorities WHERE app_id=? AND
                        (proof_ref=? OR evidence_ref=? OR (status='active' AND book_id=? AND edition_ref=?))",
            [$actor['appId'], $body['proof_ref'], $body['evidence_ref'], $body['book_id'], $body['edition_ref']])) {
            HttpException::conflict('Revoke existing edition authority and use fresh proof and evidence references.', 'authority_exists');
        }
        $id = 'proof-' . substr(hash('sha256', $actor['appId'].'|'.$body['book_id'].'|'.$body['proof_ref']), 0, 32);
        $db->execute(
            'INSERT INTO suite_authorities(id,app_id,created_by,book_id,book_version,manifest_sha256,edition_ref,
             proof_ref,evidence_ref,quantity,unit,approved_at,expires_at,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$id,$actor['appId'],$actor['userId'],$body['book_id'],$body['book_version'],$body['manifest_sha256'],
             $body['edition_ref'],$body['proof_ref'],$body['evidence_ref'],$body['quantity'],$body['unit'],
             $body['approved_at'],$body['expires_at'],$now]
        );
        $files = $db->query(
            "SELECT c.id,c.version,d.id delivery_id,d.version delivery_version,d.version_no,d.file_sha256,
                    d.file_name,d.word_count,d.supplied_date,d.change_summary,p.id proofread_id,p.version proofread_version
             FROM chapters c JOIN deliveries d ON d.id=c.current_delivery_id
             JOIN passes p ON p.chapter_id=c.id AND p.pass_type='proofread' AND p.status='approved'
             WHERE c.book_id=? AND c.status='locked' ORDER BY c.chapter_number", [$body['book_id']]);
        foreach ($files as $file) {
            // FL-208 synthesises these two metadata hashes if a file checksum was never supplied.
            // Neither is a digest of a manuscript file verified by the signatory.
            $metadata = $file['id'].'|v'.$file['version_no'].'|'.$file['file_name'].'|'.$file['word_count'].'|'.$file['supplied_date'];
            if (!preg_match('~^[a-f0-9]{64}$~D', $file['file_sha256'])
                || hash('sha256', $metadata) === $file['file_sha256']
                || hash('sha256', $metadata.'|'.$file['change_summary']) === $file['file_sha256']) {
                HttpException::conflict('Every delivered chapter needs an independently supplied file checksum.', 'file_checksum_required');
            }
            $db->execute(
                'INSERT INTO suite_authority_files(authority_id,chapter_id,chapter_version,delivery_id,delivery_version,
                 file_sha256,proofread_id,proofread_version) VALUES(?,?,?,?,?,?,?,?)',
                [$id,$file['id'],$file['version'],$file['delivery_id'],$file['delivery_version'],
                 $file['file_sha256'],$file['proofread_id'],$file['proofread_version']]
            );
        }
        self::read($db, $actor, $id);
        return $id;
    }

    private static function read(Db $db, array $actor, string $id): array
    {
        $key = [$id, $actor['appId'], $actor['userId']];
        $row = $db->first('SELECT * FROM suite_active_authorities WHERE id=? AND app_id=? AND created_by=?', $key);
        if ($row) {
            foreach (['version','book_version','quantity'] as $field) {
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
        HttpException::conflict('The manuscript, proofread passes and proof-run authority must still be current.', 'stale_manifest');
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
