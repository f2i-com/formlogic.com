<?php
declare(strict_types=1);
use FormLogic\Services\{FolderPackCatalog,NativeAppService,NativeAppVersions,SoftnPackCatalog};
use FormLogic\Services\Suites\SuitePackage;

function ensureTrial(bool $ok,string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function readTrialJson(string $path): array
{
    return json_decode((string)file_get_contents($path),true,128,JSON_THROW_ON_ERROR);
}

/** @return array{0:array,1:array} The native project and the facts the pins hold about it. */
function stockProject(string $path,string $code,string $slug,?array $pin,string $directory): array
{
    $pack="$path/$code/pack";
    $info=readTrialJson("$pack/pack.json");
    ensureTrial($info['slug']===$slug && ($pin===null || $info['version']===$pin['version'])
        && $info['softnArchive']===$slug.'.softn'
        && hash_file('sha256',"$pack/$slug.softn")===$info['softnArchiveSha256'],'archive mismatch');
    // Avoid scanning both entire inventories for each guest. The installer
    // revalidates the original global pins against this byte-identical subset.
    ensureTrial(mkdir("$directory/$slug",0700,true),'could not isolate catalogue entry');
    foreach (['pack.json','install.json',"$slug.softn"] as $name) {
        ensureTrial(copy("$pack/$name","$directory/$slug/$name")
            && hash_file('sha256',"$pack/$name")===hash_file('sha256',"$directory/$slug/$name"),'source copy mismatch');
    }
    $reviewed=SuitePackage::inspect(new SoftnPackCatalog($directory),(new FolderPackCatalog())->load(),$slug);
    ensureTrial($pin===null || $reviewed['pin']===$pin,'inspected package pin mismatch');
    return [$reviewed['pack']['apps'][0]['nativeProject'],$reviewed['pin']];
}

function guest(NativeAppService $native,string $app,int $generation,string $path='/api/bootstrap',?array $body=null): array
{
    $user=['appId'=>$app,'userId'=>'synthetic-owner','roleId'=>'owner'];
    $res=$native->containerRequest($app,['method'=>$body===null?'GET':'POST','path'=>$path,'query'=>'',
        'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
        'bodyBase64'=>$body===null?'':base64_encode(json_encode($body,JSON_THROW_ON_ERROR))],
        $user+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$user],$generation,[],true);
    ensureTrial(in_array($res['status'],[200,201],true),$path.' unavailable '.$res['status']);
    return json_decode(base64_decode($res['bodyBase64'],true),true,128,JSON_THROW_ON_ERROR);
}

function seedTrial(NativeAppService $native,string $code,string $app): void
{
    $name='Trial '.substr($code,3);
    if ($code==='FL-117') {
        guest($native,$app,1,'/api/setup',['site_name'=>$name,'site_code'=>'MINE','region_name'=>'Trial',
            'day_shift_start'=>'06:00','day_shift_hours'=>12,'night_shift_start'=>'18:00','shift_pattern'=>'2x12h',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','duration_unit'=>'min','version'=>1]);
        guest($native,$app,1,'/api/assets',['asset_code'=>'EXC-001','name'=>'Excavator','fleet_class'=>'excavator',
            'circuit_area'=>'West','owner_contractor'=>'Example']);
    } elseif ($code==='FL-125') {
        guest($native,$app,1,'/api/setup',['org_name'=>$name,'version'=>1,'load_demo'=>false]);
        guest($native,$app,1,'/api/sites',['site_code'=>'SITE-A','name'=>'Site A']);
    } elseif ($code==='DogWalking') {
        // The older releases of this app and the next one store no business name. A record of the app's own takes its place.
        guest($native,$app,1,'/api/walks',['dog_name'=>'Biscuit','client_name'=>'Trial client','phone'=>'0400 000 000',
            'suburb'=>'Newtown','walk_date'=>date('Y-m-d',strtotime('+7 days')),'start_time'=>'09:00','minutes'=>30,'notes'=>'Side gate']);
    } elseif ($code==='FoodOrders') {
        guest($native,$app,1,'/api/menu',['name'=>'Trial dish','price_cents'=>1250,'active'=>true]);
    } else {
        // The existing settings singleton is the only synthetic direct write.
        $table=in_array($code,['FL-091','FL-115','FL-145','FL-167'],true)?'app_settings':'settings';
        $column=match ($code) {
            'FL-001'=>'depot_name', 'FL-013'=>'contractor_name', 'FL-054'=>'office_name', 'FL-085'=>'shop_name',
            'FL-091','FL-111','FL-113','FL-115','FL-116','FL-119','FL-164'=>'site_name',
            'FL-103'=>'property_name', 'FL-112'=>'quarry_site','FL-114','FL-236'=>'company_name',
            'FL-136'=>'facility_name','FL-146','FL-232'=>'agency_name','FL-169'=>'provider_name',
            'FL-202','FL-208','FL-228'=>'studio_name','FL-229'=>'practice_name','FL-230'=>'programme_name',
            'FL-145','FL-167','FL-215','FL-233','FL-234','FL-235','FL-240'=>'organisation_name',
            'FL-019','FL-045','FL-242','FL-250'=>'business_name',
            default=>null,
        };
        $native->withDatabase($app,static function(PDO $db) use ($table,$column,$name) {
            if ($column===null) {
                // The other 215 apps: the first name in the settings row, whatever the app calls it.
                $table=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('settings','app_settings','business_settings') ORDER BY name DESC")->fetchColumn();
                $fields=$table?$db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC):[];
                $column=array_column(array_filter($fields,static fn($f)=>str_ends_with($f['name'],'_name')),'name')[0]??null;
                ensureTrial(is_string($column),'no name in the settings');
            }
            $q=$db->prepare("UPDATE $table SET $column=?");
            $q->execute([$name]);
            ensureTrial($q->rowCount()===1,'settings singleton not initialised');
        },true);
    }
}

function validateTrial(NativeAppService $native,string $app,array $pin,int $version): void
{
    $project=$native->project($app);
    ensureTrial($native->hasManagedDatabase($app) && $native->databaseAppId($app)===$app
        && $project['version']===$version && SuitePackage::projectDigest($project)===$pin['project']
        && $native->installedManifest($app)['version']===$pin['version'],'project or generation mismatch');
}

function tableQuote(string $identifier): string
{
    return '"'.str_replace('"','""',$identifier).'"';
}

/** Compare every original column. New tables and columns may be added. */
function stateTrial(NativeAppService $native,string $app,?array $reference=null): array
{
    return $native->withDatabase($app,static function(PDO $db) use ($reference) {
        ensureTrial($db->query('PRAGMA integrity_check')->fetchColumn()==='ok'
            && $db->query('PRAGMA foreign_key_check')->fetchAll()===[],'database integrity');
        $tables=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
            ->fetchAll(PDO::FETCH_COLUMN);
        $state=['schema'=>(int)$db->query('PRAGMA user_version')->fetchColumn(),'tables'=>$tables,'records'=>[]];
        foreach ($reference['tables']??$tables as $table) {
            $name=tableQuote($table);
            $keys=$db->query("PRAGMA table_info($name)")->fetchAll(PDO::FETCH_COLUMN,1);
            $original=$reference['records'][$table]['keys']??$keys;
            ensureTrial($keys && !array_diff($original,$keys),'missing original column '.$table);
            $fields=implode(',',array_map('tableQuote',$original));
            // The sole expected append to an original table is a migration log: the app's own,
            // or from SoftN 0.0.63 the host's, which applies declared migrations before the app starts.
            // Keep existing receipts byte-for-byte and verify the new ones below.
            $filter=in_array($table,['app_migrations','_softn_migrations'],true) && $reference?' WHERE version<='.(int)$reference['schema']:'';
            $rows=$db->query("SELECT $fields FROM $name".$filter)->fetchAll(PDO::FETCH_NUM);
            $signatures=array_map(static fn($row)=>hash('sha256',serialize($row)),$rows);
            sort($signatures);
            $state['records'][$table]=['keys'=>$original,'count'=>count($signatures),
                'digest'=>hash('sha256',implode('',$signatures))];
            if ($reference) ensureTrial($state['records'][$table]===$reference['records'][$table],'records changed '.$table);
        }
        if (in_array('app_migrations',$tables,true)) {
            $state['migrations']=$db->query('SELECT version,filename,checksum,applied_at FROM app_migrations ORDER BY version')
                ->fetchAll(PDO::FETCH_ASSOC);
        }
        if (in_array('_softn_migrations',$tables,true)) {
            $state['hostMigrations']=$db->query('SELECT version,file AS filename,checksum,applied_at FROM _softn_migrations ORDER BY version')
                ->fetchAll(PDO::FETCH_ASSOC);
        }
        return $state;
    },true);
}

if (PHP_SAPI!=='cli' || $argc!==6 || getenv('APP_ENV')!=='testing' || getenv('FORMLOGIC_REHEARSAL')!=='1') exit(1);
$root=dirname(__DIR__,3);
$work=realpath("$root/.git/workspace");
$base=realpath($argv[4]);
$host=realpath($argv[5]);
$tmp=realpath($argv[1]);
$code=$argv[2];
ensureTrial($work && $base && $host && $tmp && str_starts_with($host,$work.DIRECTORY_SEPARATOR) && preg_match('/^(FL-[0-9]{3}|DogWalking|FoodOrders)$/D',$code)
    && str_starts_with(basename($tmp),'fl-native-upgrade-') && realpath(sys_get_temp_dir())===dirname($tmp)
    && scandir($tmp)===['.','..'] && is_file("$host/formlogic/backend/config/suite-candidate-guard.php")
    && !is_file("$host/formlogic/backend/.env"),'temporary root required');
require "$root/formlogic/backend/vendor/autoload.php";
ensureTrial(!NativeAppService::hasSandboxRootOverrides(),'sandbox override');
$marker=readTrialJson("$host/candidate-build.json");
$slug=readTrialJson("$base/$code/pack/pack.json")['slug'];
$path="$host/formlogic/backend/resources/suites/pack-pins.json";
ensureTrial($marker['pins']===$argv[3] && $argv[3]===SuitePackage::DIGEST && hash('sha256',file_get_contents($path))===$argv[3]
    && readTrialJson("$host/catalogue/$code/pack/pack.json")['slug']===$slug,'candidate mismatch');
$pin=readTrialJson($path)[$slug];
$result=['code'=>$code,'slug'=>$slug,'original'=>null,'candidate'=>$pin['version'],'stage'=>'inventory'];
try {
    [$a,$old]=stockProject($base,$code,$slug,null,"$tmp/older");
    [$b]=stockProject("$host/catalogue",$code,$slug,$pin,"$tmp/candidate");
    $result['original']=$old['version'];
    $native=new NativeAppService("$tmp/work");
    $app='trial-'.bin2hex(random_bytes(10));
    $result['stage']='install';
    $native->install($app,$a,0,null,['by'=>'synthetic-owner','how'=>'pack']);
    validateTrial($native,$app,$old,1);
    guest($native,$app,1);
    $result['stage']='seed';
    seedTrial($native,$code,$app);
    $before=stateTrial($native,$app);
    ensureTrial($before['schema']===$old['schema'],'unexpected starting schema');
    $made=['FL-117'=>'assets','FL-125'=>'sites','DogWalking'=>'walks','FoodOrders'=>'menu_items'][$code]??null;
    if ($made!==null) {
        ensureTrial($before['records'][$made]['count']===1,'missing API data');
    }
    $result['oldSchema']=$before['schema'];
    $result['originalRows']=array_sum(array_column($before['records'],'count'));
    $result['stage']='backup';
    $backup=$native->captureForBackup($app,"$tmp/stock.sqlite",null,true);
    ensureTrial($backup['databasePath']!==null && is_file($backup['databasePath']),'snapshot missing');
    $result['stage']='upgrade';
    $native->install($app,$b,1,null,['by'=>'synthetic-owner','how'=>'upload']);
    validateTrial($native,$app,$pin,2);
    guest($native,$app,2);
    $after=stateTrial($native,$app,$before);
    $result['newSchema']=$after['schema'];
    $result['addedTables']=array_values(array_diff($after['tables'],$before['tables']));
    ensureTrial($after['schema']===$pin['schema'],'unexpected upgraded schema');
    $expected=[];
    foreach ($native->installedManifest($app)['databases'][0]['migrations']??[] as $m) {
        if ($m['version']>$before['schema']) {
            $expected[$m['version']]=[basename($m['file']),hash('sha256',$b['files'][$m['file']])];
        }
    }
    $receipts=[];
    foreach ([...$after['migrations']??[],...$after['hostMigrations']??[]] as $m) {
        if ($m['version']<=$before['schema']) continue;
        ensureTrial(!isset($receipts[$m['version']]),'migration applied twice');
        $receipts[$m['version']]=[basename($m['filename']),$m['checksum']];
    }
    ksort($receipts);
    ensureTrial($receipts===$expected,'migration receipts do not match guest source');
    $result['verifiedMigrations']=array_keys($receipts);
    $result['stage']='optimistic lock';
    try {
        $native->install($app,$b,1,null,['by'=>'synthetic-owner','how'=>'upload']);
        throw new LogicException('stale upload accepted');
    } catch (RuntimeException $e) {
        ensureTrial($e->getCode()===409,'wrong rejection for stale upload');
    }
    validateTrial($native,$app,$pin,2);
    $result['stage']='snapshot recovery';
    $spare=new NativeAppService("$tmp/recovered");
    $restored=$spare->restore($app,$backup['project'],$backup['databasePath'],$backup['hostConfig']);
    ensureTrial($restored['database']==='restored' && $restored['cryptoMaterial']==='restored','restore incomplete');
    validateTrial($spare,$app,$old,$restored['version']);
    guest($spare,$app,$restored['version']);
    ensureTrial(stateTrial($spare,$app)===$before,'backup did not reproduce starting state');
    $result['snapshot']='restored';
    $result['stage']='version history';
    $history=new NativeAppVersions($native);
    $warnings=[];
    foreach ($native->installedManifest($app)['databases'][0]['migrations']??[] as $m) {
        if ($m['version']>$before['schema']) $warnings[]=$m['file'];
    }
    ensureTrial($history->get($app,1)['databaseAhead']===$warnings,'incorrect migration warning before rollback');
    try {
        $rollback=$history->restore($app,1,2,'synthetic-owner');
    } catch (RuntimeException|InvalidArgumentException $e) {
        $result['history']='refused';
        $result['historyCode']=$e->getCode();
        validateTrial($native,$app,$pin,2);
        guest($native,$app,2);
        ensureTrial(stateTrial($native,$app,$before)===$after,'refusal changed the installed app');
        throw new RuntimeException('history refused, updated app preserved',0,$e);
    }
    if (isset($rollback)) {
        ensureTrial($rollback['restored']===1 && $rollback['version']===3,'rollback history mismatch');
        ensureTrial($rollback['databaseAhead']===$warnings,'incorrect migration warning after rollback');
        $result['warnings']=$warnings;
        validateTrial($native,$app,$old,3);
        guest($native,$app,3);
        $reverted=stateTrial($native,$app,$before);
        ensureTrial($reverted===$after,'version history changed schema or migration receipts');
        $result['history']=$after['schema']===$before['schema']?'restored':'restored on newer schema';
        $result['stage']='reapply';
        $native->install($app,$b,3,null,['by'=>'synthetic-owner','how'=>'upload']);
        validateTrial($native,$app,$pin,4);
        guest($native,$app,4);
        ensureTrial(stateTrial($native,$app,$before)===$after,'reapply changed the installation');
    }
    $result['stage']='complete';
} catch (Throwable $e) {
    $result['failure']=get_class($e).' / '.$e->getCode().' / '.substr(str_replace($tmp,'[temporary]',$e->getMessage()),0,155);
}
echo json_encode($result,JSON_THROW_ON_ERROR);
