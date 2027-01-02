<?php
declare(strict_types=1);

namespace FormLogic\Tests\Suites;

use PDO;
use RuntimeException;
use ZipArchive;

/** Synthetic, disposable data only. No existing release or reviewer decision is copied. */
final class AuthorityFixtures
{
    private static function check(bool $ok,string $message): void
    {
        if (!$ok) throw new RuntimeException($message);
    }

    private static function root(PDO $db): string
    {
        $root=realpath((string)getenv('WORKSPACE_TEST_ROOT'));
        $file=realpath((string)$db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file']);
        self::check(PHP_SAPI==='cli' && getenv('APP_ENV')==='testing' && $root && $file && is_file($file)
            && preg_match('~^fl-workspace-[a-z0-9_-]{6,}$~iD',basename($root))===1
            && str_starts_with($file,$root.DIRECTORY_SEPARATOR) && stat($file)['nlink']===1,'Expected disposable workspace DB');
        return $root;
    }

    /** Normal CLI guest handlers establish the source prerequisites in an isolated database. */
    private static function prepare(string $root,string $id,string $owner,string $appId,string $file): array
    {
        $repo=dirname(__DIR__,3);
        $case=json_decode(file_get_contents("$repo/docs/suites/authority-trials.json"),true,64,JSON_THROW_ON_ERROR)['cases'][$id];
        $pack=$case['source'];
        $dir=realpath((string)getenv('FORMLOGIC_TEST_CATALOGUE'))."/$pack/pack";
        $archive=json_decode(file_get_contents("$dir/pack.json"),true,32,JSON_THROW_ON_ERROR)['softnArchive'];
        self::check(basename($archive)===$archive && hash_file('sha256',"$dir/$archive")===$case['sourceArchive'],
            'The package is not the one of docs/suites/authority-trials.json. Repeat authorities/stage.py --record');
        $guest="$root/guests/$pack";
        $zip=new ZipArchive();
        self::check($zip->open("$dir/$archive",ZipArchive::RDONLY)===true,'Missing guest archive');
        $m=json_decode($zip->getFromName('manifest.json'),true,32,JSON_THROW_ON_ERROR)['databases'][0];
        $db=new PDO('sqlite:'.$file);
        for ($i=0;$i<$zip->numFiles;++$i) {
            $name=$zip->getNameIndex($i);
            if (!preg_match('~^(manifest\.json$|backend/.*[^/]$)~D',$name) || is_file("$guest/$name")) continue;
            self::check(!str_contains($name,'..') && (is_dir(dirname("$guest/$name")) || mkdir(dirname("$guest/$name"),0700,true))
                && file_put_contents("$guest/$name",$zip->getFromIndex($i))!==false,"Could not unpack $name");
        }
        $db->exec($zip->getFromName($m['seedSql']));
        foreach ($m['migrations'] as $step) $db->exec($zip->getFromName($step['file']));
        $db->exec('PRAGMA user_version='.(int)$m['schemaVersion']);
        $db=null;
        $zip->close();

        $env=array_intersect_key(getenv(),array_flip(['PATH','SystemRoot','WINDIR','TEMP','TMP','HOME','USERPROFILE','COMSPEC']));
        $env+=['APP_ENV'=>'testing','WORKSPACE_TEST_ROOT'=>$root,'FORMLOGIC_AUTHORITY_TEST_ROOT'=>$root,
            'FL_SUITE_FIXTURE_ROOT'=>$root,'FL_SUITE_FIXTURE_OWNER'=>$owner,'FORMLOGIC_USER_ID'=>$owner];
        $proc=proc_open([PHP_BINARY,__DIR__."/../authorities/$pack/acceptance.php",$guest,'--fixture',$appId,$file],
            [0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes,$root,$env);
        self::check(is_resource($proc),'Could not run guest fixture');
        fclose($pipes[0]);
        $out=stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        self::check(proc_close($proc)===0,"$id original fixture failed");
        return json_decode($out,true,32,JSON_THROW_ON_ERROR);
    }

    public static function seed(string $id,PDO $db,string $owner,string $appId,?int $older=null): array
    {
        $root=self::root($db);
        $file=$root.'/prereq-'.bin2hex(random_bytes(10)).'.sqlite';
        try {
            $sample=self::prepare($root,$id,$owner,$appId,$file);
            $origin=new PDO('sqlite:'.$file);
            $db->beginTransaction();
            try {
                $db->exec('PRAGMA defer_foreign_keys=ON');
                $site=match ($id) {
                    'C075'=>'business_name','C176'=>'org_name','C253','C260'=>'studio_name','C281'=>'practice_name',
                };
                $db->exec("UPDATE settings SET setup_completed=1,$site='Site A'");
                $names=$origin->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT GLOB 'sqlite_*'
                    AND name NOT GLOB 'suite_*' AND name NOT IN ('app_migrations','settings','idempotency_keys',
                        'van_route_receipts','audit_log') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
                $passes=$locked=[];
                foreach ($names as $table) {
                    self::check(preg_match('/^[a-z_0-9]+$/D',$table)===1,"Unsafe fixture name $table");
                    $rows=$origin->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
                    if (!$rows) continue;
                    if ($db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) {
                        // FL-045 ships a list of glass variants, and before 1.1.0 also sample panes and vans.
                        self::check($id==='C075' && in_array($table,['variants','vans','parts'],true),"Expected empty $table");
                        $own=match ($table) {
                            'parts'=>$sample['part_id'],
                            'vans'=>$origin->query('SELECT van_id FROM van_loads')->fetchColumn(),
                            default=>null,
                        };
                        $rows=array_filter($rows,static fn($row)=>$row['id']===$own);
                        if (!$rows) continue;
                        $rows=array_values($rows);
                    }
                    $columns=implode(',',array_keys($rows[0]));
                    $marks=implode(',',array_fill(0,count($rows[0]),'?'));
                    $insert=$db->prepare("INSERT INTO $table ($columns) VALUES ($marks)");
                    foreach ($rows as $row) {
                        // FL-208 deliveries and approved passes point to each other.
                        // Connect this optional back-reference only after both trigger checks can run.
                        if ($id==='C260' && $table==='deliveries' && $row['target_pass_id']!==null) {
                            $passes[]=[$row['target_pass_id'],$row['id']];
                            $row['target_pass_id']=null;
                        }
                        // FL-202 takes a selection only while its gallery is published.
                        if ($id==='C253' && $table==='galleries' && $row['status']!=='published') {
                            $locked[]=[$row['status'],$row['id']];
                            $row['status']='published';
                        }
                        $insert->execute(array_values($row));
                    }
                }
                foreach ($passes as $pass) {
                    $db->prepare('UPDATE deliveries SET target_pass_id=? WHERE id=?')->execute($pass);
                }
                foreach ($locked as $gallery) {
                    $db->prepare('UPDATE galleries SET status=? WHERE id=?')->execute($gallery);
                }
                self::check(!$db->query('PRAGMA foreign_key_check')->fetch() &&
                    ($older!==null && $older<3 ? (int)$db->query('PRAGMA user_version')->fetchColumn()===$older :
                        !$db->query('SELECT 1 FROM suite_active_authorities LIMIT 1')->fetchColumn()),'Invalid initial eligibility');
                $db->commit();
            } finally {
                if ($db->inTransaction()) $db->rollBack();
            }
        } finally {
            $origin=null;
            gc_collect_cycles();
            if (is_file($file)) unlink($file);
        }

        $now=gmdate('Y-m-d\TH:i:s\Z');
        [$source,$answers]=match ($id) {
            'C075'=>[$sample['load_id'],['route_ref'=>$sample['route_ref'],'confirmed'=>true]],
            'C176'=>[$sample['sample_id'],['plot_code'=>$sample['plot_code'],'received_at'=>$sample['received_at'],
                'utc_offset_minutes'=>0,'confirm_measurement'=>true]],
            'C253'=>[$sample['selection_id'],['quantity'=>3,'confirm_authority'=>true]],
            'C260'=>[$sample['bookId'],['edition_ref'=>'ED-002','proof_ref'=>'PROOF-002','quantity'=>5,'approved_at'=>$now,
                'confirmed_manifest'=>true,'confirmed_edition'=>true,'confirmed_proof'=>true,'confirmed_quantity'=>true,
                'confirmed_private'=>true]],
            'C281'=>[$sample['requirementId'],['award_ref'=>'AWARD-002','awarded_at'=>$now,'signed_at'=>$now,
                'delivery_date'=>$sample['deliveryDate'],'confirmed_award'=>true,'confirmed_signed'=>true,'confirmed_delivery'=>true]],
        };
        return ['source'=>$source,'answers'=>$answers,'expires'=>time()+172800,'evidence'=>'TEST-SIGN-02',
            'fixture'=>array_intersect_key($sample,array_flip(['sku','service_date','quantity']))];
    }

    public static function destination(string $id,PDO $db,array $seed): string
    {
        self::root($db);
        require_once __DIR__.'/../handoffs/fixtures/Rows.php';
        $peer=\FormLogic\Services\Workspace\AcceptedAuthority::PLANS[$id][1];
        $meta=\FormLogic\Services\Workspace\RequestCatalogue::pack($peer);
        $db->exec("UPDATE {$meta['settings']} SET setup_completed=1,{$meta['site']}='Site A'");
        $day=gmdate('Y-m-d');
        $answers=$seed['answers'];
        $active=['status'=>'active'];
        $rows=match ($id) {
            'C075'=>['skus'=>$active+['sku_code'=>$seed['fixture']['sku'],'uom'=>'pane'],
                'orders'=>['order_number'=>'ORD1','order_date'=>$day,'customer_reference'=>$answers['route_ref'],
                    'due_date'=>$seed['fixture']['service_date'],'status'=>'open'],
                'lines'=>['order_id'=>'1','sku_id'=>'1','ordered_qty'=>$seed['fixture']['quantity'],'picked_qty'=>0,
                    'outstanding_qty'=>$seed['fixture']['quantity'],'status'=>'open']],
            'C176'=>['plots'=>$active+['plot_code'=>$answers['plot_code']],'species'=>$active,
                'cohorts'=>$active+['plot_id'=>'1','original_planted_count'=>1],
                'visits'=>['plot_id'=>'1','visit_code'=>'VISIT1','visit_date'=>substr($answers['received_at'],0,10),'status'=>'completed'],
                'observations'=>['status'=>'recorded','plot_id'=>'1','cohort_id'=>'1','visit_id'=>'1','original_planted_snapshot'=>1,
                    'original_surviving_count'=>1,'original_survival_bps'=>10000]],
            'C260','C253'=>['clients'=>$active,'jobs'=>['job_code'=>'JOB2','status'=>'draft','job_type'=>'other',
                'delivery_date'=>$day,'quantity'=>$answers['quantity'],'unit_label'=>$id==='C253'?'prints':'copies',
                'width_mm'=>210,'height_mm'=>297]],
            'C281'=>['projects'=>$active+['start_date'=>$day,'baseline_due_date'=>$answers['delivery_date'],
                'approved_due_date'=>$answers['delivery_date']],
                'milestones'=>['milestone_code'=>'M1','status'=>'planned','project_id'=>'1','is_internal'=>0,
                    'baseline_due_date'=>$answers['delivery_date'],'approved_due_date'=>$answers['delivery_date']]],
        };
        foreach ($rows as $table=>$_) self::check(!$db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn(),"Expected empty $table");
        \App\Handoff\Rows::fill($db,$rows);
        return '1';
    }
}
