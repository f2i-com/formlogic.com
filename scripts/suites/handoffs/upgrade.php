<?php
declare(strict_types=1);

/**
 * Run from the repository root:
 * php scripts/suites/handoffs/upgrade.php --catalogue .git/workspace/live7/catalogue
 *
 * PHP CLI with pdo_sqlite and zip. The argument is a read-only directory of
 * stock packs. No app installation, customer database or host is opened.
 * Each pair receives fresh temporary databases, populated before migration.
 * This tests the packs' own migration library. Guest HTTP and host permissions
 * are separate tests in matrix.py.
 */
namespace App\Handoff;

use PDO;
use RuntimeException;
use SoftnKit\Db;
use ZipArchive;

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/Rule.php';
require_once __DIR__.'/fixtures/Rows.php';

function verifyUpgrade(bool $ok,string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function readUpgradeJson(string $path): array
{
    return json_decode(file_get_contents($path),true,128,JSON_THROW_ON_ERROR);
}

/** Verify the full archive before loading its migration code or schema. */
function unpackUpgrade(string $base,string $code,string $dir): array
{
    static $library=null;
    verifyUpgrade(preg_match('/^FL-\d{3}$/D',$code)===1,'Invalid pack ID');
    $schema=readUpgradeJson(dirname(__DIR__,3)."/docs/connections/schemas/$code.json");
    $pack="$base/$code/pack";
    $info=readUpgradeJson("$pack/pack.json");
    $install=readUpgradeJson("$pack/install.json");
    $archive=$info['softnArchive'];
    verifyUpgrade(is_string($archive) && basename($archive)===$archive && str_ends_with($archive,'.softn')
        && $schema['code']===$code && $info['slug']===$schema['slug'] && $schema['version']==='1.0.0'
        && $schema['schema_version']===2 && $info['version']==='1.0.0' && $install['packMeta']['version']==='1.0.0'
        && $info['softnArchiveSha256']===$schema['staged_archive_sha256']
        && hash_file('sha256',"$pack/$archive")===$schema['staged_archive_sha256'],"$code stock pin mismatch");
    $zip=new ZipArchive();
    verifyUpgrade($zip->open("$pack/$archive",ZipArchive::RDONLY)===true,"$code archive");
    try {
        $manifest=json_decode($zip->getFromName('manifest.json'),true,128,JSON_THROW_ON_ERROR);
        $db=$manifest['databases'][0];
        $migration=$db['migrations'][0];
        verifyUpgrade($manifest['version']==='1.0.0' && $db['schemaVersion']===2 && $db['seedSql']==='backend/schema.sql'
            && count($db['migrations'])===1 && $migration['version']===2
            && preg_match('~^backend/migrations/002_[a-z_0-9]+\.sql$~D',$migration['file'])===1,"$code manifest");
        $bytes=$zip->getFromName('backend/vendor/softn-kit/Db.php');
        verifyUpgrade(is_string($bytes) && ($library===null || $bytes===$library),"$code uses a different Db implementation");
        if ($library===null) {
            $library=$bytes;
            verifyUpgrade(file_put_contents("$dir/Db.php",$bytes)===strlen($bytes),'Write verified Db.php');
            require "$dir/Db.php";
        }
        $folder="$dir/$code";
        verifyUpgrade(mkdir($folder,0700),"$code temporary directory");
        foreach ([$db['seedSql'],$migration['file']] as $file) {
            $sql=$zip->getFromName($file);
            verifyUpgrade(is_string($sql) && hash('sha256',$sql)===$schema['sql'][$file]
                && file_put_contents($folder.'/'.basename($file),$sql)===strlen($sql),"$code SQL mismatch $file");
        }
        $sql=str_replace("\r\n","\n",file_get_contents(__DIR__.'/003_handoff.sql'));
        verifyUpgrade(file_put_contents("$folder/003_handoff.sql",$sql)===strlen($sql),"$code migration write");
        return [$folder,basename($migration['file']),hash('sha256',$sql)];
    } finally {
        $zip->close();
    }
}

/** Compare every old table's typed rows, indexes, views and triggers. */
function upgradeSnapshot(PDO $db,bool $legacy): array
{
    $objects=$db->query("SELECT type,name,tbl_name,sql FROM sqlite_master ORDER BY type,name")->fetchAll(PDO::FETCH_ASSOC);
    $proof=[];
    foreach ($objects as $obj) {
        if ($legacy && str_starts_with($obj['tbl_name'],'suite_handoff_')) continue;
        $rows=[];
        if ($obj['type']==='table') {
            $name=$obj['name'];
            verifyUpgrade(preg_match('/^[a-zA-Z_0-9]+$/D',$name)===1,'Invalid table identifier');
            $filter=$legacy && $name==='app_migrations'?' WHERE version<=2':'';
            foreach ($db->query('SELECT * FROM "'.$name.'"'.$filter)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $rows[]=serialize($row);
            }
            sort($rows,SORT_STRING);
        }
        $proof[$obj['type'].'.'.$obj['name']]=[$obj,hash('sha256',serialize($rows)),count($rows)];
    }
    return $proof;
}

function inspectUpgrade(PDO $db,int $version,string $migration,string $checksum): void
{
    verifyUpgrade((int)$db->query('PRAGMA user_version')->fetchColumn()===$version
        && (int)$db->query('PRAGMA foreign_keys')->fetchColumn()===1
        && $db->query('PRAGMA foreign_key_check')->fetchAll()===[]
        && $db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN)===['ok'],'Version or integrity mismatch');
    $rows=$db->query('SELECT version,filename,checksum FROM app_migrations ORDER BY version')->fetchAll(PDO::FETCH_NUM);
    verifyUpgrade(count($rows)===$version-1 && end($rows)===[$version,$migration,$checksum],'Migration journal mismatch');
    $names=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name GLOB 'suite_handoff_*' ORDER BY name")
        ->fetchAll(PDO::FETCH_COLUMN);
    verifyUpgrade($names===($version===2?[]:['suite_handoff_decisions','suite_handoff_inbox','suite_handoff_releases',
        'suite_handoff_withdrawals']),'Unexpected handoff schema');
    foreach ($names as $name) verifyUpgrade((int)$db->query("SELECT COUNT(*) FROM $name")->fetchColumn()===0,'Migration wrote evidence');
}

function exerciseUpgrade(string $id,array $design,array $files,string $dir): int
{
    $pair=[$design['source'],$design['destination']];
    $stores=[];
    foreach ($pair as $index=>$code) {
        [$folder,$v2]=$files[$code];
        $db=new Db("sqlite:$dir/$id-$index.db");
        $db->ensureMigrated($folder,2,"$folder/schema.sql");
        inspectUpgrade($db->pdo(),2,$v2,hash_file('sha256',"$folder/$v2"));
        $stores[]=$db;
    }
    $seed=Rows::seed($id,$stores[0]->pdo(),$stores[1]->pdo());
    $group=Rule::group($id);
    require_once __DIR__."/rules/$group.php";
    $class=__NAMESPACE__.'\\'.$group;
    $check=static function(array $pair) use ($class,$id,$seed) {
        $s=$class::source($id,$pair[0]->pdo(),$seed['key'],$seed['input']);
        return [$s,$class::target($id,$pair[1]->pdo(),$seed['target'],$s['facts'],$s['match'])];
    };
    $expected=$check($stores);
    $count=0;
    foreach ($pair as $index=>$code) {
        [$folder,$v2,$sha]=$files[$code];
        $db=$stores[$index];
        $old=upgradeSnapshot($db->pdo(),true);
        $records=0;
        foreach ($old as [$obj,,$size]) {
            if (!in_array($obj['name'],['app_migrations','settings','app_settings','sqlite_sequence'],true)) $records+=$size;
        }
        verifyUpgrade($records>0,"$code empty fixture");
        $count+=$records;
        $dsn="sqlite:$dir/$id-$index.db";
        unset($db,$stores[$index]);
        // Rows::fill uses a recursive closure that may still reference the seeded PDO.
        gc_collect_cycles();
        $db=new Db($dsn);
        inspectUpgrade($db->pdo(),2,$v2,hash_file('sha256',"$folder/$v2"));
        verifyUpgrade(upgradeSnapshot($db->pdo(),true)===$old,"$code v2 reopen changed data");
        $db->ensureMigrated($folder,3,"$folder/schema.sql");
        inspectUpgrade($db->pdo(),3,'003_handoff.sql',$sha);
        verifyUpgrade(upgradeSnapshot($db->pdo(),true)===$old,"$code migration changed existing records or schema");
        $post=upgradeSnapshot($db->pdo(),false);
        unset($db);
        gc_collect_cycles();
        $db=new Db($dsn);
        $db->ensureMigrated($folder,3,"$folder/schema.sql");
        inspectUpgrade($db->pdo(),3,'003_handoff.sql',$sha);
        verifyUpgrade(upgradeSnapshot($db->pdo(),false)===$post,"$code v3 reopen was not idempotent");
        $stores[$index]=$db;
    }
    verifyUpgrade($check($stores)===$expected,"$id source or receiver changed after upgrade");
    return $count;
}

$base=$argc===3 && $argv[1]==='--catalogue'?realpath($argv[2]):false;
verifyUpgrade($base!==false && is_dir($base),'Usage: php scripts/suites/handoffs/upgrade.php --catalogue <stock-catalogue>');
$inventory=array_column(readUpgradeJson(dirname(__DIR__,3).'/docs/connections/design/connections.json')['connections'],null,'id');
$routes=array_merge(...array_values(Rule::GROUPS));
$codes=[];
foreach ($routes as $id) {
    $codes[$inventory[$id]['source']]=true;
    $codes[$inventory[$id]['destination']]=true;
}
verifyUpgrade(count(array_unique($routes))===20 && count($codes)===27,'Handoff inventory changed');
$dir=sys_get_temp_dir().'/formlogic-handoff-'.bin2hex(random_bytes(16));
verifyUpgrade(mkdir($dir,0700),'Cannot create disposable directory');
try {
    $files=[];
    foreach (array_keys($codes) as $code) $files[$code]=unpackUpgrade($base,$code,$dir);
    $total=0;
    foreach ($routes as $id) {
        $design=$inventory[$id];
        $n=exerciseUpgrade($id,$design,$files,$dir);
        echo "$id {$design['source']} / {$design['destination']} preserved $n data rows\n";
        $total+=$n;
    }
    echo "Passed 27 pinned packs, 40 populated v2 to v3 upgrades and reopens, $total data rows, 20 unchanged handoff checks.\n";
} finally {
    // The dedicated directory and immediate children above were created for this invocation only.
    gc_collect_cycles();
    foreach (glob($dir.'/*') as $file) {
        if (is_dir($file) && !is_link($file)) {
            foreach (glob($file.'/*') as $child) unlink($child);
            rmdir($file);
        } else {
            unlink($file);
        }
    }
    rmdir($dir);
}
