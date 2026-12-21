<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Suites\SuiteCatalogue;
use FormLogic\Services\Workspace\{AssetInbox, MiningContract, RequestCatalogue};
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SuiteAssetReviewTest extends TestCase
{
    use SuiteLookupFixture { setUp as private init; }
    use SyntheticGuestRows;

    private const SLOT='2090-01-03';
    private const STAMP='2026-01-02T00:00:00Z';

    protected function setUp(): void
    {
        $this->init();
        foreach (['WORKSPACE_WRITE','WORKSPACE_EVENTS','SUITES_REVIEW_INBOX','SUITES_PRIVATE_LOOKUPS','SUITES_ASSET_REVIEW'] as $flag) $_ENV[$flag]='1';
    }

    public static function cases(): iterable
    {
        foreach (AssetInbox::PLANS as $id=>[$source,$dest]) yield $id=>[$id,$source,$dest];
    }

    private function row(string $app,string $table,array $values): void
    {
        $values+=['created_at'=>self::STAMP];
        if (!in_array($table,['approvals','revisions','arrivals','weights','stock_categories'],true)) $values+=['updated_at'=>self::STAMP];
        $columns=implode(',',array_keys($values));
        $params=implode(',',array_fill(0,count($values),'?'));
        $this->seed($app,"INSERT INTO $table ($columns) VALUES ($params)",array_values($values));
    }

    private function stock(string $id,string $s,string $d): void
    {
        $this->row($d,'locations',['id'=>'l','location_code'=>'LOC-1','name'=>'Store','capacity_units'=>30]);
        if (AssetInbox::PLANS[$id][3]==='location') {
            $this->row($d,'assets',['id'=>'existing','asset_code'=>'USED','qr_payload'=>'EXISTING','name'=>'Occupied','location_id'=>'l']);
        }
        if (in_array($id,['C006','C231','C267','C288','C070'],true)) {
            $this->row($d,'custodians',['id'=>'custodian','custodian_code'=>'CT-1','full_name'=>'Private']);
            $this->row($d,'assets',['id'=>'asset','asset_code'=>$id==='C288'?'KEY-1':'A-1','qr_payload'=>'QR-1','name'=>'Unit',
                'location_id'=>'l','custodian_id'=>$id==='C288'?'custodian':null,'unit'=>$id==='C288'?'each':'unit']);
        }
        if ($id==='C006') {
            $this->populate($s,[
                'gear'=>['gear_type'=>'lens','asset_tag'=>'A-1','serial_number'=>'SER-1','status'=>'checked_out'],
                'productions'=>['status'=>'active','shoot_start_date'=>'2026-01-02','shoot_end_date'=>self::SLOT],
                'kits'=>['status'=>'checked_out','start_date'=>'2026-01-02','end_date'=>self::SLOT],
                'kit_members'=>['member_status'=>'issued','issued_at'=>self::STAMP],
                'handovers'=>['handover_type'=>'checkout','technician_name'=>'Private','counterparty_name'=>'Private'],
                'gear_custody_events'=>['gear_id'=>'1','kit_id'=>'1','kit_member_id'=>'1','production_id'=>'1','handover_id'=>'1',
                    'event_type'=>'issued','created_at'=>self::STAMP],
            ]);
            $this->seed($d,"UPDATE assets SET serial_number='SER-1' WHERE id='asset'");
        }
        if ($id==='C031') {
            $this->populate($s,['units'=>['status'=>'active','serial_number'=>'000042','asset_tag'=>'AC-01',
                'model_number'=>'MX01','installed_on'=>'2026-01-01']]);
        }
        if ($id==='C070') {
            $this->row($d,'locations',['id'=>'other','location_code'=>'R-2','name'=>'New rack','capacity_units'=>30]);
            $this->populate($s,['sets'=>['set_tag'=>'A-1','season_type'=>'winter','status'=>'stored','rack_id'=>'1'],
                'movements'=>['movement_type'=>'relocate','to_rack_id'=>'1','to_rack_code'=>'R-2','created_at'=>self::STAMP]]);
        }
        if ($id==='C231') {
            $this->row($s,'teams',['id'=>'t','team_code'=>'T-1','name'=>'Team']);
            $this->row($s,'players',['id'=>'p','player_code'=>'P-1','team_id'=>'t','display_name'=>'Private']);
            $this->row($s,'stock',['id'=>'a','item_code'=>'A-1','team_id'=>'t','label'=>'Jersey','last_inspected_date'=>'2026-01-02']);
            $this->row($s,'issues',['id'=>'i','issue_code'=>'I-1','team_id'=>'t','stock_id'=>'a','player_id'=>'p','issued_date'=>'2026-01-01',
                'due_return_date'=>'2026-01-02','status'=>'returned','closed_at'=>'2026-01-02T00:00:00.123456Z']);
            $this->row($s,'returns',['id'=>'r','return_code'=>'R-1','issue_id'=>'i','stock_id'=>'a','team_id'=>'t','player_id'=>'p',
                'returned_date'=>'2026-01-02','created_at'=>'2026-01-02T00:00:00.123456Z']);
            $this->row($d,'stocktakes',['id'=>'stocktake','stocktake_code'=>'ST-1','title'=>'Stocktake','location_id'=>'l']);
        }
        if ($id==='C267') {
            $this->row($s,'batches',['id'=>'b','batch_code'=>'B-1','name'=>'Batch','target_date'=>'2026-01-02','status'=>'active']);
            $this->row($s,'workers',['id'=>'w','worker_code'=>'W-1','full_name'=>'Private']);
            $this->row($s,'devices',['id'=>'a','asset_tag'=>'A-1','batch_id'=>'b','model_name'=>'Private','assigned_worker_id'=>'w','status'=>'issued']);
            $this->row($s,'checks',['id'=>'k','check_code'=>'K-1','device_id'=>'a','batch_id'=>'b','item_label'=>'Check','status'=>'passed']);
            $this->row($s,'handovers',['id'=>'r','handover_code'=>'H-1','device_id'=>'a','worker_id'=>'w','batch_id'=>'b',
                'issued_date'=>'2026-01-01','acknowledged_at'=>self::STAMP,'status'=>'acknowledged']);
        }
        if ($id==='C288') {
            $this->row($s,'workers',['id'=>'w','worker_code'=>'W-1','full_name'=>'Private','status'=>'offboarding']);
            $this->row($s,'departures',['id'=>'d','departure_code'=>'D-1','worker_id'=>'w','final_working_day'=>'2026-01-03','status'=>'in_progress']);
            $this->row($s,'items',['id'=>'a','item_code'=>'I-1','worker_id'=>'w','departure_id'=>'d','item_name'=>'Key','asset_tag'=>'KEY-1',
                'status'=>'returned','returned_at'=>'2026-01-02']);
            $this->row($s,'receipts',['id'=>'r','receipt_code'=>'R-1','worker_id'=>'w','item_id'=>'a','departure_id'=>'d',
                'received_by_name'=>'Private','received_date'=>'2026-01-02','quantity_returned'=>1]);
        }
        if ($id==='C306') {
            $this->row($s,'gear',['id'=>'r','asset_tag'=>'G-1','serial_number'=>'0000712-A','name'=>'Private','gear_type'=>'camera_body']);
        }
        if ($id==='C311') {
            $this->row($s,'instruments',['id'=>9812,'asset_tag'=>'INST-1','serial_number'=>'0000712-A','instrument_type'=>'Violin','brand_model'=>'Private']);
        }
        if ($id==='C336') {
            $this->row($s,'stock_categories',['id'=>'z','name'=>'Decorative plants']);
            $this->row($s,'pieces',['id'=>'r','sku'=>'P-1','category_id'=>'z','name'=>'Private','warehouse_bay'=>'Private Bay']);
        }
        if ($id==='C372') {
            $this->row($s,'holes',['id'=>'h','hole_code'=>'H-1']);
            $this->row($s,'racks',['id'=>'a','rack_code'=>'R-1','location'=>'Private']);
            $this->row($s,'trays',['id'=>'r','hole_id'=>'h','tray_number'=>1,'from_mm'=>0,'to_mm'=>1000,
                'rack_id'=>'a','rack_position'=>'A1','status'=>'stored']);
        }
        if ($id==='C437') {
            $this->row($s,'rooms',['id'=>'a','room_code'=>'R-1','name'=>'Private']);
            $this->row($s,'devices',['id'=>'r','device_code'=>'D-1','room_id'=>'a','asset_tag'=>'A-1','device_name'=>'Private',
                'equipment_model'=>'Projector','serial_number'=>'0000712-A']);
        }
    }

    private function collections(string $id,string $s,string $d): void
    {
        if ($id==='C123') $this->row($d,'shelves',['id'=>'shelf','shelf_code'=>'SH-1','capacity_bags'=>5]);
        else $this->row($d,'slots',['id'=>'slot','slot_code'=>'S-1','label'=>'Counter','slot_date'=>self::SLOT,
            'start_time'=>'09:00','end_time'=>'12:00','max_orders'=>5]);
        if ($id==='C109') {
            $this->row($s,'orders',['id'=>'o','order_number'=>'C-1','customer_name'=>'Private','event_date'=>self::SLOT,
                'pickup_date'=>self::SLOT,'pickup_time'=>'09:30','status'=>'ready','bench_card_signed_by'=>'Private']);
            $this->row($s,'designs',['id'=>'d','order_id'=>'o','design_code'=>'D-1']);
            $this->row($s,'revisions',['id'=>'r','design_id'=>'d','order_id'=>'o','revision_number'=>1,'revision_summary'=>'Private','status'=>'approved']);
            $this->row($s,'approvals',['id'=>'a','order_id'=>'o','design_id'=>'d','revision_id'=>'r','revision_number'=>1,
                'decision'=>'approved','is_active'=>1]);
            $this->seed($s,"UPDATE orders SET active_design_id='d',approved_revision_id='r',approved_revision_number=1 WHERE id='o'");
            $this->seed($s,"UPDATE designs SET latest_revision_id='r',latest_revision_number=1 WHERE id='d'");
        }
        if ($id==='C113') {
            $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
            $this->row($s,'orders',['id'=>'o','order_code'=>'O-1','customer_id'=>'buyer','order_date'=>'2090-01-01','collection_date'=>self::SLOT,
                'status'=>'ready_for_collection','ready_at'=>self::STAMP,'recorded_weight_grams'=>3500]);
            $this->row($s,'cuts',['id'=>'cut','cut_code'=>'CUT-1','name'=>'Cut']);
            $this->row($s,'preferences',['id'=>'pref','order_id'=>'o','cut_id'=>'cut','cut_name_snapshot'=>'Cut']);
            $this->row($s,'packs',['id'=>'pack','pack_code'=>'P-1','order_id'=>'o','preference_id'=>'pref','label_text'=>'Private',
                'storage_location'=>'Private','packed_date'=>'2090-01-02','use_by_date'=>'2090-01-04']);
            $this->row($s,'weights',['id'=>'w','order_id'=>'o','preference_id'=>'pref','gross_grams'=>3500,'net_grams'=>3500]);
        }
        if ($id==='C116') {
            $this->row($s,'plans',['id'=>'plan','plan_code'=>'PL-1','plan_name'=>'Plan']);
            $this->row($s,'hubs',['id'=>'hub','hub_code'=>'HUB-1','hub_name'=>'Hub']);
            $this->row($s,'households',['id'=>'home','household_code'=>'HOME-1','household_name'=>'Private','primary_contact'=>'Private']);
            $base=['household_id'=>'home','plan_id'=>'plan','hub_id'=>'hub'];
            $this->row($s,'shares',['id'=>'share','share_code'=>'SHARE-1','start_date'=>'2089-01-01','end_date'=>'2090-01-31']+$base);
            $this->row($s,'harvests',['id'=>'h','harvest_code'=>'HRV-1','harvest_date'=>'2090-01-02','pickup_date'=>self::SLOT,'week_label'=>'Week 1']);
            $this->row($s,'boxes',['id'=>'box','box_code'=>'BOX-1','harvest_id'=>'h','share_id'=>'share','fulfilment_status'=>'ready']+$base);
        }
        if ($id==='C122') {
            $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
            $this->row($s,'services',['id'=>'svc','service_code'=>'SVC-1','service_name'=>'Alter']);
            $this->row($s,'tickets',['id'=>'ticket','ticket_ref'=>'T-1','customer_id'=>'buyer','intake_date'=>'2089-12-11','promised_date'=>self::SLOT]);
            $base=['ticket_id'=>'ticket','customer_id'=>'buyer','service_id'=>'svc','due_date'=>self::SLOT];
            $this->row($s,'garments',['id'=>'g','garment_code'=>'G-1','garment_label'=>'Trousers','status'=>'ready']+$base);
            $this->row($s,'garments',['id'=>'other','garment_code'=>'G-2','garment_label'=>'Jacket','status'=>'in_alteration']+$base);
            $this->row($s,'tasks',['id'=>'task','garment_id'=>'g','ticket_id'=>'ticket','task_title'=>'Task','status'=>'done','completed_at'=>self::STAMP]);
        }
        if ($id==='C123') {
            $this->row($s,'customers',['id'=>'buyer','customer_code'=>'C-1','full_name'=>'Private']);
            $this->row($s,'services',['id'=>'svc','service_code'=>'SVC-1','name'=>'Laundry']);
            $this->row($s,'orders',['id'=>'o','order_code'=>'O-1','customer_id'=>'buyer','intake_date'=>'2089-12-11','promised_date'=>self::SLOT,'status'=>'ready']);
            $this->row($s,'rails',['id'=>'rail','rail_code'=>'R-1','zone_name'=>'Private']);
            $this->row($s,'garments',['id'=>'g','order_id'=>'o','service_id'=>'svc','service_name_snapshot'=>'Laundry',
                'garment_description'=>'Private','stage'=>'ready','location_type'=>'rail','rail_id'=>'rail','bagged_at'=>self::STAMP]);
            $this->row($s,'tags',['id'=>'tag','tag_number'=>'TAG-1','garment_id'=>'g','order_id'=>'o']);
        }
        if ($id==='C353') {
            $this->row($s,'readers',['id'=>'person','reader_code'=>'R-1','full_name'=>'Private']);
            $this->row($s,'titles',['id'=>'title','isbn'=>'9780000000002','isbn_normalized'=>'9780000000002','title'=>'Private']);
            $this->row($s,'requests',['id'=>'req','request_code'=>'REQ-1','title_id'=>'title','reader_id'=>'person',
                'request_date'=>'2089-12-01','qty_allocated'=>1,'status'=>'on_hold']);
            $this->row($s,'arrivals',['id'=>'arrival','arrival_code'=>'A-1','title_id'=>'title','received_date'=>'2090-01-01','qty_arrived'=>2,'qty_allocated'=>2]);
            $this->row($s,'holds',['id'=>'hold','hold_code'=>'H-1','title_id'=>'title','request_id'=>'req','reader_id'=>'person','arrival_id'=>'arrival',
                'allocated_date'=>'2090-01-01','expires_date'=>'2090-01-05','qty_held'=>1]);
        }
    }

    private function materials(string $id,string $s,string $d): void
    {
        [, $rows,$dest]=iterator_to_array(MaterialsEvidenceTest::cases())[$id];
        if ($id==='C296') $rows['orders']['order_code']='ORD-1';
        if ($id==='C373') $rows['work_orders']['wo_code']='WO-1';
        $this->populate($s,$rows);
        if ($id==='C296') {
            $this->seed($s,"UPDATE bags SET status='collected',shelf_id=NULL,collected_at='2026-10-01T09:00:00Z',collected_handover_id='1'");
            $this->seed($s,"UPDATE orders SET status='collected'");
        }
        $this->populate($d,$dest+match($id) {
            'C130'=>['orders'=>['status'=>'planned','unit_label_snapshot'=>'mm']],
            'C152'=>[],
            'C181'=>['partners'=>['status'=>'active']],
            'C234'=>['requests'=>['unit_label'=>'tin','qty_requested'=>5,'needed_by_date'=>'2026-10-01','status'=>'open'],
                'partners'=>['status'=>'active']],
            'C296'=>['orders'=>['order_code'=>'ORD-1','status'=>'fulfilled','is_internal'=>0]],
            'C373'=>['jobs'=>['job_code'=>'JOB-1','work_order_ref'=>'WO-1','planned_start_date'=>'2026-10-01',
                'planned_end_date'=>'2026-10-02','status'=>'planned'],'shutdowns'=>['status'=>'planning']],
            'C381','C404'=>['machines'=>['status'=>'in_maintenance']],
        });
    }

    private function snapshot(string $app): string
    {
        return $this->native->withDatabase($app,static function(PDO $db) {
            $query="SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name";
            $rows=[];
            foreach ($db->query($query)->fetchAll(PDO::FETCH_COLUMN) as $table) {
                if (preg_match('/^[a-zA-Z0-9_]+$/D',$table)) $rows[$table]=$db->query("SELECT * FROM \"$table\"")->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        },true);
    }

    #[DataProvider('cases')]
    public function testOwnerReview(string $id,string $source,string $dest): void
    {
        $starts=SuiteCatalogue::route($id)['requested_by'];
        $apps=$this->start([end($starts)],[$source,$dest]);
        $a=$apps[$source];
        $b=$apps[$dest];
        foreach ($apps as $number=>$app) {
            $site=RequestCatalogue::pack($number);
            $this->seed($app,"UPDATE {$site['settings']} SET setup_completed=1,{$site['site']}=?",[self::SITE]);
        }
        if ($dest==='FL-243') $this->stock($id,$a,$b);
        elseif ($dest==='FL-244') $this->collections($id,$a,$b);
        else $this->materials($id,$a,$b);
        $history=[$this->snapshot($a),$this->snapshot($b)];
        $suite=$this->installation['installationId'];
        $r=array_column($this->installation['connections'],null,'id')[$id];
        self::assertTrue($r['ready'],json_encode($r));
        $call=fn($app,$op,$input)=>$this->host->run($app,$this->user,['operation'=>$op]+$input);
        $recipe=MiningContract::recipe($id);
        $body=['recipe'=>$id,'business'=>$this->installation['businessId'],'destination'=>$b,'zone'=>'Australia/Sydney',
            'confirmedSite'=>true,'reviewOnly'=>true,'confirmedPrivate'=>true,'confirmedAsset'=>true,
            'evidenceRef'=>'LOCAL-REVIEW-447','expiresAt'=>time()+900,
            'selection'=>array_intersect_key($recipe,['fields'=>1,'targetFields'=>1])];
        if (AssetInbox::ledger($id)) $body['checkPeriodConfirmed']=true;
        if ($id==='C006') $body['approvedTime']='10:30';
        if (AssetInbox::handoff($id)) $body['confirmedHandoff']=true;
        if ($id==='C152') $body['confirmedHandling']=true;
        if ($recipe['targetKey']==='location') $body['assetCode']='LOCAL-1';
        if ($id==='C031') $body['modelCode']='MX01';
        foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
            $rows=$call($a,'choices',['instance'=>$app]+$body)['rows'];
            // Freight ships with several active routes. Select only the fixture under review.
            if ($id==='C152' && $key==='target') $rows=array_values(array_filter($rows,static fn($r)=>$r['code']==='TEST'));
            self::assertCount(1,$rows,$id.' '.$key.' '.json_encode($rows));
            self::assertDoesNotMatchRegularExpression('/Private|Confidential/i',json_encode($rows));
            $body[$key]=$rows[0]['id'];
        }
        $this->denied('suite_review_required',fn()=>$call($a,'preview',$body));
        $review=fn(array $input)=>$this->routes->review($suite,$this->user,
            ['decisions'=>[$input+['routeId'=>$id,'revision'=>1,'operation'=>'preview']+$body]])['results'][0];
        foreach (['confirmedAsset','confirmedPrivate','confirmedHandoff','confirmedHandling'] as $check) {
            if (isset($body[$check])) self::assertSame('consent_required',$review([$check=>false])['code']);
        }
        self::assertSame('owner_review_required',$review(['delegate'=>'other'])['code']);
        self::assertSame('review_only_consent_required',$review(['reviewOnly'=>false])['code']);
        self::assertSame('evidence_required',$review(['evidenceRef'=>''])['code']);
        if (isset($body['checkPeriodConfirmed'])) self::assertSame('period_confirmation_required',$review(['checkPeriodConfirmed'=>false])['code']);
        if (isset($body['assetCode'])) {
            self::assertSame('invalid_field',$review(['assetCode'=>''])['code']);
            self::assertSame('asset_exists',$review(['assetCode'=>'used'])['code']);
        }
        if ($id==='C031') self::assertSame('missing_mapping',$review(['modelCode'=>'OTHER'])['code']);
        if ($id==='C006') self::assertSame('invalid_instant',$review(['approvedTime'=>''])['code']);
        $preview=$review([]);
        self::assertTrue($preview['success'],"$id ".json_encode($preview));
        $facts=$preview['preview']['reviewFields'];
        $expected=array_values(array_diff($this->design['connections'][$id]['fields'],match ($id) {
            'C306'=>['model_code'],'C311'=>['serial_no'],'C288'=>['returned_at'],'C109'=>['box_count'],
            'C116'=>['slot_ref','quantity','unit'],'C152'=>['bale_count','weight_qty','unit'],'C353'=>['ready_at'],default=>[],
        }));
        self::assertSame($expected,array_keys($facts));
        self::assertDoesNotMatchRegularExpression('/Private|Confidential/i',json_encode($facts));
        foreach ($facts as $key=>$value) {
            if (str_ends_with($key,'_at')) self::assertArrayHasKey('utc',$value);
            if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{40,64}$/D',$value);
        }
        if (isset($facts['serial_no'])) self::assertSame($id==='C031'?'000042':'0000712-A',$facts['serial_no']);
        if ($id==='C130') self::assertSame(['1200','mm'],[$facts['length_qty'],$facts['unit']]);
        if ($id==='C234') self::assertSame(['5','tin'],[$facts['quantity'],$facts['unit']]);
        $activate=['operation'=>'activate','enrol'=>true,'confirm'=>$preview['preview']['digest']];
        self::assertSame('stale_preview',$review(['evidenceRef'=>'NEW']+$activate)['code']);
        if ($id==='C006') self::assertSame('stale_preview',$review(['approvedTime'=>'11:00']+$activate)['code']);
        $grant=$review($activate);
        self::assertTrue($grant['success'],json_encode($grant));
        $q=['link'=>$grant['linkId'],'revision'=>$grant['linkRevision']];
        $send=$q+['confirm'=>$activate['confirm']];
        $call($a,'enable',$send);
        for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
        $inspect=fn()=>$call($b,'inspect',$q);
        $result=$inspect();
        self::assertStringNotContainsString($body['evidenceRef'],json_encode($result));
        self::assertDoesNotMatchRegularExpression('/Private|Confidential/i',json_encode($result));
        self::assertSame([$facts],$result['state']['references']);
        $accept=$q+['confirm'=>$result['state']['decisionToken']];
        $change=$this->db->prepare('UPDATE workspace_grants SET revision=? WHERE link_id=? AND operation=?');
        foreach (array_unique(['private',...$r['policies']]) as $scope) {
            $change->execute([$q['revision']+1,$q['link'],$scope]);
            $this->denied('not_permitted',fn()=>$call($b,'acknowledge',$accept));
            $change->execute([$q['revision'],$q['link'],$scope]);
        }
        for ($i=0;$i<2;$i++) self::assertSame('reviewed',$call($b,'acknowledge',$accept)['status']);
        self::assertSame('reviewed',$call($a,'inspect',$q)['state']['requestStatus']);
        self::assertSame($history,[$this->snapshot($a),$this->snapshot($b)]);
        $_ENV['SUITES_ASSET_REVIEW']='0';
        $this->denied('unknown_contract',$inspect);
        $_ENV['SUITES_ASSET_REVIEW']='1';
        $table=match ($dest) {
            'FL-243'=>'locations','FL-244'=>$id==='C123'?'shelves':'slots','FL-091'=>'orders','FL-035'=>'routes',
            'FL-187'=>$id==='C181'?'partners':'requests','FL-247'=>'orders','FL-120'=>'jobs','FL-097'=>'machines',
        };
        $this->seed($b,"UPDATE $table SET version=version+1");
        $this->denied('mapping_changed',$inspect);
        fwrite(STDERR,"Inbox proof ".$id.PHP_EOL);
    }
}
