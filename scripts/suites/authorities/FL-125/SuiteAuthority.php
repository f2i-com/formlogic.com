<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use SlimCompat\App as Router;
use SlimCompat\Psr7\{Response, ServerRequest};
use SoftnKit\{AuditLog, Db, HttpException, Idempotency, TrustedContext};

/** Records the owner's measurement evidence for one sample, receipt and plot. */
final class SuiteAuthority
{
    private const PATH='/api/suite/plot-receipts';
    private const PARENTS=['site','trip','sample','receipt'];

    public static function register(Router $app, Db $db): void
    {
        $app->post(self::PATH,static function(ServerRequest $req,Response $res) use ($db): Response {
            return self::write($db,$req,$res,null);
        });
        $app->post(self::PATH.'/{id}/revoke',static function(ServerRequest $req,Response $res,array $args) use ($db): Response {
            return self::write($db,$req,$res,(string)$args['id']);
        });
        $app->get(self::PATH.'/{id}',static function(ServerRequest $req,Response $res,array $args) use ($db): Response {
            $actor=self::owner();
            return $res->withJson(['release'=>self::receipt($db,$actor['appId'],(string)$args['id'])],200);
        });
    }

    private static function owner(): array
    {
        $actor=TrustedContext::resolve();
        TrustedContext::requireAuthenticated($actor);
        TrustedContext::requireOwner($actor);
        if ($actor['hostMode']!=='formlogic' || $actor['isSandboxDemo'] || $actor['appId']==='' || $actor['userId']==='') {
            HttpException::forbidden('Use the owning FormLogic app to manage receipt evidence.');
        }
        return $actor;
    }

    private static function reference(mixed $value,string $field): string
    {
        if (!is_string($value) || !preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$value)) {
            HttpException::unprocessable('Provide the local record reference.',$field);
        }
        return $value;
    }

    private static function body(ServerRequest $req,bool $revoke): array
    {
        $data=$req->getParsedBody();
        $keys=['version','revocation_ref'];
        if (!$revoke) {
            $keys=['manifest','plot_code','received_at','utc_offset_minutes','evidence_ref','expires_at','confirm_measurement'];
            foreach (self::PARENTS as $entity) {
                $keys[]=$entity.'_id';
                $keys[]=$entity.'_version';
            }
        }
        if (!is_array($data) || array_diff(array_keys($data),$keys) || array_diff($keys,array_keys($data))) {
            HttpException::unprocessable('Supply only the required fields for this operation.','body');
        }
        if ($revoke) {
            if (!is_int($data['version']) || $data['version']<1) HttpException::unprocessable('A positive revision is required.','version');
            self::reference($data['revocation_ref'],'revocation_ref');
            return $data;
        }
        foreach (self::PARENTS as $entity) {
            $id=$data[$entity.'_id'];
            $version=$data[$entity.'_version'];
            if (!is_string($id) || $id==='' || trim($id)!==$id || strlen($id)>128) {
                HttpException::unprocessable('Supply an exact record identifier.',$entity.'_id');
            }
            if (!is_int($version) || $version<1) HttpException::unprocessable('A positive revision is required.',$entity.'_version');
        }
        if ($data['confirm_measurement']!==true) HttpException::unprocessable('Confirm the recorded plot and receipt instant.','confirm_measurement');
        self::reference($data['evidence_ref'],'evidence_ref');
        if (!is_string($data['plot_code']) || !preg_match('/^[A-Z0-9][A-Z0-9_-]{0,31}$/D',$data['plot_code'])) {
            HttpException::unprocessable('Supply the exact restoration plot code.','plot_code');
        }
        if (!is_int($data['utc_offset_minutes']) || $data['utc_offset_minutes']< -720 || $data['utc_offset_minutes']>840) {
            HttpException::unprocessable('Specify the local offset at receipt in whole minutes.','utc_offset_minutes');
        }
        foreach (['received_at','expires_at'] as $time) {
            if (!is_string($data[$time]) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$data[$time])) {
                HttpException::unprocessable('Use an exact UTC instant with seconds.',$time);
            }
        }
        if (!is_array($data['manifest']) || !array_is_list($data['manifest']) || !$data['manifest']) {
            HttpException::unprocessable('Supply the complete container list.','manifest');
        }
        $fields=['container_id','container_code','container_version','sample_id','sample_version'];
        foreach ($data['manifest'] as $i=>$row) {
            if (!is_array($row) || array_diff($fields,array_keys($row)) || array_diff(array_keys($row),$fields)
                || !is_int($row['container_version']) || !is_int($row['sample_version'])
                || $row['container_version']<1 || $row['sample_version']<1
                || !is_string($row['container_id']) || !is_string($row['container_code']) || !is_string($row['sample_id'])) {
                HttpException::unprocessable('Use exact container and sample references.','manifest');
            }
            $data['manifest'][$i]=array_replace(array_fill_keys($fields,null),$row);
        }
        return $data;
    }

    private static function instant(array $body,string $field): DateTimeImmutable
    {
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$body[$field],new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z')!==$body[$field]) {
            HttpException::unprocessable('Supply a valid date and time.',$field);
        }
        return $date;
    }

    private static function write(Db $db,ServerRequest $req,Response $res,?string $release): Response
    {
        $actor=self::owner();
        $key=Idempotency::extractKey($req);
        if ($key===null) HttpException::unprocessable('An Idempotency-Key header is required.','idempotency_key');
        $body=self::body($req,$release!==null);
        $scope=$release===null?'suite.receipt.issue':'suite.receipt.revoke';
        $principal=hash('sha256',json_encode([$actor['appId'],$actor['userId']],JSON_THROW_ON_ERROR));
        $result=Idempotency::execute($db,$req,$scope,$principal,['release'=>$release,'fields'=>$body],
            static function(Db $tx) use ($actor,$body,$release,$key,$principal) {
                if ($release===null) {
                    $id=hash('sha256',json_encode(['suite.receipt.issue',$principal,$key],JSON_THROW_ON_ERROR));
                    self::issue($tx,$actor,$body,$id);
                } else {
                    $id=$release;
                    self::revoke($tx,$actor,$body,$id);
                }
                return ['status'=>$release===null?201:200,'body'=>['id'=>$id]];
            },$key);
        // Replays return the original identifier and the current state, including later revocations.
        $current=self::receipt($db,$actor['appId'],$result['body']['id']);
        return $res->withJson(['release'=>$current,'replayed'=>$result['replayed']],$result['status']);
    }

    private static function issue(Db $tx,array $actor,array $body,string $id): void
    {
        $expiry=self::instant($body,'expires_at');
        $received=self::instant($body,'received_at');
        if ($expiry->getTimestamp()<=time()) HttpException::unprocessable('Choose a future expiry.','expires_at');
        if ($received->getTimestamp()>time()) HttpException::unprocessable('Receipt must have happened already.','received_at');
        $parent=$tx->first('SELECT * FROM suite_eligible_receipts WHERE receipt_id=? AND sample_id=?',
            [$body['receipt_id'],$body['sample_id']]);
        if (!$parent) HttpException::conflict('An exact, complete sample receipt is required.','receipt_ineligible');
        $bindings=[];
        foreach (self::PARENTS as $entity) {
            foreach (['_id','_version'] as $suffix) {
                $name=$entity.$suffix;
                if ($body[$name]!==$parent[$name]) HttpException::conflict('The sample receipt has changed.','stale_receipt');
                $bindings[]=$parent[$name];
            }
        }
        if ($body['manifest']!==json_decode($parent['manifest_json'],true,8,JSON_THROW_ON_ERROR)) {
            HttpException::conflict('Recheck all received containers and sample revisions.','stale_manifest');
        }
        if ($received->modify($body['utc_offset_minutes'].' minutes')->format('Y-m-d')!==$parent['received_date']) {
            HttpException::conflict('The local date of receipt does not match the recorded day.','receipt_date_mismatch');
        }
        if ($tx->first("SELECT id FROM suite_plot_receipts WHERE app_id=? AND sample_id=? AND status='active'",
            [$actor['appId'],$body['sample_id']])) {
            HttpException::conflict('Revoke the previous plot receipt before replacing it.','release_exists');
        }
        if ($tx->first("SELECT id FROM suite_plot_receipts WHERE app_id=? AND receipt_id=? AND status='active'
            AND (received_at<>? OR utc_offset_minutes<>?)",
            [$actor['appId'],$body['receipt_id'],$body['received_at'],$body['utc_offset_minutes']])) {
            HttpException::conflict('The same receipt already has a different recorded instant.','receipt_inconsistent');
        }
        $tx->execute("INSERT INTO suite_plot_receipts
            (id,app_id,code,site_id,site_version,trip_id,trip_version,sample_id,sample_version,receipt_id,receipt_version,
             manifest_json,plot_code,received_at,utc_offset_minutes,evidence_ref,expires_at,created_by,created_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [$id,$actor['appId'],'RC-'.strtoupper(substr($id,0,16)),...$bindings,$parent['manifest_json'],$body['plot_code'],
                $body['received_at'],$body['utc_offset_minutes'],$body['evidence_ref'],$body['expires_at'],$actor['userId'],gmdate('Y-m-d\TH:i:s\Z')]);
        AuditLog::record($tx,$actor,'suite.receipt.issue','suite_plot_receipt',$id,'Owner recorded a plot receipt.');
    }

    private static function revoke(Db $tx,array $actor,array $body,string $id): void
    {
        $row=self::receipt($tx,$actor['appId'],$id);
        if ($row['status']==='revoked' || $row['version']!==$body['version']) {
            HttpException::conflict('The release is no longer current.','stale_release');
        }
        $result=$tx->execute("UPDATE suite_plot_receipts SET status='revoked',version=version+1,revoked_by=?,
            revoked_at=?,revocation_ref=? WHERE id=? AND app_id=? AND version=? AND status='active'",
            [$actor['userId'],gmdate('Y-m-d\TH:i:s\Z'),$body['revocation_ref'],$id,$actor['appId'],$body['version']]);
        if ($result['changes']!==1) HttpException::conflict('The release changed during revocation.','stale_release');
        AuditLog::record($tx,$actor,'suite.receipt.revoke','suite_plot_receipt',$id,'Owner revoked a plot receipt.');
    }

    private static function receipt(Db $db,string $app,string $id): array
    {
        $row=$db->first("SELECT r.id,r.app_id,r.code,r.site_id,r.site_version,a.site_code,a.name site_name,
            r.trip_id,r.trip_version,r.sample_id,s.sample_code,r.sample_version,r.receipt_id,r.receipt_version,
            r.plot_code,r.received_at,r.utc_offset_minutes,r.expires_at,r.version,r.created_at,r.revoked_at,
            CASE WHEN r.status='revoked' THEN 'revoked' WHEN julianday(r.expires_at)<=julianday('now') THEN 'expired'
                WHEN x.id IS NULL THEN 'stale' ELSE 'active' END status
            FROM suite_plot_receipts r JOIN samples s ON s.id=r.sample_id JOIN sites a ON a.id=r.site_id
            LEFT JOIN suite_active_authorities x ON x.id=r.id AND x.app_id=r.app_id WHERE r.id=? AND r.app_id=?",[$id,$app]);
        if (!$row) HttpException::notFound('Plot receipt not found.');
        return $row;
    }
}
