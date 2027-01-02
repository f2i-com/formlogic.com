<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Services\NativeAppService;
use PDO;

/**
 * Shared checks for isolated, read-only specialist proposals. Only trusted
 * host code may construct the context. Never accept it from either guest.
 */
abstract class ReviewedReader
{
    /** Exact backend bytes used for these local installations. */
    /** These five are read by adapters of their own and never through this one. */
    private const ELSEWHERE=['FL-095','FL-096','FL-133','FL-181','FL-217'];

    public function __construct(protected NativeAppService $native) {}

    /** Shared preflight for reviewed local readers. No project access until grants are checked. */
    protected function verifyContext(string $id,string $operation,array $context,array $selected,array $excluded=[]): array
    {
        $entry=RouteCatalogue::entry($id);
        PolicyFailure::check(($context['route']??null)===$id && !NativeAppService::hasSandboxRootOverrides());
        PolicyFailure::check(in_array($operation,['propose','review','lookup'],true),'operation_not_permitted');
        RoutePolicy::authorizeRead($entry,$operation,$context);
        $fields=array_values(array_diff($entry['fields'],$excluded));
        PolicyFailure::check($fields!==[] && $selected===$fields && $selected===($context['permitted_fields']??null),'fields_required',422);
        foreach (['source','destination'] as $side) {
            $this->assertPack($context[$side.'_install'],$entry[$side],$context[$side.'_project']??'', $context[$side.'_pack']??'', $id);
        }
        PolicyFailure::check(is_string($context['record']??null) && $context['record']!==''
            && is_int($context['version']??null) && $context['version']>0,'stale_record',409);
        return $entry;
    }

    private function assertPack(string $app,string $code,string $project,string $claimed,string $route): void
    {
        PolicyFailure::check($claimed===$code && isset(ReviewedApps::HASH[$code]) && !in_array($code,self::ELSEWHERE,true) && $project!==''
            && $this->native->projectKey($app)===$project && $this->native->databaseAppId($app)===$app
            && $this->native->hasManagedDatabase($app),'instance_changed',409);
        $files=$this->native->project($app)['files'] ?? [];
        $backend=array_filter($files,static fn($k)=>str_starts_with($k,'backend/'),ARRAY_FILTER_USE_KEY);
        ksort($backend);
        $manifest=$this->native->installedManifest($app);
        PolicyFailure::check(($manifest['version']??null)===ReviewedApps::VERSION[$code] && ($manifest['backend']['entry']??null)==='backend/index.php'
            && ($manifest['databases'][0]['schemaVersion']??null)===ReviewedApps::SCHEMA[$code]
            && ReviewedApps::HASH[$code]===hash('sha256',json_encode($backend,JSON_THROW_ON_ERROR)),'unreviewed_backend',409);
    }

    protected function snapshot(string $app,callable $read): array
    {
        return $this->native->withDatabase($app,static function(PDO $db) use ($read) {
            $db->exec('PRAGMA query_only=ON');
            $db->beginTransaction();
            try { return $read($db); }
            finally { $db->rollBack(); }
        },requirePrimary:true);
    }

    protected static function one(PDO $db,string $sql,array $args,string $error='stale_record'): array
    {
        $q=$db->prepare($sql);
        $q->execute($args);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check(is_array($row) && $q->fetch()===false,$error,409);
        return $row;
    }

    protected static function mapping(array $c,string $key): array
    {
        $m=$c['local'][$key]??null;
        PolicyFailure::check(is_array($m) && is_string($m['value']??null) && $m['value']!==''
            && ($m['authority']??null)===$c['destination_install'] && is_int($m['revision']??null)
            && $m['revision']>0 && ($c['local_revisions'][$key]??null)===$m['revision'],'missing_mapping',409);
        return $m;
    }

    protected static function alias(array $c,string $key,string $subject): string
    {
        $binding=$c['alias_bindings'][$key]??null;
        PolicyFailure::check(is_array($binding) && ($binding['subject']??null)===$subject && is_string($binding['value']??null));
        return $binding['value'];
    }

    protected static function clock(string $date,string $time,array $c): DateTimeImmutable
    {
        PolicyFailure::check(in_array($c['zone']??null,DateTimeZone::listIdentifiers(),true),'invalid_instant',409);
        $zone=new DateTimeZone($c['zone']);
        $stamp=$date.' '.$time;
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$stamp,$zone);
        PolicyFailure::check($parsed && $parsed->format('Y-m-d H:i')===$stamp,'invalid_instant',409);
        // An ambiguous wall time needs a source-specified offset, which these legacy packs cannot supply.
        $t=$parsed->getTimestamp();
        foreach ($zone->getTransitions($t-86400,$t+86400) ?: [] as $transition) {
            $other=$t+$parsed->getOffset()-$transition['offset'];
            PolicyFailure::check($t===$other || $parsed->setTimestamp($other)->format('Y-m-d H:i')!==$stamp,'ambiguous_time',409);
        }
        return $parsed;
    }

    protected static function instant(DateTimeImmutable $dt): array
    {
        return ['value'=>$dt->format('Y-m-d\TH:i:sP'),'zone'=>$dt->getTimezone()->getName()];
    }
}
