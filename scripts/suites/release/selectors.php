<?php
declare(strict_types=1);
use FormLogic\Services\SuiteSetup\PairForms;
use App\Handoff\{Rows,Rule};
if (PHP_SAPI!=='cli' || $argc!==2) exit(1);
$base=dirname(__DIR__).'/handoffs';
$root=dirname(__DIR__,3);
require_once $root.'/formlogic/backend/vendor/autoload.php';
require_once $base.'/fixtures/Rows.php';
require_once $base.'/Rule.php';
$read=fn($f)=>json_decode(file_get_contents($f),true,512,JSON_THROW_ON_ERROR);
$design=array_column($read($root.'/docs/connections/design/connections.json')['connections'],null,'id');
$fail=0;
foreach (array_merge(...array_values(Rule::GROUPS)) as $id) {
    try {
        $group=Rule::group($id);
        require_once "$base/rules/$group.php";
        $rule='App\\Handoff\\'.$group;
        $dbs=[];
        foreach (['source','destination'] as $side) {
            $code=$design[$id][$side];
            $pack=$argv[1]."/$code/pack/";
            $meta=$read($pack.'pack.json');
            $z=new ZipArchive();
            if ($z->open($pack.$meta['softnArchive'],ZipArchive::RDONLY)!==true) throw new Exception($code);
            $db=$dbs[]=new PDO('sqlite::memory:');
            $db->exec('PRAGMA foreign_keys=ON');
            $manifest=json_decode($z->getFromName('manifest.json'),true,128,JSON_THROW_ON_ERROR)['databases'][0];
            foreach ([$manifest['seedSql'],...array_column($manifest['migrations'],'file')] as $sql) {
                $db->exec($z->getFromName($sql));
            }
            $z->close();
        }
        [$a,$b]=$dbs;
        $seed=Rows::seed($id,$a,$b);
        foreach ([[$a,true,'key'],[$b,false,'target']] as [$db,$source,$key]) {
            if (!in_array($seed[$key],array_column(PairForms::choices($id,$db,$source),'id'),true)) throw new Exception($key);
        }
        $form=PairForms::describe($id,$a,$b,$seed['key'],$seed['target']);
        $answers=array_intersect_key($seed['input'],array_flip(array_column($form['fields'],'key')));
        $input=PairForms::input($form,$answers);
        if ($input!=$seed['input']) {
            throw new Exception('Mismatch '.implode(',',array_keys(array_filter($input,fn($v,$k)=>$v!==($seed['input'][$k]??null),ARRAY_FILTER_USE_BOTH))));
        }
        $s=$rule::source($id,$a,$seed['key'],$input);
        $rule::target($id,$b,$seed['target'],$s['facts'],$s['match']);
        echo "$id OK\n";
    } catch (Throwable $e) {
        echo "$id ".basename($e->getFile()).':'.$e->getLine().' '.$e->getMessage()."\n";
        $fail++;
    }
}
exit($fail?1:0);
