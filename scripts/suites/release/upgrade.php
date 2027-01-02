<?php
declare(strict_types=1);

use FormLogic\Tests\Suites\AuthorityFixtures;
use App\Handoff\{Rule,Rows};

require_once __DIR__.'/../handoffs/Rule.php';
require_once __DIR__.'/../handoffs/fixtures/Rows.php';
require_once __DIR__.'/authority-fixtures.php';

function expectUpgrade(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}

function snapshot(PDO $db,?array $filter=null): array
{
    $objects=$db->query('SELECT type,name,tbl_name,sql FROM sqlite_master ORDER BY type,name')->fetchAll(PDO::FETCH_ASSOC);
    $state=[];
    foreach ($objects as $object) {
        $name=$object['name'];
        $index=$object['type'].'.'.$name;
        if ($filter!==null && !isset($filter[$index])) continue;
        $rows=[];
        if ($object['type']==='table' && $name!=='app_migrations') {
            expectUpgrade(preg_match('/^[a-z_0-9]+$/iD',$name)===1,'Invalid table');
            foreach ($db->query("SELECT * FROM [$name]")->fetchAll(PDO::FETCH_ASSOC) as $row) $rows[]=serialize($row);
            sort($rows,SORT_STRING);
        }
        $state[$index]=[$object,hash('sha256',serialize($rows)),count($rows)];
    }
    return $state;
}

function checkDatabase(PDO $db,int $version): void
{
    expectUpgrade((int)$db->query('PRAGMA user_version')->fetchColumn()===$version
        && $db->query('PRAGMA integrity_check')->fetchColumn()==='ok'
        && !$db->query('PRAGMA foreign_key_check')->fetch(),'Upgrade integrity failed');
}

$tmp=realpath((string)getenv('WORKSPACE_TEST_ROOT'));
expectUpgrade(PHP_SAPI==='cli' && $tmp && getcwd()===$tmp && getenv('APP_ENV')==='testing'
    && preg_match('/^fl-workspace-[a-z0-9_-]+$/D',basename($tmp))===1,'Temporary test directory required');
$groups=json_decode(file_get_contents('cases.json'),true,32,JSON_THROW_ON_ERROR);
/** The migration runner of one package. See runner() in upgrade.py. */
function kit(string $name,string $file): object
{
    expectUpgrade(preg_match('/^Kit_[0-9a-f]{12}$/D',$name)===1,'Invalid runner');
    require_once getcwd()."/$name.php";
    $class="$name\\Db";
    return new $class("sqlite:$file");
}

foreach ($groups as $id=>$apps) {
    $stores=$dbs=[];
    foreach ($apps as $code=>$versions) {
        $db=kit($versions['old'],"$tmp/$id-$code.sqlite");
        $db->ensureMigrated("$tmp/$code/old",$versions['before'],"$tmp/$code/old/schema.sql");
        $stores[$code]=$db;
        $dbs[]=$db->pdo();
        checkDatabase($db->pdo(),$versions['before']);
    }
    if (count($apps)===2) {
        $data=Rows::seed($id,...$dbs);
        $group=Rule::group($id);
        require_once __DIR__."/../handoffs/rules/$group.php";
        $rule='App\\Handoff\\'.$group;
        $resolve=static function(array $dbs) use ($rule,$id,$data) {
            $s=$rule::source($id,$dbs[0],$data['key'],$data['input']);
            return [$s,$rule::target($id,$dbs[1],$data['target'],$s['facts'],$s['match'])];
        };
        $prior=$resolve($dbs);
    } elseif (str_starts_with($id,'C')) {
        AuthorityFixtures::seed($id,$dbs[0],'upgrade-owner','upgrade-guest',$versions['before']);
    } else {
        $table=$dbs[0]->query("SELECT name FROM sqlite_master WHERE type='table' AND name IN ('settings','app_settings')")->fetchColumn();
        if ($table && !$dbs[0]->query("SELECT 1 FROM $table")->fetchColumn()) Rows::fill($dbs[0],[$table=>[]]);
    }
    $dbs=[];
    foreach ($apps as $code=>$v) {
        $db=$stores[$code];
        $pre=snapshot($db->pdo());
        $count=array_sum(array_column($pre,2));
        expectUpgrade($count>0,"$code needs populated tables");
        $old=$db->pdo()->query('SELECT * FROM app_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
        unset($stores[$code],$db);
        gc_collect_cycles();
        $db=kit($v['new'],"$tmp/$id-$code.sqlite");
        $db->ensureMigrated("$tmp/$code/new",$v['after'],"$tmp/$code/new/schema.sql");
        checkDatabase($db->pdo(),$v['after']);
        expectUpgrade(snapshot($db->pdo(),$pre)===$pre,"$code prior rows or schema changed");
        $journal=$db->pdo()->query('SELECT * FROM app_migrations ORDER BY version')->fetchAll(PDO::FETCH_ASSOC);
        expectUpgrade(array_slice($journal,0,count($old))===$old,"$code journal mismatch");
        $post=snapshot($db->pdo());
        unset($db);
        $db=kit($v['new'],"$tmp/$id-$code.sqlite");
        $db->ensureMigrated("$tmp/$code/new",$v['after'],"$tmp/$code/new/schema.sql");
        checkDatabase($db->pdo(),$v['after']);
        expectUpgrade(snapshot($db->pdo())===$post,"$code changed on reopening");
        $dbs[]=$db->pdo();
        $stores[$code]=$db;
        echo "$id $code ".$v['before'].' to '.$v['after']." preserved $count\n";
    }
    if (count($apps)===2) expectUpgrade($resolve($dbs)===$prior,"$id changed facts");
}
