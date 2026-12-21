<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{SupplementalInbox,RequestCatalogue,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/SyntheticGuestRows.php';

final class SuiteSupplementalReviewTest extends TestCase
{
    use SpecialistFixture, SyntheticGuestRows;

    /** Source rows, destination rows, owner instruction and exact non-reference results. */
    public static function cases(): iterable
    {
        $cases=[
            'C103'=>[['retreats'=>['retreat_code'=>'RET-1','start_date'=>'2090-01-01','end_date'=>'2090-01-04'],
                    'rooms'=>['retreat_id'=>'1','accommodation_type'=>'shared_bunk','capacity'=>6]],
                ['room_blocks'=>['block_ref'=>'BLOCK-1','block_type'=>'private_group','room_id'=>'1',
                    'start_date'=>'2090-01-01','end_date'=>'2090-01-04','nights_count'=>3,'group_name'=>'Private group'],
                    'rooms'=>['room_code'=>'DORM-1','room_type'=>'mixed_dorm']],
                ['confirmedGroupMapping'=>true,'minimumGroup'=>5,'instructionCount'=>6],
                ['room_type'=>'mixed_dorm','bed_count'=>6,'start_date'=>'2090-01-01','end_date'=>'2090-01-04']],
            'C095'=>[['properties'=>['install_date'=>'2090-01-03','status'=>'reserved'],'rooms'=>['property_id'=>'1'],'pieces'=>['sku'=>'CHAIR-1'],'placements'=>['piece_id'=>'1','property_id'=>'1','room_id'=>'1'],'deliveries'=>['property_id'=>'1','scheduled_date'=>'2090-01-03']],
                ['orders'=>['status'=>'scheduled','access_confirmed'=>1],'items'=>['order_id'=>'1','sku'=>'CHAIR-1','qty'=>1,'status'=>'arrived'],'appointments'=>['order_id'=>'1','scheduled_date'=>'2090-01-03','time_window'=>'08:00-12:00']],
                [],
                []],
            'C118'=>[['pitches'=>['pitch_code'=>'P1'],'shifts'=>['pitch_id'=>'1','service_date'=>'2090-01-03','start_time'=>'10:00','end_time'=>'17:00','status'=>'planned']],
                ['events'=>['status'=>'allocated','bump_in_date'=>'2090-01-02','event_date'=>'2090-01-03'],'applicants'=>['event_id'=>'1','status'=>'approved','requested_power_amps'=>10],'requirements'=>['event_id'=>'1','applicant_id'=>'1','req_type'=>'power','provision_status'=>'matched','requested_amps'=>10],'pitches'=>['event_id'=>'1','pitch_code'=>'P1','power_amps'=>15],'allocations'=>['event_id'=>'1','applicant_id'=>'1','start_pitch_id'=>'1','pitch_span'=>1,'allocated_power_amps'=>15,'bump_in_slot'=>'08:00 - 09:00'],'allocation_pitches'=>['event_id'=>'1','allocation_id'=>'1','pitch_id'=>'1','is_active'=>1]],
                ['instructionAt'=>'2090-01-02T08:00','instructionCount'=>10],
                ['power_qty'=>'10','unit'=>'A']],
            'C341'=>[['retreats'=>['start_date'=>'2090-01-01','end_date'=>'2090-01-04'],'sessions'=>['retreat_id'=>'1','category'=>'meal','session_date'=>'2090-01-03','start_time'=>'18:00','end_time'=>'19:00','capacity'=>10]],
                ['dining_groups'=>['status'=>'open','service_date'=>'2090-01-03','sitting_time'=>'18:00','party_size'=>6]],
                ['minimumGroup'=>5,'instructionCount'=>6],
                ['portions_count'=>6]],
            'C008'=>[['garments'=>['circulation_status'=>'awaiting_cleaning'],'cleaning_runs'=>['due_ready_date'=>'2090-01-03','garment_id'=>'1']],
                ['services'=>['service_code'=>'DRY-1']],
                ['instructionAt'=>'2090-01-03T09:00'],
                ['service_code'=>'DRY-1']],
            'C019'=>[['instruments'=>['status'=>'in_repair'],'repairs'=>['instrument_id'=>'1','estimated_ready_date'=>'2090-01-03','completed_date'=>'']],
                ['machines'=>[]],
                ['instructionAt'=>'2090-01-03T09:00','instructionCode'=>'mechanical'],
                ['fault_code'=>'mechanical']],
            'C027'=>[['sites'=>['property_type'=>'strata'],'zones'=>['site_id'=>'1'],'visits'=>['site_id'=>'1','status'=>'completed','completed_date'=>'2026-01-01'],'actions'=>['site_id'=>'1','zone_id'=>'1','visit_id'=>'1','action_type'=>'chemical_treatment']],
                ['buildings'=>[]],
                ['instructionDate'=>'2090-01-03'],
                ['action_code'=>'pest_escalation','due_date'=>'2090-01-03']],
            'C051'=>[['rooms'=>['property_id'=>'1'],'defects'=>['room_id'=>'1','property_id'=>'1','severity'=>'safety_critical']],
                ['buildings'=>[]],
                ['instructionCode'=>'safety','instructionPriority'=>'urgent'],
                ['defect_code'=>'safety','priority_code'=>'urgent']],
            'C087'=>[['fixtures'=>['property_id'=>'1','room_id'=>'1'],'inspections'=>['property_id'=>'1','status'=>'finalised','issued_at'=>'2026-01-04T12:00:00Z','finalised_at'=>'2026-01-05T00:00:00Z'],'inspection_items'=>['inspection_id'=>'1','property_id'=>'1','room_id'=>'1','fixture_id'=>'1','condition_rating'=>'damaged','is_undamaged'=>0,'text_locked'=>1,'agent_recorded_at'=>'2026-01-04T10:23:00Z']],
                ['rooms'=>[]],
                [],
                ['condition_code'=>'damaged']],
            'C093'=>[['stays'=>['check_in'=>'2090-01-01','check_out'=>'2090-01-03','nights'=>2]],
                ['properties'=>[]],
                ['instructionAt'=>'2090-01-03T09:00','instructionCount'=>3],
                ['pack_count'=>3]],
            'C096'=>[['bookings'=>['check_in_date'=>'2090-01-01','check_out_date'=>'2090-01-03','adults'=>2,'children'=>1]],
                ['operators'=>[],'listings'=>['operator_id'=>'1','needs_info_update'=>0]],
                ['instructionDate'=>'2090-01-02','instructionCount'=>2],
                ['guest_count'=>2,'visit_date'=>'2090-01-02']],
            'C097'=>[['cleaning_tasks'=>['due_date'=>'2090-01-03','room_id'=>'1']],
                ['properties'=>[],'linen_types'=>['sku_code'=>'SKU-1'],'packs'=>['property_id'=>'1','status'=>'delivered','pickup_date'=>'2090-01-03'],'pack_lines'=>['pack_id'=>'1','linen_type_id'=>'1','sku_code'=>'SKU-1','qty_packed'=>10,'qty_delivered'=>10,'qty_collected'=>1]],
                ['instructionAt'=>'2090-01-03T09:00','instructionCount'=>6],
                ['linen_type'=>'SKU-1','quantity'=>'6','unit'=>'ea']],
            'C106'=>[['tickets'=>['pickup_window_end'=>'2026-01-02T11:00:00Z','status'=>'stored','bag_count'=>1,'remaining_count'=>1]],
                ['locations'=>[]],
                ['instructionDate'=>'2026-01-04'],
                ['issue_date'=>'2026-01-04']],
            'C143'=>[['batches'=>['stage'=>'saleable','available_qty'=>5,'initial_qty'=>5,'botanical_name_snapshot'=>'Eucalyptus']],
                ['species'=>['botanical_name'=>'Eucalyptus']],
                ['instructionCount'=>3],
                ['quantity'=>'3','unit'=>'ea']],
            'C182'=>[['pets'=>['owner_id'=>'1','species'=>'dog'],'enclosures'=>['species'=>'dog'],'stays'=>['pet_id'=>'1','owner_id'=>'1','check_in_date'=>'2090-01-01','check_out_date'=>'2090-01-04']],
                ['pets'=>['client_id'=>'1'],'styles'=>['pet_id'=>'1','client_id'=>'1','style_code'=>'CUT-2']],
                ['instructionAt'=>'2090-01-03T09:00'],
                ['service_code'=>'CUT-2']],
            'C207'=>[['requests'=>['status'=>'client_approved','approved_date'=>'2026-01-01','look_id'=>'1']],
                ['samples'=>[]],
                ['instructionDate'=>'2090-01-03'],
                ['due_date'=>'2090-01-03']],
            'C211'=>[['commissions'=>['client_id'=>'1','status'=>'fitting_ready','target_collection_date'=>'2090-01-06'],'fittings'=>['commission_id'=>'1','client_id'=>'1','status'=>'needs_adjustments','fitting_date'=>'2026-01-01']],
                ['services'=>['service_code'=>'HEM'],'garments'=>['service_id'=>'1','status'=>'pinned','due_date'=>'2090-01-04']],
                ['instructionAt'=>'2090-01-03T09:00'],
                ['alteration_code'=>'HEM']],
            'C222'=>[['teams'=>['team_code'=>'T1'],'fixtures'=>['team_id'=>'1','fixture_date'=>'2090-01-05']],
                ['teams'=>['team_code'=>'T1'],'stock'=>['team_id'=>'1']],
                [],
                ['quantity'=>'1','unit'=>'ea']],
            'C320'=>[['moves'=>['status'=>'completed'],'loading_checklist'=>['move_id'=>'1','status'=>'damaged','load_seq'=>2],'handovers'=>['move_id'=>'1','signed_by_name'=>'Private','damaged_items_count'=>1,'exceptions_json'=>'[{"load_seq":2,"status":"damaged"}]']],
                ['deliveries'=>['damaged_cartons'=>1]],
                [],
                ['exception_code'=>'damaged']],
            'C332'=>[['fixtures'=>['property_id'=>'1','room_id'=>'1'],'inspections'=>['property_id'=>'1','status'=>'finalised','issued_at'=>'2026-01-04T12:00:00Z','finalised_at'=>'2026-01-05T00:00:00Z'],'inspection_items'=>['inspection_id'=>'1','property_id'=>'1','room_id'=>'1','fixture_id'=>'1','condition_rating'=>'damaged','is_undamaged'=>0,'text_locked'=>1,'agent_recorded_at'=>'2026-01-04T10:23:00Z']],
                ['buildings'=>[]],
                [],
                ['defect_code'=>'damaged']],
            'C338'=>[['stays'=>['check_in_date'=>'2090-01-01','check_out_date'=>'2090-01-03']],
                ['positions'=>['capacity_slots'=>3]],
                ['instructionAt'=>'2090-01-03T09:00','instructionCount'=>2],
                ['bag_count'=>2]],
            'C351'=>[['arrangements'=>[]],
                ['varieties'=>[]],
                ['instructionDate'=>'2090-01-03','instructionCount'=>12],
                ['stems_count'=>12,'due_date'=>'2090-01-03']],
            'C397'=>[['sample_pieces'=>['sample_id'=>'1'],'loans'=>['sample_id'=>'1','status'=>'returned'],'loan_items'=>['loan_id'=>'1','sample_piece_id'=>'1','status'=>'returned','returned_date'=>'2026-01-02'],'returns'=>['loan_id'=>'1','returned_piece_ids_json'=>'["1"]','return_date'=>'2026-01-02']],
                ['services'=>['service_code'=>'DRY-1']],
                ['instructionDate'=>'2090-01-03'],
                ['service_code'=>'DRY-1','due_date'=>'2090-01-03']],
            'C400'=>[['recitals'=>['recital_date'=>'2090-01-03','start_time'=>'09:00','status'=>'programme_locked'],'performances'=>['recital_id'=>'1','duration_sec'=>300]],
                ['instruments'=>['instrument_type'=>'violin']],
                ['instructionAt'=>'2090-01-03T09:30','instructionEnd'=>'2090-01-03T10:30'],
                ['instrument_type'=>'violin','quantity'=>'1','unit'=>'ea']],
            'C416'=>[[],
                ['spaces'=>['capacity_people'=>100],'sessions'=>['session_date'=>'2090-01-03','space_id'=>'1',
                    'start_time'=>'09:00','end_time'=>'12:00','start_min'=>540,'end_min'=>720,'day_of_week'=>2]],
                ['minimumGroup'=>5],
                ['guest_count'=>6]],
        ];
        foreach ($cases as $id=>$data) yield $id=>[$id,...$data];
    }

    private function attendance(string $s): void
    {
        $this->seed($s,"UPDATE settings SET event_date='2090-01-03'");
        $this->seed($s,"INSERT INTO households(id,household_code,household_name,invited_count,created_at,updated_at)
            VALUES('home','H01','Private',10,'2026-08-11','2026-08-11')");
        for ($i=0;$i<7;$i++) {
            $this->seed($s,"INSERT INTO guests(id,guest_code,household_id,full_name,rsvp_status,dietary_requirements,created_at,updated_at)
                VALUES(?,?,'home','Private guest',?,'Private diet','2026-08-11','2026-08-11')",
                ["G$i","G$i",$i===6?'declined':'confirmed']);
        }
        $this->api($s,'/api/venue-snapshots',['label'=>'Final totals']);
    }

    private function history(string $app): string
    {
        return $this->native->withDatabase($app,static function(PDO $db) {
            $tables=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            $rows=[];
            foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $t) {
                if (preg_match('/^[a-zA-Z0-9_]+$/D',$t)) $rows[$t]=$db->query("SELECT * FROM \"$t\"")->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
        },true);
    }

    #[DataProvider('cases')]
    public function testOwnerInstruction(string $id,array $s,array $d,array $instruction,array $expected): void
    {
        if (!SuiteConsentFixture::requested()) self::markTestSkipped('Run the isolated suite inbox check.');
        $old=$_ENV;
        try {
            foreach (['SUITES_SUPPLEMENTAL_REVIEW','SUITES_REVIEW_INBOX','SUITES_DELIVERY','SUITES_EXTRA_LOOKUPS',
                'SUITES_PRIVATE_LOOKUPS','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            [$a,$b]=$this->pair($id);
            [$source,$dest,,$local]=SupplementalInbox::PLANS[$id];
            foreach ([$a=>$source,$b=>$dest] as $app=>$family) {
                $p=RequestCatalogue::pack($family);
                $this->seed($app,"UPDATE {$p['settings']} SET setup_completed=1,{$p['site']}='Site A'");
            }
            if ($id==='C416') $this->attendance($a);
            else $this->populate($a,$s);
            if ($id==='C341') {
                // A registered spectator is not a meal selection.
                for ($i=0;$i<7;$i++) {
                    $this->seed($a,"INSERT INTO guests(id,guest_code,retreat_id,full_name,created_at,updated_at)
                        VALUES(?,?,'1','Private','t','t')",["G$i","G$i"]);
                    if ($i<6) $this->seed($a,"INSERT INTO enrolments(id,retreat_id,guest_id,session_id,created_at,updated_at)
                        VALUES(?,'1',?,'1','t','t')",["E$i","G$i"]);
                }
            }
            $this->populate($b,$d);
            if ($id==='C103') {
                for ($i=0;$i<6;$i++) {
                    $this->seed($a,"INSERT INTO guests(id,guest_code,retreat_id,full_name,created_at,updated_at)
                        VALUES(?,?,'1','Private guest','t','t')",["G$i","G$i"]);
                    $this->seed($a,"INSERT INTO assignments(id,retreat_id,guest_id,room_id,bed_label,check_in_date,check_out_date,created_at,updated_at)
                        VALUES(?,'1',?,'1',?,'2090-01-01','2090-01-04','t','t')",["A$i","G$i","Private bunk $i"]);
                    $this->seed($b,"INSERT INTO beds(id,room_id,bed_code,bed_label) VALUES(?,'1',?,?)",["B$i","B$i","Private dorm $i"]);
                }
            }
            $history=[$this->history($a),$this->history($b)];
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$op,$in=[])=>$host->run($app,$this->user,['operation'=>$op]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=$instruction+['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Owner instructions'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney','confirmedSupplemental'=>true,'evidenceRef'=>'ORDER-01',
                'expiresAt'=>time()+900,'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            if (SupplementalInbox::isPrivate($id)) {
                $this->denied('consent_required',fn()=>SupplementalInbox::consent($id,$base));
                $base['confirmedPrivate']=true;
            }
            foreach (['instructionCount'=>[0,'invalid_quantity'],'instructionAt'=>['','invalid_instant'],
                'instructionDate'=>['2090-02-31','invalid_date'],'instructionCode'=>['custom note','invalid_field'],
                'minimumGroup'=>[4,'aggregate_suppressed'],'evidenceRef'=>['','evidence_required']] as $field=>[$invalid,$reason]) {
                if (isset($base[$field])) $this->denied($reason,fn()=>SupplementalInbox::consent($id,[$field=>$invalid]+$base));
            }
            if ($id==='C103') {
                $this->denied('consent_required',fn()=>SupplementalInbox::consent($id,['confirmedGroupMapping'=>false]+$base));
                $this->denied('aggregate_suppressed',fn()=>SupplementalInbox::consent($id,['minimumGroup'=>7]+$base));
                $this->denied('aggregate_suppressed',fn()=>SupplementalInbox::consent($id,['instructionCount'=>4]+$base));
                // A cancellation, a duplicate bed or an inconsistent date must suppress the entire group.
                foreach ([
                    ["UPDATE guests SET status='cancelled' WHERE id='G5'","UPDATE guests SET status='registered' WHERE id='G5'"],
                    ["UPDATE assignments SET bed_label='Private bunk 1' WHERE id='A5'","UPDATE assignments SET bed_label='Private bunk 5' WHERE id='A5'"],
                    ["UPDATE assignments SET check_in_date='2090-01-02' WHERE id='A5'","UPDATE assignments SET check_in_date='2090-01-01' WHERE id='A5'"],
                    ["UPDATE rooms SET accommodation_type='twin_share'","UPDATE rooms SET accommodation_type='shared_bunk'"],
                    ['UPDATE rooms SET capacity=5','UPDATE rooms SET capacity=6'],
                ] as [$change,$restore]) {
                    $this->seed($a,$change);
                    self::assertSame([],$call($a,'choices',['instance'=>$a]+$base)['rows']);
                    $this->seed($a,$restore);
                }
                $this->seed($b,"UPDATE beds SET turnover_status='dirty' WHERE id IN ('B1','B2')");
                self::assertSame([],$call($a,'choices',['instance'=>$b,'reference'=>'1']+$base)['rows']);
                $this->seed($b,"UPDATE beds SET turnover_status='ready' WHERE id IN ('B1','B2')");
            }
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                // FL-052 and some catalogue packs also ship real reference
                // rows. Exercise only the synthetic record created above.
                if (($key==='target' && $id!=='C095') || $id==='C351') $rows=array_values(array_filter($rows,static fn(array $row)=>$row['id']==='1'));
                self::assertCount(1,$rows,$id.' '.$key.' '.json_encode($rows));
                self::assertStringNotContainsString('Private',json_encode($rows));
                $base[$key]=$rows[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $preview=[];
            $link=$proof->activate(static function(array $facts) use ($recipe,$expected,$local,&$preview) {
                self::assertSame(array_values(array_diff($recipe['fields'],[$local])),array_keys($facts));
                self::assertDoesNotMatchRegularExpression('/Private|ORDER-01|guest_name|customer_name/i',json_encode($facts));
                foreach ($facts as $key=>$value) {
                    if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$value);
                    if (str_ends_with($key,'_at')) self::assertArrayHasKey('utc',$value);
                }
                foreach ($expected as $key=>$value) self::assertSame($value,$facts[$key]);
                $preview=$facts;
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $pending=$call($b,'inspect',$q)['state'];
            self::assertSame([$preview],$pending['references']);
            $decision=$q+['confirm'=>$pending['decisionToken']];
            $this->denied('stale_preview',fn()=>$call($b,'acknowledge',['confirm'=>'stale']+$decision));
            $grant=$this->db->prepare('UPDATE workspace_grants SET revision=? WHERE link_id=? AND operation=?');
            foreach (array_diff($this->design['connections'][$id]['policies'],['standard']) as $scope) {
                $grant->execute([$q['revision']+1,$q['link'],$scope]);
                self::assertSame(1,$grant->rowCount());
                $this->denied('not_permitted',fn()=>$call($b,'acknowledge',$decision));
                $grant->execute([$q['revision'],$q['link'],$scope]);
            }
            for ($i=0;$i<2;$i++) self::assertSame('reviewed',$call($b,'acknowledge',$decision)['status']);
            self::assertSame('reviewed',$call($a,'inspect',$q)['state']['requestStatus']);
            self::assertSame($history,[$this->history($a),$this->history($b)]);
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            $_ENV['SUITES_SUPPLEMENTAL_REVIEW']='0';
            $this->denied('unknown_contract',fn()=>$call($b,'inspect',$q));
            $_ENV['SUITES_SUPPLEMENTAL_REVIEW']='1';
            $table=match($id) {
                'C095'=>'appointments','C097'=>'packs','C118'=>'allocations','C182'=>'styles','C211'=>'garments','C222'=>'stock','C416'=>'sessions',default=>array_key_first($d),
            };
            self::assertMatchesRegularExpression('/^[a-z_]+$/D',$table);
            $this->seed($b,"UPDATE $table SET version=version+1 WHERE id='1'");
            $this->denied('mapping_changed',fn()=>$call($b,'inspect',$q));
            if ($id==='C103') {
                $this->seed($b,"UPDATE room_blocks SET version=1 WHERE id='1'");
                $this->seed($a,"UPDATE assignments SET version=version+1 WHERE id='A1'");
                $this->denied('mapping_changed',fn()=>$call($b,'inspect',$q));
            }
        } finally { $_ENV=$old; }
    }
}
