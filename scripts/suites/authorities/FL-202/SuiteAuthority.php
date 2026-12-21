<?php
declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use DateTimeZone;
use SlimCompat\App as Router;
use SlimCompat\Psr7\{Response, ServerRequest};
use SoftnKit\{AuditLog, Db, HttpException, Idempotency, TrustedContext};

/** Records the studio owner's explicit instruction for one immutable print scope. */
final class SuiteAuthority
{
    private const PATH='/api/suite/print-releases';
    private const SIZES=['A5'=>[148,210],'A4'=>[210,297],'A3'=>[297,420],
        '100x150mm'=>[100,150],'200x300mm'=>[200,300]];
    private const PARENTS=['selection','gallery','preview','session'];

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
            HttpException::forbidden('Use the owning FormLogic app to manage print releases.');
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
            $keys=['print_size','quantity','unit','evidence_ref','expires_at','confirm_authority'];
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
        if ($data['confirm_authority']!==true) HttpException::unprocessable('Record the studio owner’s confirmation.','confirm_authority');
        self::reference($data['evidence_ref'],'evidence_ref');
        if (!is_string($data['print_size']) || !isset(self::SIZES[$data['print_size']])) {
            HttpException::unprocessable('Choose an available print size.','print_size');
        }
        if (!is_int($data['quantity']) || $data['quantity']<1 || $data['quantity']>10000) {
            HttpException::unprocessable('Use a whole quantity between 1 and 10000.','quantity');
        }
        if ($data['unit']!=='prints') HttpException::unprocessable('Use the prints unit.','unit');
        if (!is_string($data['expires_at']) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$data['expires_at'])) {
            HttpException::unprocessable('Supply a UTC expiry with seconds.','expires_at');
        }
        return $data;
    }

    private static function write(Db $db,ServerRequest $req,Response $res,?string $release): Response
    {
        $actor=self::owner();
        $key=Idempotency::extractKey($req);
        if ($key===null) HttpException::unprocessable('An Idempotency-Key header is required.','idempotency_key');
        $body=self::body($req,$release!==null);
        $scope=$release===null?'suite.print.issue':'suite.print.revoke';
        $principal=hash('sha256',json_encode([$actor['appId'],$actor['userId']],JSON_THROW_ON_ERROR));
        $result=Idempotency::execute($db,$req,$scope,$principal,['release'=>$release,'fields'=>$body],
            static function(Db $tx) use ($actor,$body,$release,$key,$principal) {
                if ($release===null) {
                    $id=hash('sha256',json_encode(['suite.print.issue',$principal,$key],JSON_THROW_ON_ERROR));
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
        $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$body['expires_at'],new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d\TH:i:s\Z')!==$body['expires_at'] || $date->getTimestamp()<=time()) {
            HttpException::unprocessable('Choose a valid future expiry.','expires_at');
        }
        $parent=$tx->first('SELECT * FROM suite_eligible_selections WHERE selection_id=?',[$body['selection_id']]);
        if (!$parent) HttpException::conflict('An approved extra selection in a locked or delivered gallery is required.','selection_ineligible');
        $bindings=[];
        foreach (self::PARENTS as $entity) {
            foreach (['_id','_version'] as $suffix) {
                $name=$entity.$suffix;
                if ($body[$name]!==$parent[$name]) HttpException::conflict('The print selection has changed.','stale_selection');
                $bindings[]=$parent[$name];
            }
        }
        if ($tx->first("SELECT id FROM suite_print_releases WHERE app_id=? AND selection_id=? AND status='active'",
            [$actor['appId'],$body['selection_id']])) {
            HttpException::conflict('Revoke the previous release before replacing it.','release_exists');
        }
        [$width,$height]=self::SIZES[$body['print_size']];
        $tx->execute("INSERT INTO suite_print_releases
            (id,app_id,code,selection_id,selection_version,gallery_id,gallery_version,preview_id,preview_version,
             session_id,session_version,print_size,width_mm,height_mm,quantity,unit,evidence_ref,expires_at,created_by,created_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [$id,$actor['appId'],'PR-'.strtoupper(substr($id,0,16)),...$bindings,$body['print_size'],$width,$height,
                $body['quantity'],$body['unit'],$body['evidence_ref'],$body['expires_at'],$actor['userId'],gmdate('Y-m-d\TH:i:s\Z')]);
        AuditLog::record($tx,$actor,'suite.print.issue','suite_print_release',$id,'Studio owner recorded a print release.');
    }

    private static function revoke(Db $tx,array $actor,array $body,string $id): void
    {
        $row=self::receipt($tx,$actor['appId'],$id);
        if ($row['status']==='revoked' || $row['version']!==$body['version']) {
            HttpException::conflict('The release is no longer current.','stale_release');
        }
        $result=$tx->execute("UPDATE suite_print_releases SET status='revoked',version=version+1,revoked_by=?,
            revoked_at=?,revocation_ref=? WHERE id=? AND app_id=? AND version=? AND status='active'",
            [$actor['userId'],gmdate('Y-m-d\TH:i:s\Z'),$body['revocation_ref'],$id,$actor['appId'],$body['version']]);
        if ($result['changes']!==1) HttpException::conflict('The release changed during revocation.','stale_release');
        AuditLog::record($tx,$actor,'suite.print.revoke','suite_print_release',$id,'Studio owner revoked a print release.');
    }

    private static function receipt(Db $db,string $app,string $id): array
    {
        $row=$db->first("SELECT r.id,r.app_id,r.code,r.selection_id,s.selection_code,r.selection_version,r.gallery_id,r.gallery_version,
            r.preview_id,r.preview_version,r.session_id,r.session_version,r.print_size,r.width_mm,r.height_mm,r.quantity,r.unit,
            r.expires_at,r.version,r.created_at,r.revoked_at,
            CASE WHEN r.status='revoked' THEN 'revoked' WHEN julianday(r.expires_at)<=julianday('now') THEN 'expired'
                WHEN x.id IS NULL THEN 'stale' ELSE 'active' END status
            FROM suite_print_releases r JOIN selections s ON s.id=r.selection_id
            LEFT JOIN suite_active_authorities x ON x.id=r.id AND x.app_id=r.app_id WHERE r.id=? AND r.app_id=?",[$id,$app]);
        if (!$row) HttpException::notFound('Print release not found.');
        return $row;
    }
}
