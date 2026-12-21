<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Constants\AppPermissions;
use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService, NativeAppService, PackService, SandboxRunner, SoftnPackCatalog};
use FormLogic\Services\Workspace\{MiningContract, PolicyFailure, WorkspaceService};
use PDO;
use PHPUnit\Framework\TestCase;

/** Run with scripts/test-workspace.py. Never falls through to a developer installation. */
final class MiningWorkspaceTest extends TestCase
{
    private NativeAppService $native;
    private WorkspaceService $links;
    private PackService $pack;
    private AppService $apps;
    private MySQLConnection $mysql;
    private PDO $db;
    private string $tmp;
    private string $user;
    private array $previous=[];

    protected function setUp(): void
    {
        $root=getenv('WORKSPACE_TEST_ROOT');
        if (!$root) self::markTestSkipped('Use scripts/test-workspace.py with local mining projects.');
        $this->tmp=$root.'/'.bin2hex(random_bytes(6));
        mkdir($this->tmp,0700,true);
        $database=getenv('DB_DATABASE');
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D',$database);
        self::assertNotEquals(3306,(int)getenv('DB_PORT'));
        $this->mysql=new MySQLConnection(['host'=>'127.0.0.1','port'=>(int)getenv('DB_PORT'),'database'=>$database,
            'username'=>'root','password'=>getenv('DB_PASSWORD'),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci']);
        $this->db=$this->mysql->getConnection();
        self::assertSame(realpath("$root/data"),realpath($this->db->query('SELECT @@datadir')->fetchColumn()));
        $this->mysql->ensureSchemaCurrent();
        $this->user='owner-'.bin2hex(random_bytes(8));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
            VALUES(?,?,'x','Example','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")->execute([$this->user,$this->user.'@example.test']);
        $forms=new FormService($this->mysql,new SQLiteConnection("$this->tmp/forms"),null,new FileStorageService(['storagePath'=>"$this->tmp/uploads"]));
        $this->native=new NativeAppService("$this->tmp/native");
        $users=new AppUserService($this->mysql);
        $this->apps=new AppService($this->mysql,$forms);
        $this->pack=new PackService($this->mysql,$forms,$this->apps,$users,new HostedAppService(new SandboxRunner(),"$this->tmp/hosted"),$this->native);
        $this->links=new WorkspaceService($this->mysql,$this->native,$users);
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $key) {
            $this->previous[$key]=$_ENV[$key]??null;
            $_ENV[$key]=$key==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(12)):'1';
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $key=>$value) {
            if ($value===null) unset($_ENV[$key]); else $_ENV[$key]=$value;
        }
    }

    public function testStandaloneArchiveBeforeConnectionSchema(): void
    {
        $_ENV['WORKSPACE_READ']='0';
        $id=$this->apps->createApp(['name'=>'Standalone archive'],$this->user)['id'];
        $this->db->exec('RENAME TABLE workspace_links TO workspace_links_before_schema');
        try {
            self::assertSame(['enabled'=>false],$this->links->run($id,$this->user));
            $this->denied('connections_disabled', fn()=>$this->links->run($id,$this->user,['operation'=>'link_page']));
            $this->apps->updateApp($id,['status'=>'archived']);
            self::assertSame('archived',$this->apps->getApp($id)['status']);
        } finally {
            $this->db->exec('RENAME TABLE workspace_links_before_schema TO workspace_links');
        }
    }

    public function testAnonymousCountsAcceptOnlyListedEventsWhenEnabled(): void
    {
        $controller=new \FormLogic\Controllers\WorkspaceController($this->links,$this->mysql);
        $request=(new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST','/api/pilot/count')
            ->withParsedBody(['event'=>'first_linked_task']);
        $send=fn($req)=>$controller->count($req,new \Slim\Psr7\Response())->getStatusCode();
        $this->previous['PILOT_METRICS']=$_ENV['PILOT_METRICS']??null;
        $_ENV['PILOT_METRICS']='0';
        self::assertSame(204,$send($request));
        $_ENV['PILOT_METRICS']='1';
        self::assertSame(204,$send($request->withHeader('Sec-GPC','1')));
        self::assertSame(204,$send($request->withHeader('DNT','1')));
        self::assertSame(204,$send($request->withAttribute('user',(object)['email'=>$_ENV['DEMO_EMAIL']??'demo@formlogic.local'])));
        self::assertSame(422,$send($request->withParsedBody(['event'=>'listing','search'=>'sample text'])));
        self::assertSame(422,$send($request->withParsedBody(['event'=>'private_task_id'])));
        $count=fn()=>(int)$this->db->query("SELECT COALESCE(SUM(hits),0) FROM pilot_daily_counts")->fetchColumn();
        self::assertSame(0,$count());
        self::assertSame(200,$send($request));
        self::assertSame(1,$count());
        self::assertSame(['day_utc','event_name','hits'],$this->db->query('SHOW COLUMNS FROM pilot_daily_counts')->fetchAll(PDO::FETCH_COLUMN));
    }

    private function install(int $number,string $mode='softn_only'): string
    {
        $root=getenv('WORKSPACE_TEST_PACKS');
        if (in_array($number,[243,1,29,100],true)) {
            $root=getenv('FORMLOGIC_REFERENCE_PROJECTS');
            if (!$root) self::markTestSkipped('Set FORMLOGIC_REFERENCE_PROJECTS to the reviewed staged catalogue.');
        }
        $src=$root.sprintf('/FL-%03d/pack',$number);
        $meta=json_decode(file_get_contents("$src/pack.json"),true,32,JSON_THROW_ON_ERROR);
        $slug=$meta['slug'];
        $dest="$this->tmp/packs-$number/$slug";
        if (!is_dir($dest)) {
            mkdir($dest,0700,true);
            foreach (['pack.json','install.json',$meta['softnArchive']] as $file) self::assertTrue(copy("$src/$file","$dest/$file"));
        }
        $catalog=new SoftnPackCatalog("$this->tmp/packs-$number");
        $bundle=$this->pack->importPack($catalog->buildInstallablePack($slug,$mode),$this->user,approvedConnectorGrants:[]);
        $id=$bundle['apps'][0]['id'];
        $this->api($id,'/api/bootstrap');
        return $id;
    }

    private function api(string $id,string $path,?array $body=null): array
    {
        $who=['appId'=>$id,'userId'=>$this->user,'roleId'=>'owner'];
        $res=$this->native->containerRequest($id,[
            'method'=>$body===null?'GET':'POST','path'=>$path,'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>$body===null?'':base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],$who+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$who],1);
        $text=base64_decode($res['bodyBase64']);
        self::assertContains($res['status'],[200,201],"$path ".substr($text,0,250));
        return json_decode($text,true,64,JSON_THROW_ON_ERROR);
    }

    private function denied(string $code, callable $call): void
    {
        try { $call(); self::fail("Expected $code"); }
        catch (PolicyFailure $e) { self::assertSame($code,$e->getMessage()); }
    }

    /** Exercise the actual whole-site SQL emitted by scheduled backups in a second disposable schema. */
    private function verifyRestore(string $link,string $job): void
    {
        $dump="$this->tmp/database.sql.gz";
        $maintenance=new \FormLogic\Services\MaintenanceService("$this->tmp/maintenance.json");
        (new \FormLogic\Services\UpgradeService($this->tmp,$this->mysql,$maintenance))->dumpDatabase($dump);
        $copy='fl_test_'.bin2hex(random_bytes(8));
        $this->db->exec("CREATE DATABASE $copy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $restored=new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname='.$copy,'root',getenv('DB_PASSWORD'));
        $file=gzopen($dump,'rb');
        try {
            while (($sql=gzgets($file))!==false) {
                if (trim($sql)!=='' && !str_starts_with($sql,'--')) $restored->exec($sql);
            }
        } finally { gzclose($file); }
        $status=$restored->prepare("SELECT status FROM workspace_links WHERE id=?");
        $status->execute([$link]);
        self::assertSame('paused',$status->fetchColumn());
        $event=$restored->prepare("SELECT status FROM workspace_events WHERE id=?");
        $event->execute([$job]);
        self::assertSame('held',$event->fetchColumn());
        self::assertSame(2,(int)$restored->query("SELECT COUNT(*) FROM workspace_events WHERE receipt IS NOT NULL")->fetchColumn());
        self::assertSame(1,(int)$restored->query("SELECT COUNT(*) FROM workspace_mappings WHERE link_id=".$restored->quote($link))->fetchColumn());
        $original=$this->db->prepare("SELECT status FROM workspace_events WHERE id=?");
        $original->execute([$job]);
        self::assertSame('queued',$original->fetchColumn());
    }

    private function member(array $apps, bool $write): string
    {
        $id=bin2hex(random_bytes(16));
        $this->db->prepare("INSERT INTO users (id,email,password_hash,name,plan) VALUES (?,?,'x','Example','personal')")
            ->execute([$id,$id.'@example.test']);
        $permissions=[AppPermissions::VIEW_ALL_RESPONSES];
        if ($write) $permissions[]=AppPermissions::EDIT_RESPONSES;
        foreach ($apps as $app) {
            $role=bin2hex(random_bytes(16));
            $this->db->prepare("INSERT INTO app_roles(id,app_id,name,is_system,sort_order) VALUES (?,?,?,0,0)")
                ->execute([$role,$app,'Member-'.substr($role,0,8)]);
            $this->db->prepare("INSERT INTO app_users(id,app_id,user_id,role_id,status,joined_at) VALUES (UUID(),?,?,?,'active',NOW())")
                ->execute([$app,$id,$role]);
            foreach ($permissions as $permission) {
                $this->db->prepare("INSERT INTO app_role_permissions(id, role_id, form_id, permission) VALUES(UUID(),?,NULL,?)")
                    ->execute([$role,$permission]);
            }
        }
        return $id;
    }

    private function connect(string $app,string $destination,string $recipe,string $ref,string $target,string $holding='',string $delegate='',string $role='read'): array
    {
        $business=$this->links->run($app,$this->user,['operation'=>'business','label'=>'Mining A'])['id'];
        $data=compact('business','destination','recipe','target','holding','delegate','role')+['reference'=>$ref];
        $contract=MiningContract::recipe($recipe);
        $data['selection']=array_intersect_key($contract,array_flip(['fields','targetFields']));
        $preview=$this->links->run($app,$this->user,$data+['operation'=>'preview']);
        $this->denied('stale_preview',fn()=>$this->links->run($app,$this->user,$data+['operation'=>'activate','confirm'=>'invalid','enrol'=>true]));
        $link=$this->links->run($app,$this->user,$data+['operation'=>'activate','confirm'=>$preview['digest'],'enrol'=>true]);
        $ctx=['link'=>$link['id'],'revision'=>$link['revision']];
        self::assertSame('read',$link['status']);
        $this->denied($recipe==='standby'?'not_permitted':'read_only',fn()=>$this->links->run($app,$this->user,$ctx+['operation'=>'propose']));
        if ($recipe!=='standby') $this->links->run($app,$this->user,$ctx+['operation'=>'enable','confirm'=>$preview['digest']]);
        return $ctx;
    }


    private function shiftAndPlant(): array
    {
        $shift=$this->install(111);
        $plant=$this->install(113);
        $other=$this->install(113,'bundle');
        $this->api($shift,'/api/setup',['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1',
            'initial_areas'=>[['area_code'=>'PIT-N','name'=>'North pit','zone_type'=>'pit']]]);
        $area=$this->native->withDatabase($shift,fn(PDO $db)=>$db->query("SELECT id FROM areas WHERE area_code='PIT-N'")->fetchColumn());
        $code='CAT-793F-04';
        $machines=[];
        foreach ([$plant=>'Site A',$other=>'Site B'] as $app=>$site) {
            $this->api($app,'/api/setup',['version'=>1,'business_name'=>'Plant','site_name'=>$site,'currency'=>'AUD']);
            $machines[$app]=$this->api($app,'/api/machines',['machine_code'=>$code,'name'=>'Haul truck','smu_hours'=>110])['machine']['id'];
        }
        $s1=$this->api($shift,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Supervisor A','start_time'=>'06:00','end_time'=>'18:00'])['shift'];
        $action=$this->api($shift,'/api/actions',['shift_id'=>$s1['id'],'area_id'=>$area,'title'=>'Inspect drive bearing',
            'equipment_tag'=>$code,'category'=>'mechanical','priority'=>'critical','original_owner_name'=>'Supervisor A',
            'raised_by'=>'Supervisor A','due_date'=>'2026-04-12'])['action'];
        return [$shift,$plant,$other,$s1,$action,$machines,$code];
    }

    public function testRegisterReferencesAtReceivingInstallations(): void
    {
        if (!getenv('FORMLOGIC_REFERENCE_PROJECTS')) self::markTestSkipped('Requires staged FL-243 and FL-001.');
        [$register,$ref]=$this->registerFixture();
        $this->checkRegisterReferences($register,$ref);
    }

    private function registerFixture(): array
    {
        $register=$this->install(243);
        $this->api($register,'/api/setup',['organisation_name'=>'Fixture','default_site_name'=>'Site A',
            'default_location_code'=>'NORTH','asset_prefix'=>'CAT','currency'=>'AUD','default_unit'=>'unit']);
        $loc=$this->api($register,'/api/locations',['location_code'=>'NORTH','name'=>'North yard','site_name'=>'Site A'])['location']['id'];
        $ref=$this->api($register,'/api/assets',['asset_code'=>'CAT-793F-04','name'=>'Haul truck','category'=>'Plant',
            'location_id'=>$loc,'serial_number'=>'00123','purchase_price_cents'=>333333, 'notes'=>'must never leave'])['asset']['id'];
        return [$register,$ref];
    }

    private function checkRegisterReferences(string $register,string $ref): void
    {
        [$shift,$plant,$other,$s1,,$machines,$code]=$this->shiftAndPlant();
        $area=$this->native->withDatabase($shift,fn(PDO $db)=>$db->query("SELECT id FROM areas WHERE area_code='PIT-N'")->fetchColumn());
        $entry=$this->api($shift,'/api/entries',['shift_id'=>$s1['id'],'area_id'=>$area,'entry_type'=>'equipment_status',
            'severity'=>'critical','equipment_tag'=>$code,'equipment_status'=>'restricted','title'=>'Check bearing',
            'details'=>'Recorded in shift','logged_by'=>'Supervisor A'])['entry']['id'];
        $standby=$this->install(117);
        $this->api($standby,'/api/setup',['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1','currency'=>'AUD']);
        $asset=$this->api($standby,'/api/assets',['asset_code'=>$code,'name'=>'Haul truck','fleet_class'=>'haul_truck',
            'circuit_area'=>'North pit','owner_contractor'=>'Test crew'])['asset']['id'];
        $hire=$this->install(1);
        $this->api($hire,'/api/setup',['depot_name'=>'Site A','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'default_unit'=>'each','default_period'=>'day','gst_percent'=>10]);
        $item=(string)$this->api($hire,'/api/assets',['sku'=>$code,'name'=>'Fleet item','category'=>'Plant','tracking_mode'=>'bulk',
            'total_qty'=>1,'quantity_unit'=>'each','daily_rate_cents'=>1234,'deposit_cents'=>6000])['asset']['id'];
        $company=$this->links->run($register,$this->user,['operation'=>'business','label'=>'Fleet'])['id'];
        $this->checkOperationalLookups($plant,$machines[$plant],$shift,$entry,$standby,$asset,$company);
        $seen=[];
        foreach (['C153'=>[$shift,$entry],'C154'=>[$plant,$machines[$plant]],'C155'=>[$standby,$asset],'C001'=>[$hire,$item]] as $recipe=>[$dest,$target]) {
            $definition=MiningContract::recipe($recipe);
            $query=['business'=>$company,'recipe'=>$recipe];
            foreach ([$register=>$ref,$dest=>$target] as $app=>$key) {
                $result=$this->links->run($register,$this->user,$query+['operation'=>'choices','instance'=>$app]);
                self::assertContains($key,array_column($result['rows'],'id'),$recipe.' '.($app===$register?'register':'local'));
            }
            $keys=$definition['fields'];
            if ($recipe==='C153') $keys=array_values(array_diff($keys,['location_ref']));
            $input=$query+['reference'=>$ref,'target'=>$target,'destination'=>$dest,
                'selection'=>['fields'=>$keys,'targetFields'=>$definition['targetFields']]];
            $preview=$this->links->run($register,$this->user,$input+['operation'=>'preview']);
            if ($recipe==='C154') {
                $this->denied('cross_site',fn()=>$this->links->run($register,$this->user,['operation'=>'preview',
                    'destination'=>$other,'target'=>$machines[$other]]+$input));
            }
            $link=$this->links->run($register,$this->user,$input+['operation'=>'activate','enrol'=>true,'confirm'=>$preview['digest']]);
            $inspect=['link'=>$link['id'],'revision'=>1];
            $source=$this->links->run($register,$this->user,$inspect+['operation'=>'inspect']);
            self::assertTrue($source['state']['destinationOnly']);
            $before=$this->db->query("SELECT COUNT(*) FROM workspace_events")->fetchColumn();
            $view=$this->links->run($dest,$this->user,$inspect+['operation'=>'inspect']);
            self::assertSame($keys,array_keys($view['state']['reference']));
            self::assertSame(1,$view['state']['sourceRevision']);
            $alias=$view['state']['reference']['asset_ref'];
            self::assertNotContains($alias,$seen);
            $seen[]=$alias;
            foreach (['00123','333333','must never leave'] as $private) self::assertStringNotContainsString($private,json_encode($view,JSON_THROW_ON_ERROR));
            self::assertSame($before,$this->db->query("SELECT COUNT(*) FROM workspace_events")->fetchColumn());
            $this->denied('read_only',fn()=>$this->links->run($dest,$this->user,$inspect+['operation'=>'enable','confirm'=>$preview['digest']]));
            $this->links->run($register,$this->user,$inspect+['operation'=>'revoke']);
            $this->denied('stale_revision',fn()=>$this->links->run($dest,$this->user,$inspect+['operation'=>'inspect']));
        }
    }

    private function checkOperationalLookups(string $plant,string $machine,string $shift,string $entry,string $standby,string $asset,string $company): void
    {
        $read=function(string $id,string $source,string $reference,string $dest,string $target) use($company) {
            $spec=MiningContract::recipe($id);
            $query=['recipe'=>$id,'business'=>$company,'destination'=>$dest,'reference'=>$reference,
                'target'=>$target,'selection'=>array_intersect_key($spec,array_flip(['fields','targetFields']))];
            $digest=$this->links->run($source,$this->user,$query+['operation'=>'preview'])['digest'];
            $link=$this->links->run($source,$this->user,$query+['operation'=>'activate','confirm'=>$digest,'enrol'=>true]);
            $i=['link'=>$link['id'],'operation'=>'inspect','revision'=>$link['revision']];
            return fn()=>$this->links->run($dest,$this->user,$i)['state'];
        };
        $reason=$this->api($standby,'/api/reasons',['reason_code'=>'MECH-ALT','name'=>'Mechanical','category'=>'mechanical',
            'default_event_type'=>'unplanned_delay'])['reason']['id'];
        $this->api($standby,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Supervisor A','start_at'=>'2026-04-10T06:00Z','end_at'=>'2026-04-10T18:00Z']);
        foreach ([['08:00','08:30'],['08:10','08:40']] as [$from,$to]) {
            $this->api($standby,'/api/events',['asset_id'=>$asset,'primary_reason_id'=>$reason,
                'start_at'=>'2026-04-10T'.$from.'Z','end_at'=>'2026-04-10T'.$to.'Z','event_type'=>'unplanned_delay','notes'=>'No details shared']);
        }
        $summary=$read('C158',$standby,$asset,$shift,$entry)();
        self::assertSame(40,$summary['downtimeMinutes']);
        self::assertCount(2,$summary['references']);
        self::assertStringNotContainsString('No details shared',json_encode($summary,JSON_THROW_ON_ERROR));
        $component=$this->api($plant,'/api/components',['serial_number'=>'REGISTER-ENG001','family'=>'Engine','part_number'=>'3516B'])['component']['id'];
        $fit=$this->api($plant,'/api/fitments',['component_id'=>$component,'machine_id'=>$machine,
            'position'=>'Engine','fitted_at'=>'2026-04-01','fitted_smu'=>110])['fitment']['id'];
        $components=$read('C371',$plant,$machine,$standby,$asset);
        self::assertSame(['asset_ref','component_ref'],array_keys($components()['references'][0]));
        $this->api($plant,"/api/fitments/$fit/remove",['removed_at'=>'2026-04-10','removed_smu'=>160,
            'removal_reason'=>'scheduled_life','next_status'=>'core']);
        // Removal also increments the authoritative machine version. Prior
        // consent cannot be reused. Re-map and prove no removed fitment leaks.
        $this->denied('mapping_changed',$components);
        $link=$this->links->run($plant,$this->user)['links'][0];
        $this->links->run($plant,$this->user,['operation'=>'pause','link'=>$link['id'],'revision'=>$link['revision']]);
        self::assertSame([],$read('C371',$plant,$machine,$standby,$asset)()['references']);
        $road=$this->install(116);
        $this->api($road,'/api/setup',['version'=>1,'site_name'=>'Site A','currency'=>'AUD']);
        $request=$this->api($road,'/api/requests',['section_id'=>'sec_n1','reported_date'=>'2026-04-10',
            'chainage_m'=>450,'location_ref'=>'North bend','review_category'=>'corrugations','severity'=>'high',
            'hazard_summary'=>'Private note'])['request'];
        $work=$this->api($road,'/api/work-orders',['primary_section_id'=>'sec_n1','planned_date'=>'2026-04-11',
            'grader_unit'=>'Unit 1','crew_name'=>'Crew A','task_summary'=>'Grade corrugations',
            'estimated_hours_tenths'=>10,'request_ids'=>[$request['id']]])['work_order'];
        $this->api($road,'/api/inspections',['work_order_id'=>$work['id'],'request_id'=>$request['id'],
            'inspection_date'=>'2026-04-11','outcome'=>'pass','surface_rating'=>5,'inspector_name'=>'Private inspector','inspection_note'=>'Private inspection details']);
        $inspection=$read('C160',$road,'sec_n1',$shift,$entry)();
        self::assertSame('pass',$inspection['references'][0]['status']);
        self::assertStringNotContainsString('Private',json_encode($inspection,JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('inspected_at',$inspection['references'][0]);
    }

    public function testDirectoryExpiryAndSelectedFields(): void
    {
        [$shift,$plant,$other,,$action,$machines]=$this->shiftAndPlant();
        $run=fn(array $data)=>$this->links->run($shift,$this->user,$data);
        $business=$run(['operation'=>'business','label'=>'Field scope test'])['id'];
        $bind=['reference'=>$action['id'],'target'=>$machines[$plant],'destination'=>$plant,'business'=>$business,'recipe'=>'rebuild'];
        $preview=fn(array $fields)=>$run(['operation'=>'preview']+$fields+$bind);
        $this->denied('fields_required',fn()=>$preview([]));
        $this->denied('cross_site',fn()=>$run(['operation'=>'choices','instance'=>$other]+$bind));
        $choices=$run(['operation'=>'choices','instance'=>$plant]+$bind);
        self::assertContains($machines[$plant],array_column($choices['rows'],'id'));
        $contract=MiningContract::recipe('rebuild');
        $fields=['fields'=>$contract['fields'],'targetFields'=>array_values(array_diff($contract['targetFields'],['current_stage']))];
        $bad=$fields;
        $bad['targetFields'][]='customer_name';
        $this->denied('unknown_field',fn()=>$preview(['selection'=>$bad]));
        $this->denied('grant_expired',fn()=>$preview(['selection'=>$fields,'expiresAt'=>time()-1]));
        $until=time()+3600;
        $spec=['selection'=>$fields,'expiresAt'=>$until];
        $digest=$preview($spec)['digest'];
        $activate=['operation'=>'activate','confirm'=>$digest,'enrol'=>true]+$bind;
        $this->denied('stale_preview',fn()=>$run($activate+['expiresAt'=>$until+1]+$spec));
        $granted=$run($activate+$spec);
        $directory=['operation'=>'directory','business'=>$business];
        $list=$run($directory);
        self::assertSame(1,$list['active']);
        self::assertSame($until,$list['rows'][0]['expiresAt']);
        $viewer=$this->member([$shift,$plant],false);
        $this->denied('not_permitted',fn()=>$this->links->run($shift,$viewer,$directory));
        $inspect=['operation'=>'inspect','revision'=>1,'link'=>$granted['id']];
        self::assertSame($fields,$run($inspect)['selection']);
        $pause=['operation'=>'pause_business','business'=>$business];
        $this->denied('stale_preview',fn()=>$run($pause+['confirm'=>'old']));
        self::assertSame(1,$run($pause+['confirm'=>$list['digest']])['paused']);
        self::assertSame(0,$run($directory)['active']);
        $this->denied('stale_revision',fn()=>$run($inspect));
    }

    public function testIndependentShiftAndMachineInstallations(): void
    {
        [$shift,$plant,$other,$s1,$action,$machines,$code]=$this->shiftAndPlant();
        $ref=$action['id'];
        $this->denied('cross_site',fn()=>$this->connect($shift,$other,'rebuild',$ref,$machines[$other]));
        $viewer=$this->member([$shift,$plant],false);
        $this->denied('not_permitted',fn()=>$this->connect($shift,$plant,'rebuild',$ref,$machines[$plant],'',$viewer,'propose'));
        $ctx=$this->connect($shift,$plant,'rebuild',$ref,$machines[$plant],'',$viewer);
        $limitedView=$this->links->run($plant,$viewer,$ctx+['operation'=>'inspect']);
        self::assertFalse($limitedView['canPropose']);
        self::assertNull($limitedView['digest']);
        self::assertStringNotContainsString($this->user,json_encode($limitedView['audit']));
        $this->denied('not_permitted',fn()=>$this->links->run($shift,$viewer,$ctx+['operation'=>'propose','record'=>$ref,'version'=>$action['version']]));
        $this->db->prepare("DELETE FROM app_users WHERE user_id=? AND app_id=?")->execute([$viewer,$plant]);
        $this->denied('not_permitted',fn()=>$this->links->run($shift,$viewer,$ctx+['operation'=>'inspect']));
        $use=fn($op,$args=[])=>$this->links->run($shift,$this->user,$ctx+['operation'=>$op]+$args);
        $task=$use('propose',['record'=>$ref,'version'=>$action['version']]);
        self::assertSame('review',$task['status']);
        $initialReview=$use('inspect')['events'][0]['reviewToken'];
        $s2=$this->api($shift,"/api/shifts/{$s1['id']}/handover",[
            'version'=>$s1['version'],'handed_over_by'=>'Supervisor A','handover_summary'=>'Bearing still outstanding',
            'incoming_shift'=>['shift_code'=>'TEST-N','shift_date'=>'2026-04-10','shift_type'=>'night','crew_name'=>'Crew B',
                'supervisor_name'=>'Supervisor B','start_time'=>'18:00','end_time'=>'06:00']])['incoming_shift'];
        $this->api($shift,"/api/shifts/{$s2['id']}/acknowledge",['version'=>$s2['version'],'incoming_supervisor'=>'Supervisor B',
            'safety_briefing_confirmed'=>true,'critical_risks_reviewed'=>true,'follow_up_assignments'=>[
                ['action_id'=>$ref,'assigned_owner_name'=>'Fitter C','note'=>'Review on night shift']]]);
        $s3=$this->api($shift,'/api/shifts',['shift_code'=>'TEST-D2','shift_date'=>'2026-04-11','shift_type'=>'day',
            'crew_name'=>'Crew C','supervisor_name'=>'Supervisor C','start_time'=>'06:00','end_time'=>'18:00','previous_shift_id'=>$s2['id']])['shift'];
        $after=$this->api($shift,"/api/actions/$ref")['action'];
        self::assertSame($s1['id'],$after['origin_shift_id']);
        self::assertSame($s3['id'],$after['current_shift_id']);
        self::assertSame($action['raised_at'],$after['raised_at']);
        self::assertSame('Supervisor A',$after['original_owner_name']);
        self::assertSame('Fitter C',$after['current_owner_name']);
        self::assertSame(2,$after['shifts_carried_count']);
        $this->denied('stale_record',fn()=>$use('acknowledge',['event'=>$task['id'],'reviewToken'=>$initialReview]));
        self::assertSame($task['id'],$use('propose',['record'=>$ref,'version'=>$after['version']])['id']);
        $refreshed=$use('inspect')['events'][0]['reviewToken'];
        self::assertNotSame($initialReview,$refreshed);
        $this->denied('stale_record',fn()=>$use('acknowledge',['event'=>$task['id'],'reviewToken'=>$initialReview]));
        self::assertSame('reviewed',$use('acknowledge',['event'=>$task['id'],'reviewToken'=>$refreshed])['status']);
        self::assertSame('reviewed',$use('propose',['record'=>$ref,'version'=>$after['version']])['status']);
        $component=$this->api($plant,'/api/components',['serial_number'=>'TEST-ENG001','family'=>'Engine','part_number'=>'3516B',
            'internal_notes'=>'Restricted detail'])['component']['id'];
        $fit=$this->api($plant,'/api/fitments',['component_id'=>$component,'machine_id'=>$machines[$plant],
            'position'=>'Engine','fitted_at'=>'2026-04-01','fitted_smu'=>110])['fitment']['id'];
        $this->api($plant,"/api/fitments/$fit/remove",['removed_at'=>'2026-04-10','removed_smu'=>160,
            'removal_reason'=>'scheduled_life','next_status'=>'core']);
        $job=$this->api($plant,'/api/rebuilds',['component_id'=>$component,'location'=>'internal','opened_at'=>'2026-04-11'])['rebuild'];
        $v=$use('inspect');
        self::assertSame($job['id'],$v['state']['jobs'][0]['id']);
        self::assertStringNotContainsString('Restricted detail',json_encode($v));
        self::assertSame(1,$v['state']['openActions']);
        self::assertCount(1,$v['events']);
        self::assertSame($machines[$plant],$v['map']['destination']['id']);
        self::assertSame($code,$v['map']['source']['code']);
        self::assertNotEmpty($v['audit']);
        for ($day=12;$day<=15;$day++) {
            $this->api($plant,"/api/rebuilds/{$job['id']}/advance",['entered_at'=>'2026-04-'.$day]);
        }
        $done=$this->api($plant,"/api/rebuilds/{$job['id']}/complete",['completed_at'=>'2026-04-16',
            'outcome'=>'serviceable','actual_cost_cents'=>19240000])['rebuild'];
        $completion=$this->connect($plant,$shift,'C157',$job['id'],$ref);
        $offer=$this->links->run($plant,$this->user,$completion+['operation'=>'propose','record'=>$job['id'],'version'=>$done['version']]);
        self::assertSame('review',$offer['status']);
        $proof=$this->links->run($shift,$this->user,$completion+['operation'=>'inspect'])['events'][0]['reviewToken'];
        $this->links->run($shift,$this->user,$completion+['operation'=>'acknowledge','event'=>$offer['id'],'reviewToken'=>$proof]);
        $query=$this->db->prepare('SELECT causation_id,payload_json FROM workspace_events WHERE id=?');
        $query->execute([$offer['id']]);
        $proposal=$query->fetch(PDO::FETCH_ASSOC);
        self::assertSame($task['id'],$proposal['causation_id']);
        self::assertStringNotContainsString('19240000',$proposal['payload_json']);
        self::assertSame($after['status'],$this->api($shift,"/api/actions/$ref")['action']['status']);
        $road=$this->install(116);
        $this->api($road,'/api/setup',['version'=>1,'site_name'=>'Site A','currency'=>'AUD']);
        $request=$this->api($road,'/api/requests',['section_id'=>'sec_n1','reported_date'=>'2026-04-10',
            'chainage_m'=>450,'location_ref'=>'North bend','review_category'=>'corrugations','severity'=>'high',
            'hazard_summary'=>'Severe corrugations on bend'])['request'];
        $roadCtx=$this->connect($shift,$road,'road',$ref,'sec_n1');
        $issue=$this->links->run($shift,$this->user,$roadCtx+['operation'=>'propose','record'=>$ref,'version'=>$after['version']]);
        $roadView=$this->links->run($shift,$this->user,$roadCtx+['operation'=>'inspect']);
        self::assertSame($request['id'],$roadView['state']['issues'][0]['id']);
        self::assertSame($issue['id'],$roadView['events'][0]['id']);
        $standby=$this->install(117);
        $this->api($standby,'/api/setup',['version'=>1,'site_name'=>'Site A','site_code'=>'ACT-1','currency'=>'AUD']);
        $asset=$this->api($standby,'/api/assets',['asset_code'=>$code,'name'=>'Haul truck','fleet_class'=>'haul_truck',
            'circuit_area'=>'North pit','owner_contractor'=>'Test crew'])['asset']['id'];
        $reason=$this->api($standby,'/api/reasons',['reason_code'=>'MECH-BRG','name'=>'Bearing','category'=>'mechanical',
            'is_billable_standby'=>false,'severity'=>'high'])['reason']['id'];
        $this->api($standby,'/api/shifts',['shift_code'=>'TEST-D','shift_date'=>'2026-04-10','shift_type'=>'day',
            'crew_name'=>'Crew A','supervisor_name'=>'Supervisor A','start_at'=>'2026-04-10T06:00Z','end_at'=>'2026-04-10T18:00Z']);
        foreach ([['08:00','08:30'],['08:10','08:40']] as [$from,$to]) {
            $this->api($standby,'/api/events',['asset_id'=>$asset,'primary_reason_id'=>$reason,
                'start_at'=>'2026-04-10T'.$from.'Z','end_at'=>'2026-04-10T'.$to.'Z','event_type'=>'unplanned_delay','notes'=>'Bearing']);
        }
        $standbyCtx=$this->connect($shift,$standby,'standby',$ref,$asset);
        $summary=$this->links->run($shift,$this->user,$standbyCtx+['operation'=>'inspect']);
        self::assertSame(['TEST-D'=>40],$summary['state']['minutesByShift']);
        self::assertCount(2,$summary['state']['standby']);
        self::assertArrayNotHasKey('jobs',$summary['state']);
        $combined=$this->links->run($shift,$this->user,$standbyCtx+['operation'=>'inspect','includeShiftSummary'=>true]);
        self::assertSame($job['id'],$combined['state']['jobs'][0]['id']);
        self::assertSame($plant,$combined['state']['relatedApp']);
        self::assertSame($after['status'],$this->api($shift,"/api/actions/$ref")['action']['status']);

        $this->denied('cross_business',function() use ($shift,$plant,$ref,$machines) {
            $business=$this->links->run($shift,$this->user,['operation'=>'business','label'=>'Mining B'])['id'];
            $this->links->run($shift,$this->user,['operation'=>'preview','business'=>$business,'recipe'=>'rebuild',
                'destination'=>$plant,'reference'=>$ref,'target'=>$machines[$plant]]);
        });
        // Disabling the feature first must not revive the grant on a later unarchive.
        $_ENV['WORKSPACE_READ']='0';
        $this->apps->updateApp($plant,['status'=>'archived']);
        $_ENV['WORKSPACE_READ']='1';
        $this->denied('stale_revision',fn()=>$use('inspect'));
        $this->apps->updateApp($plant,['status'=>'draft']);
        $limited=$this->links->run($shift,$this->user,$standbyCtx+['operation'=>'inspect','includeShiftSummary'=>true]);
        self::assertArrayNotHasKey('jobs',$limited['state']);
        $frozen=array_column($this->links->run($shift,$this->user)['links'],null,'id')[$ctx['link']];
        self::assertSame('paused',$frozen['status']);
        $this->links->run($shift,$this->user,['operation'=>'revoke','link'=>$ctx['link'],'revision'=>$frozen['revision']]);
        // Global suspension can include the other isolated test installations.
        $active=(int)$this->db->query("SELECT COUNT(*) FROM workspace_links WHERE status IN ('commands','read')")->fetchColumn();
        self::assertGreaterThanOrEqual(2,$active);
        self::assertSame($active,\FormLogic\Services\Workspace\WorkspaceLifecycle::suspend($this->db));
        self::assertSame(0,\FormLogic\Services\Workspace\WorkspaceLifecycle::suspend($this->db));
        $this->denied('stale_revision',fn()=>$use('inspect'));
    }

    private function quarry(): array
    {
        $a=$this->install(112);
        $b=$this->install(115);
        $this->api($a,'/api/setup',['business_name'=>'Quarry A','quarry_site'=>'Site A','docket_prefix'=>'QA',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','weight_unit'=>'t','gst_percent'=>10,'version'=>1]);
        $this->api($b,'/api/setup',['site_name'=>'Site A','operator_name'=>'Mining A','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','mass_unit'=>'t','version'=>1,
            'first_period'=>['name'=>'November','start_date'=>'2026-11-01','end_date'=>'2026-11-30'],
            'initial_piles'=>[
                ['pile_code'=>'ROM-1','name'=>'North','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'100.000'],
                ['pile_code'=>'OUT','name'=>'Outbound holding','pile_type'=>'stockpile','material'=>'Quarry Aggregate','opening_tonnes'=>'0.000'],
            ]]);
        $product=$this->api($a,'/api/products',['product_code'=>'000012','name'=>'Basalt','unit_price_cents_per_tonne'=>4500])['product']['id'];
        $truck=$this->api($a,'/api/trucks',['rego_number'=>'NSW-TEST','haulier_name'=>'Test fleet','default_tare_kg'=>12000,'max_gvm_kg'=>56000])['truck']['id'];
        $order=$this->api($a,'/api/orders',['account_code'=>'A01','customer_name'=>'Test customer','project_site'=>'Test pit',
            'product_id'=>$product,'order_date'=>'2026-11-10','expiry_date'=>'2026-12-31','contracted_kg'=>60000])['order']['id'];
        $piles=$this->native->withDatabase($b,fn(PDO $db)=>$db->query('SELECT pile_code,id FROM piles')->fetchAll(PDO::FETCH_KEY_PAIR));
        return [$a,$b,$product,$piles,$order,$truck];
    }

    public function testCreateBrowserFixture(): void
    {
        if (!getenv('WORKSPACE_TEST_BROWSER')) self::markTestSkipped('Optional loopback Chromium fixture, run with --browser.');
        [$a,$b,$product,$piles,$order,$truck]=$this->quarry();
        $this->api($a,'/api/dockets',['order_id'=>$order,'truck_id'=>$truck,'dispatch_date'=>'2026-11-12',
            'gross_kg'=>30000,'tare_kg'=>12000,'reading_source'=>'manual_entry','driver_name'=>'Test driver']);
        [$shift,$plant,$other,,$action,$machines]=$this->shiftAndPlant();
        $password=bin2hex(random_bytes(16));
        $this->db->prepare("UPDATE users SET password_hash=? WHERE id=?")->execute([password_hash($password,PASSWORD_DEFAULT),$this->user]);
        $q=$this->db->prepare('SELECT slug FROM apps WHERE id=?');
        $q->execute([$shift]);
        $seed=['shiftSlug'=>$q->fetchColumn(),'email'=>$this->user.'@example.test','password'=>$password,'source'=>$a,'destination'=>$b,
            'shift'=>$shift,'plant'=>$plant,'other'=>$other,'action'=>$action['id'],'machine'=>$machines[$plant],
            'product'=>$product,'pile'=>$piles['ROM-1'],'holding'=>$piles['OUT'],'files'=>$this->tmp.'/native'];
        if (getenv('FORMLOGIC_REQUEST_BROWSER')==='1') {
            $source=$this->install(29);
            $destination=$this->install(100);
            $this->native->withDatabase($source,static function(PDO $db) {
                $db->exec("UPDATE settings SET setup_completed=1,practice_name='Site A'");
                $db->exec("INSERT INTO instruments
                    (id,asset_code,model_name,instrument_type,serial_number,last_calibration_date,next_calibration_due,
                    active,is_demo,version,created_at,updated_at)
                    VALUES ('survey-1','GAUGE-1','Model A','digital_level','PRIVATE-SERIAL','2026-10-01','2027-10-01',
                    1,0,1,datetime('now'),datetime('now'))");
            },true);
            $this->native->withDatabase($destination,static fn(PDO $db)=>
                $db->exec("UPDATE settings SET setup_completed=1,facility_name='Site A'"),true);
            $seed['survey']=$source;
            $seed['calibration']=$destination;
            foreach (['survey'=>$source,'calibration'=>$destination] as $side=>$app) {
                $q->execute([$app]);
                $seed[$side.'Slug']=$q->fetchColumn();
            }
        } elseif (getenv('FORMLOGIC_REFERENCE_PROJECTS')) {
            [$seed['register'],$seed['assetRef']]=$this->registerFixture();
        }
        self::assertGreaterThan(0,file_put_contents(getenv('WORKSPACE_TEST_ROOT').'/browser.json',json_encode($seed,JSON_THROW_ON_ERROR)));
    }

    /** Two real PHP processes, each with its own MySQL session and native service. */
    private function simultaneousPosting(string $app, array $ctx, string $event): array
    {
        $code=<<<'PHP'
require 'vendor/autoload.php';
$data=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
$_ENV['WORKSPACE_CONNECTION_EPOCH']=$data['epoch'];
if (!preg_match('/^fl_test_[a-f0-9]{16}$/D',getenv('DB_DATABASE')) || (int)getenv('DB_PORT')===3306) exit(2);
$db=new FormLogic\Database\MySQLConnection(['host'=>'127.0.0.1','port'=>(int)getenv('DB_PORT'),'database'=>getenv('DB_DATABASE'),
    'username'=>'root','password'=>getenv('DB_PASSWORD'),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci']);
if (realpath(getenv('WORKSPACE_TEST_ROOT').'/data')!==realpath($db->getConnection()->query('SELECT @@datadir')->fetchColumn())) exit(3);
$native=new FormLogic\Services\NativeAppService($data['native']);
$service=new FormLogic\Services\Workspace\WorkspaceService($db,$native,new FormLogic\Services\AppUserService($db));
echo json_encode($service->run($data['app'],$data['actor'],$data['operation']),JSON_THROW_ON_ERROR);
PHP;
        $workers=[];
        $data=json_encode(['epoch'=>$_ENV['WORKSPACE_CONNECTION_EPOCH'],'native'=>$this->tmp.'/native','app'=>$app,
            'actor'=>$this->user,'operation'=>$ctx+['operation'=>'retry','event'=>$event]],JSON_THROW_ON_ERROR);
        for ($n=0;$n<2;$n++) {
            $process=proc_open([PHP_BINARY,'-d','xdebug.mode=off','-r',$code],
                [['pipe','r'],['pipe','w'],['pipe','w']],$pipes,dirname(__DIR__,2));
            self::assertIsResource($process);
            $workers[]=[$process,$pipes];
        }
        foreach ($workers as [,$pipes]) {
            fwrite($pipes[0],$data);
            fclose($pipes[0]);
        }
        $results=[];
        foreach ($workers as [$process,$pipes]) {
            $out=stream_get_contents($pipes[1]);
            $error=stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            self::assertSame(0,proc_close($process),$error);
            $results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR);
        }
        self::assertSame($results[0],$results[1]);
        return $results[0];
    }

    public function testVoidsCancelUnpostedTransfersWithoutInventingReturns(): void
    {
        [$a,$b,$product,$piles,$order,$truck]=$this->quarry();
        $ctx=$this->connect($a,$b,'stockpile',$product,$piles['ROM-1'],$piles['OUT']);
        $run=fn($op,$args=[])=>$this->links->run($a,$this->user,$ctx+['operation'=>$op]+$args);
        $propose=fn($doc)=>$run('propose',['record'=>$doc['id'],'version'=>$doc['version']]);
        $issue=fn()=>$this->api($a,'/api/dockets',['order_id'=>$order,'truck_id'=>$truck,
            'dispatch_date'=>'2026-11-12','gross_kg'=>30000,'tare_kg'=>12000,'reading_source'=>'manual_entry','driver_name'=>'Test driver'])['docket'];
        foreach (['propose','approve','deliver'] as $observe) {
            $doc=$issue();
            $event=$propose($doc)['id'];
            $approval=['event'=>$event,'confirm'=>$event];
            if ($observe==='deliver') self::assertSame('queued',$run('approve',$approval)['status']);
            $this->api($a,"/api/dockets/{$doc['id']}/void",['reversal_date'=>'2026-11-13','reason'=>'Never posted']);
            $void=$this->api($a,"/api/dockets/{$doc['id']}")['docket'];
            $cancel=match ($observe) {
                'propose'=>$propose($void),
                'approve'=>$run('approve',$approval),
                'deliver'=>$run('deliver',['event'=>$event]),
            };
            self::assertSame('cancelled',$cancel['status']);
            self::assertSame('void_before_post',$cancel['failure']);
            self::assertSame($event,$propose($void)['id']);
            self::assertSame('cancelled',$propose($void)['status']);
            $this->denied('stale_record',fn()=>$propose($doc));
            self::assertSame('cancelled',$run('retry',['event'=>$event])['status']);
            self::assertSame([],$this->links->drain());
        }
        $dismiss=$issue();
        $event=$propose($dismiss)['id'];
        $this->denied('invalid_reason',fn()=>$run('dismiss',['event'=>$event,'reason'=>'Customer text is private']));
        self::assertSame('dismissed',$run('dismiss',['event'=>$event,'reason'=>'duplicate'])['status']);
        self::assertSame('dismissed',$propose($dismiss)['status']);
        $this->denied('confirmation_required',fn()=>$run('approve',['event'=>$event,'confirm'=>$event]));
        $view=$run('inspect');
        self::assertCount(4,$view['events']);
        self::assertSame(3,array_count_values(array_column($view['events'],'status'))['cancelled']);
        self::assertCount(3,array_filter($view['audit'],fn($r)=>$r['action']==='void_before_post'));
        self::assertContains('dismissed_duplicate',array_column($view['audit'],'action'));
        self::assertSame(100000,$view['state']['actualKg']);
        self::assertSame(0,$this->native->withDatabase($b,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM movements')->fetchColumn()));
    }

    public function testRealDispatchLostAcknowledgementAndReversal(): void
    {
        [$a,$b,$product,$piles,$order,$truck]=$this->quarry();
        // Simulate an unsupported legacy unit only in this temporary fixture.
        $this->native->withDatabase($b,fn(PDO $db)=>$db->exec("UPDATE app_settings SET mass_unit='lb'"));
        $this->denied('invalid_units',fn()=>$this->connect($a,$b,'stockpile',$product,$piles['ROM-1'],$piles['OUT']));
        $this->native->withDatabase($b,fn(PDO $db)=>$db->exec("UPDATE app_settings SET mass_unit='t'"));
        $this->denied('separate_holding_pile_required',fn()=>$this->connect($a,$b,'stockpile',$product,$piles['OUT'],$piles['OUT']));
        $ctx=$this->connect($a,$b,'stockpile',$product,$piles['ROM-1'],$piles['OUT']);
        $use=fn($op,$args=[])=>$this->links->run($a,$this->user,$ctx+['operation'=>$op]+$args);
        $view=fn()=>$use('inspect');
        self::assertSame('000012',$view()['map']['source']['code']);
        $issue=fn($date)=>$this->api($a,'/api/dockets',['order_id'=>$order,'truck_id'=>$truck,
            'dispatch_date'=>$date,'gross_kg'=>30000,'tare_kg'=>12000,'reading_source'=>'manual_entry','driver_name'=>'Test driver'])['docket'];
        $document=$issue('2026-11-12');
        $id=$document['id'];
        $this->denied('stale_record',fn()=>$use('propose',['record'=>$id,'version'=>0]));
        $this->denied('not_permitted',fn()=>$this->links->run($a,'viewer',$ctx+['operation'=>'propose','record'=>$id,'version'=>1]));
        $propose=fn(int $v)=>$use('propose',['record'=>$id,'version'=>$v]);
        $e=$propose($document['version'])['id'];
        self::assertSame($e,$propose($document['version'])['id']);
        self::assertSame(100000,$view()['state']['actualKg']);
        self::assertSame(18000,$view()['events'][0]['quantityKg']);
        $use('approve',['event'=>$e,'confirm'=>$e]);
        $_ENV['WORKSPACE_EVENTS']='0';
        $this->denied('delivery_disabled',fn()=>$use('deliver',['event'=>$e]));
        $_ENV['WORKSPACE_EVENTS']='1';
        // Crash boundary before the guest can commit. All checks and reads still use real databases.
        $offline=new class("$this->tmp/native") extends NativeAppService {
            public function containerRequest(string $appId, array $request, array $identity=[], ?int $generation=null,
                array $subscriptions=[], bool $requirePrimary=false): array
            {
                throw new \RuntimeException('Offline fixture. Never forward this message.');
            }
        };
        $worker=new WorkspaceService($this->mysql,$offline,new AppUserService($this->mysql));
        $before=time();
        self::assertSame(['failed'=>1],$worker->drain());
        $retryAt=(int)$view()['events'][0]['retry_at'];
        self::assertGreaterThanOrEqual($before+10,$retryAt);
        self::assertLessThanOrEqual(time()+15,$retryAt);
        self::assertSame(100000,$view()['state']['actualKg']);
        self::assertSame('destination_unavailable',$view()['events'][0]['failure_code']);
        $this->denied('not_due',fn()=>$use('retry',['event'=>$e]));
        $this->db->prepare('UPDATE workspace_events SET retry_at=0 WHERE id=?')->execute([$e]);
        $result=$this->simultaneousPosting($a,$ctx,$e);
        self::assertSame('delivered',$result['status'],json_encode($result));
        self::assertSame(82000,$view()['state']['actualKg']);
        // Simulate lost host acknowledgement and restart after the native transaction committed.
        $this->db->prepare("UPDATE workspace_events SET status='queued',receipt=NULL WHERE id=?")->execute([$e]);
        $this->links=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        $pending=$view();
        self::assertSame('ack_pending',$pending['events'][0]['failure_code']);
        self::assertSame($result['receipt'],$pending['events'][0]['receipt']);
        self::assertSame(82000,$pending['state']['actualKg']);
        // A real guest void can precede recovery of the host acknowledgement. Never
        // cancel a dispatch whose exact committed movement already exists.
        $this->api($a,"/api/dockets/$id/void",['reversal_date'=>'2026-11-14','reason'=>'Wrong tare on test truck']);
        $v=$view()['rows'][0]['version'];
        $this->denied('dispatch_pending',fn()=>$propose($v));
        self::assertSame(['delivered'=>1],$this->links->drain());
        for ($i=0;$i<3;$i++) self::assertSame($result['receipt'],$use('deliver',['event'=>$e])['receipt']);
        self::assertSame(82000,$view()['state']['actualKg']);
        $reverse=$propose($v)['id'];
        self::assertNotSame($reverse,$e);
        $use('approve',['event'=>$reverse,'confirm'=>$reverse]);
        $run=$this->links->drain();
        self::assertSame(['delivered'=>1],$run,json_encode($view()['events']));
        self::assertSame('delivered',$use('deliver',['event'=>$reverse])['status']);
        self::assertSame(100000,$view()['state']['actualKg']);
        self::assertSame(2,$this->native->withDatabase($b,fn(PDO $db)=>(int)$db->query("SELECT COUNT(*) FROM movements WHERE status='posted'")->fetchColumn()));
        $out=$this->db->query("SELECT payload_json FROM workspace_events")->fetchAll(PDO::FETCH_COLUMN);
        self::assertDoesNotMatchRegularExpression('/customer|amount|price|cents|gst|Test driver/i',implode('',$out));
        $this->denied('stale_record',fn()=>$propose($v-1));
        $this->denied('unmapped_record',fn()=>$use('propose',['record'=>'not-a-docket','version'=>1]));
        $early=$issue('2026-11-15');
        $this->api($a,"/api/dockets/{$early['id']}/void",['reversal_date'=>'2026-11-16','reason'=>'Never approved for posting']);
        $void=$this->api($a,"/api/dockets/{$early['id']}")['docket'];
        $outOfOrder=fn()=>$use('propose',['record'=>$void['id'],'version'=>$void['version']]);
        $blocked=$outOfOrder();
        self::assertSame('conflict',$blocked['status']);
        self::assertSame('missing_dispatch',$blocked['failure']);
        self::assertSame($blocked,$outOfOrder());
        self::assertSame('conflict',array_column($view()['events'],'status','id')[$blocked['id']]);
        $this->denied('confirmation_required',fn()=>$use('approve',['event'=>$blocked['id'],'confirm'=>$blocked['id']]));
        self::assertSame([],$this->links->drain());
        self::assertSame(100000,$view()['state']['actualKg']);
        $manual=$issue('2026-11-17');
        $this->api($b,'/api/movements',['movement_date'=>'2026-11-17','docket_ref'=>$manual['docket_number'],
            'from_pile_id'=>$piles['ROM-1'],'to_pile_id'=>$piles['OUT'],'qty_kg'=>18000]);
        $this->denied('manual_movement',fn()=>$use('propose',['record'=>$manual['id'],'version'=>$manual['version']]));
        $period=$this->native->withDatabase($b,fn(PDO $db)=>$db->query('SELECT id FROM periods WHERE is_demo=0')->fetchColumn());
        $this->api($b,"/api/periods/$period/close",[]);
        $late=$issue('2026-11-21');
        $lateId=$use('propose',['record'=>$late['id'],'version'=>$late['version']])['id'];
        $use('approve',['event'=>$lateId,'confirm'=>$lateId]);
        self::assertSame('period_unavailable',$use('deliver',['event'=>$lateId])['failure']);
        self::assertSame(82000,$view()['state']['actualKg']);
        $use('pause');
        $this->denied('stale_revision',$view);
        $operator=$this->member([$a,$b],true);
        $again=$this->connect($a,$b,'stockpile',$product,$piles['ROM-1'],$piles['OUT'],$operator,'propose');
        self::assertSame($ctx['link'],$again['link']);
        $history=$this->links->run($a,$this->user,$again+['operation'=>'inspect']);
        self::assertSame(['delivered'=>2],array_count_values(array_column($history['events'],'status')));
        $queued=$issue('2026-12-02');
        $job=$this->links->run($a,$operator,$again+['operation'=>'propose','record'=>$queued['id'],'version'=>$queued['version']])['id'];
        $this->denied('not_permitted',fn()=>$this->links->run($a,$operator,$again+['operation'=>'approve','event'=>$job,'confirm'=>$job]));
        $this->links->run($a,$this->user,$again+['operation'=>'approve','event'=>$job,'confirm'=>$job]);
        $this->verifyRestore($again['link'],$job);
        $this->db->prepare("DELETE FROM app_users WHERE user_id=? AND app_id=?")->execute([$operator,$b]);
        self::assertSame(['blocked'=>1],$this->links->drain());
        $againView=fn()=>$this->links->run($a,$this->user,$again+['operation'=>'inspect']);
        self::assertSame('held',array_column($againView()['events'],'status','id')[$job]);
        self::assertSame(82000,$againView()['state']['actualKg']);
        $_ENV['WORKSPACE_READ']='0';
        $this->denied('connections_disabled',$againView);
        $this->denied('connections_disabled',fn()=>$this->links->run($a,$this->user,['operation'=>'link_page']));
        self::assertSame(['enabled'=>false],$this->links->run($a,$this->user));
        self::assertSame('voided',$this->api($a,"/api/dockets/$id")['docket']['status']);
        $_ENV['WORKSPACE_READ']='1';
        $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(16));
        $this->denied('revalidation_required',$againView);
        $this->links->run($a,$this->user,$again+['operation'=>'revoke']);
        $this->denied('stale_revision',$againView);
    }

    public function testReopenedPeriodAndLostReceiptsAcrossPauseAndVoid(): void
    {
        [$a,$b,$product,$piles,$order,$truck]=$this->quarry();
        $pair=fn()=>$this->connect($a,$b,'stockpile',$product,$piles['ROM-1'],$piles['OUT']);
        $ctx=$pair();
        $run=function ($op,$args=[]) use ($a,&$ctx) {
            return $this->links->run($a,$this->user,$ctx+['operation'=>$op]+$args);
        };
        $propose=fn(array $row)=>$run('propose',['record'=>$row['id'],'version'=>$row['version']]);
        $approve=fn(string $event)=>$run('approve',['event'=>$event,'confirm'=>$event]);
        $doc=$this->api($a,'/api/dockets',['order_id'=>$order,'truck_id'=>$truck,'dispatch_date'=>'2026-11-12',
            'gross_kg'=>30000,'tare_kg'=>12000,'reading_source'=>'manual_entry','driver_name'=>'Test driver'])['docket'];
        $issue=$propose($doc)['id'];
        self::assertSame('queued',$approve($issue)['status']);
        self::assertSame('queued',$propose($doc)['status']);
        $period=$this->native->withDatabase($b,fn(PDO $db)=>$db->query('SELECT id FROM periods WHERE is_demo=0')->fetchColumn());
        $this->api($b,"/api/periods/$period/close",[]);
        $this->api($b,"/api/periods/$period/reopen",[]);
        self::assertSame(['status'=>'conflict','failure'=>'period_unavailable'],$run('deliver',['event'=>$issue]));
        self::assertSame(100000,$run('inspect')['state']['actualKg']);
        self::assertSame('review',$propose($doc)['status']);
        self::assertSame('queued',$approve($issue)['status']);
        $posted=$run('deliver',['event'=>$issue]);
        self::assertSame('delivered',$posted['status'],json_encode($posted));
        $lose=$this->db->prepare("UPDATE workspace_events SET status='queued',receipt=NULL WHERE id=?");
        $lose->execute([$issue]);
        $run('pause');
        $this->api($a,"/api/dockets/{$doc['id']}/void",['reversal_date'=>'2026-11-14','reason'=>'Incorrect tare']);
        $ctx=$pair();
        $void=$run('inspect')['rows'][0];
        self::assertSame([],$this->links->drain());
        $proposal=$propose($void);
        self::assertSame('review',$proposal['status']);
        $inspect=$run('inspect');
        self::assertSame(82000,$inspect['state']['actualKg']);
        self::assertSame($posted['receipt'],array_column($inspect['events'],'receipt','id')[$issue]);
        self::assertContains('transfer_receipt_recovered',array_column($inspect['audit'],'action'));
        $reverse=$proposal['id'];
        $approve($reverse);
        $returned=$run('deliver',['event'=>$reverse]);
        self::assertSame('delivered',$returned['status']);
        $lose->execute([$reverse]);
        $run('pause');
        $ctx=$pair();
        self::assertSame(['id'=>$reverse]+$returned,$propose($void));
        self::assertSame(100000,$run('inspect')['state']['actualKg']);
        self::assertSame(2,$this->native->withDatabase($b,fn(PDO $db)=>$db->query("SELECT COUNT(*) FROM movements WHERE status='posted'")->fetchColumn()));
        // Damage a receipt only in this disposable fixture. The movement remains untouched.
        $this->native->withDatabase($b,fn(PDO $db)=>$db->prepare("UPDATE idempotency_keys SET request_hash='incorrect' WHERE idem_key=?")
            ->execute(['movement.create:workspace-stock:'.$reverse]));
        $this->denied('receipt_conflict',fn()=>$propose($void));
        self::assertSame('receipt_conflict',array_column($run('inspect')['events'],'failure_code','id')[$reverse]);
    }

    public function testC161C162TypedFactsAndOriginalPackRules(): void
    {
        $design=json_decode(file_get_contents(dirname(__DIR__,4).'/docs/connections/design/connections.json'),true,64,JSON_THROW_ON_ERROR);
        $routes=array_column($design['connections'],null,'id');
        $issued=$routes['C161']['fields'];
        $reversed=$routes['C162']['fields'];
        foreach (['C161','C162'] as $route) {
            self::assertSame('FL-112',$routes[$route]['source']);
            self::assertSame('FL-115',$routes[$route]['destination']);
            self::assertSame(['ledger'],$routes[$route]['policies']);
        }
        [$a,$b,$product,$piles,$order,$truck]=$this->quarry();
        $ctx=$this->connect($a,$b,'stockpile',$product,$piles['ROM-1'],$piles['OUT']);
        $run=fn($op,$args=[])=>$this->links->run($a,$this->user,$ctx+['operation'=>$op]+$args);
        $s=$this->db->prepare('SELECT policy_json FROM workspace_links WHERE id=?');
        $s->execute([$ctx['link']]);
        $policy=json_decode($s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
        $facts=new \FormLogic\Services\Workspace\StockTransfer($this->native);
        $issue=fn($qty,$truckId)=>$this->api($a,'/api/dockets',['order_id'=>$order,'truck_id'=>$truckId,
            'dispatch_date'=>'2026-11-12','gross_kg'=>12000+$qty,'tare_kg'=>12000,
            'reading_source'=>'manual_entry','driver_name'=>'Never export this name'])['docket'];
        $remaining=fn()=>$this->api($a,"/api/orders/$order")['order']['remaining_kg'];
        $void=fn($d)=>$this->api($a,"/api/dockets/{$d['id']}/void",['reversal_date'=>'2026-11-13','reason'=>'Private test reason']);
        // FL-112 original_rule. A ten-tonne void restores the order quantity.
        $ten=$issue(10000,$truck);
        self::assertSame(50000,$remaining());
        $void($ten);
        self::assertSame(60000,$remaining());
        $large=$this->api($a,'/api/trucks',['rego_number'=>'BIG-TEST','haulier_name'=>'Test fleet',
            'default_tare_kg'=>12000,'max_gvm_kg'=>70000])['truck']['id'];
        $doc=$issue(50000,$large);
        $project=fn($fields,$source,$version)=>$facts->projection('C161',$fields,$source,$doc['id'],$version);
        $this->denied('fields_required',fn()=>$project([],$policy,$doc['version']));
        $this->denied('fields_required',fn()=>$project([...$issued,'driver_name'],$policy,$doc['version']));
        $this->denied('fields_required',fn()=>$project(['driver_name',...array_slice($issued,1)],$policy,$doc['version']));
        $this->denied('stale_record',fn()=>$project($issued,$policy,$doc['version']+1));
        $wrong=$policy;
        $wrong['map']['source']['id']='another-product';
        $this->denied('mapping_changed',fn()=>$project($issued,$wrong,$doc['version']));
        $second=$this->api($a,'/api/products',['product_code'=>'000013','name'=>'Road base','unit_price_cents_per_tonne'=>4800])['product']['id'];
        $secondOrder=$this->api($a,'/api/orders',['account_code'=>'A02','customer_name'=>'Second test customer','project_site'=>'Test pit',
            'product_id'=>$second,'order_date'=>'2026-11-10','expiry_date'=>'2026-12-31','contracted_kg'=>10000])['order']['id'];
        $other=$this->api($a,'/api/dockets',['order_id'=>$secondOrder,'truck_id'=>$truck,'dispatch_date'=>'2026-11-12',
            'gross_kg'=>18000,'tare_kg'=>12000,'reading_source'=>'manual_entry','driver_name'=>'Worker'])['docket'];
        $this->denied('unmapped_record',fn()=>$run('propose',['record'=>$other['id'],'version'=>$other['version']]));
        $projection=$project($issued,$policy,$doc['version']);
        self::assertSame($issued,array_keys($projection));
        self::assertSame($product,$projection['product_ref']);
        self::assertSame($piles['ROM-1'],$projection['pile_ref']);
        self::assertSame($doc['docket_number'],$projection['docket_ref']);
        self::assertSame('50000',$projection['mass_qty']);
        self::assertSame('kg',$projection['unit']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D',$projection['issued_at']);
        self::assertSame([],$run('inspect')['events']);

        // Exercise the approved host operation separately from the six-key projection.
        $post=function ($doc) use ($run) {
            $id=$run('propose',['record'=>$doc['id'],'version'=>$doc['version']])['id'];
            $run('approve',['event'=>$id,'confirm'=>$id]);
            self::assertSame('delivered',$run('deliver',['event'=>$id])['status']);
            $event=$this->db->prepare('SELECT * FROM workspace_events WHERE id=?');
            $event->execute([$id]);
            return $event->fetch(PDO::FETCH_ASSOC);
        };
        $balances=fn()=>$this->native->withDatabase($b,fn(PDO $db)=>$db->query("SELECT pile_code, opening_kg
            + COALESCE((SELECT SUM(qty_kg) FROM movements WHERE status='posted' AND to_pile_id=p.id),0)
            - COALESCE((SELECT SUM(qty_kg) FROM movements WHERE status='posted' AND from_pile_id=p.id),0)
            FROM piles p WHERE is_demo=0 ORDER BY pile_code")->fetchAll(PDO::FETCH_KEY_PAIR));
        // FL-115 original_rule. A fifty-tonne transfer conserves the combined quantity.
        $original=$post($doc);
        self::assertSame(['OUT'=>50000,'ROM-1'=>50000],$balances());
        $void($doc);
        $cancelled=$this->api($a,"/api/dockets/{$doc['id']}")['docket'];
        $projectReturn=fn($receipt)=>$facts->projection('C162',$reversed,$policy,$doc['id'],$cancelled['version'],$receipt);
        $this->denied('missing_dispatch',fn()=>$projectReturn(null));
        $this->denied('dispatch_conflict',fn()=>$projectReturn(['receipt'=>'wrong']+$original));
        $this->denied('not_actionable',fn()=>$project($issued,$policy,$cancelled['version']));
        $return=$projectReturn($original);
        self::assertSame($reversed,array_keys($return));
        self::assertSame('kg',$return['unit']);
        self::assertSame('50000',$return['mass_qty']);
        self::assertSame($doc['docket_number'],$return['docket_ref']);
        self::assertSame($original['receipt'],$return['movement_ref']);
        self::assertStringStartsWith('REV-',$return['reversal_ref']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D',$return['reversed_at']);
        self::assertDoesNotMatchRegularExpression('/private|driver|customer|price|reason|approved_by|cents/i',
            json_encode([$projection,$return],JSON_THROW_ON_ERROR));
        self::assertSame(['OUT'=>50000,'ROM-1'=>50000],$balances());
        $second=$post($cancelled);
        self::assertSame($original['id'],$second['causation_id']);
        self::assertNotSame($original['receipt'],$second['receipt']);
        self::assertSame(['OUT'=>0,'ROM-1'=>100000],$balances());
        self::assertSame(60000,$remaining());
    }
}
