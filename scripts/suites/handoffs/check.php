<?php
declare(strict_types=1);
namespace App\Handoff;
use PDO;
use DomainException;
use RuntimeException;
use ZipArchive;

require_once __DIR__.'/Rule.php';
require_once __DIR__.'/fixtures/Rows.php';

if (PHP_SAPI!=='cli') exit(1);
$root=dirname(__DIR__,3);
$read=fn(string $file)=>json_decode(file_get_contents($file),true,128,JSON_THROW_ON_ERROR);
$design=array_column($read($root.'/docs/connections/design/connections.json')['connections'],null,'id');
function ensure(bool $pass,string $why): void
{
    if (!$pass) throw new RuntimeException($why);
}
function refused(callable $fn,?array $old=null): void
{
    try { $value=$fn(); }
    catch (DomainException) { return; }
    ensure($old!==null && $value!==$old,'Unexpected acceptance');
}

foreach (array_slice($argv,1) ?: array_merge(...array_values(Rule::GROUPS)) as $id) {
    echo $id.' ';
    $group=Rule::group($id);
    require_once __DIR__."/rules/$group.php";
    $class=__NAMESPACE__.'\\'.$group;
    $d=$design[$id];
    $open=static function(string $code) use ($root,$read): PDO {
        $db=new PDO('sqlite::memory:');
        $db->exec('PRAGMA foreign_keys=ON');
        $schema=$read($root."/docs/connections/schemas/$code.json");
        $path=(getenv('FORMLOGIC_TEST_CATALOGUE')?:$root.'/.git/workspace/live7/catalogue')."/$code/pack/";
        $file=$path.$read($path.'pack.json')['softnArchive'];
        ensure(hash_file('sha256',$file)===$schema['staged_archive_sha256'],$file);
        $z=new ZipArchive();
        ensure(true===$z->open($file,ZipArchive::RDONLY),$file);
        foreach ($schema['sql'] as $sql=>$sha) {
            $bytes=$z->getFromName($sql);
            ensure(is_string($bytes) && hash('sha256',$bytes)===$sha,$sql);
            $db->exec($bytes);
        }
        return $db;
    };
    $a=$open($d['source']);
    $b=$open($d['destination']);
    $seed=Rows::seed($id,$a,$b);
    $source=fn($input)=>$class::source($id,$a,$seed['key'],$input);
    $s=$source($seed['input']);
    ensure($s['claim']!=='' && is_string($s['claim']) && !empty($s['snapshot']),'Missing claim or proof');
    ensure(!array_diff($d['fields'],array_keys($s['facts'])) && count($s['facts'])===count($d['fields']),'Fields');
    $target=fn()=>$class::target($id,$b,$seed['target'],$s['facts'],$s['match']);
    $t=$target();
    ensure($t!==[] && $t===$target() && $s===$source($seed['input']),'Unstable snapshot');
    ensure(count($seed['invalid'])>0,'Add negative cases');
    foreach ([...$seed['invalid'],['unexpected'=>true]+$seed['input']] as $bad) refused(fn()=>$source($bad));
    // A valid local record can still point to the wrong receiver. Require the
    // source to pass first so a rejected input cannot mask a missing target guard.
    foreach ($seed['invalidTarget']??[] as $bad) {
        $wrong=$source($bad);
        refused(fn()=>$class::target($id,$b,$seed['target'],$wrong['facts'],$wrong['match']));
    }
    $a->exec($seed['staleSource']);
    refused(fn()=>$source($seed['input']),$s);
    $b->exec($seed['staleTarget']);
    refused($target,$t);
    $negative=count($seed['invalid'])+count($seed['invalidTarget']??[]);
    echo $negative." negative cases, schema, mapping and revision checks passed\n";
}
