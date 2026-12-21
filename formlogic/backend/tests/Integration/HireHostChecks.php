<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Tests\Suites\SuiteConsentFixture;

use FormLogic\Services\Workspace\{MiningContract,PolicyFailure,WorkspaceService};
use PDO;

trait HireHostChecks
{
    private WorkspaceService $host;
    private PDO $hostDb;
    private array $earlier=[];

    protected function tearDown(): void
    {
        foreach ($this->earlier as $key=>$value) {
            if ($value===null) unset($_ENV[$key]); else $_ENV[$key]=$value;
        }
    }

    private function runHost(string $app,string $op,array $data=[]): array
    {
        return $this->host->run($app,$this->owner,['operation'=>$op]+$data);
    }

    private function prohibited(string $reason,callable $fn): void
    {
        try { $fn(); self::fail('Expected '.$reason); }
        catch (PolicyFailure $error) { self::assertSame($reason,$error->getMessage()); }
    }

    private function sourcePair(): array
    {
        foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS','WORKSPACE_CONNECTION_EPOCH'] as $key) {
            $this->earlier[$key]=$_ENV[$key]??null;
            $_ENV[$key]=$key==='WORKSPACE_CONNECTION_EPOCH'?bin2hex(random_bytes(16)):'1';
        }
        [$hire,$party,$courier]=$this->install();
        $this->api($hire,'setup',['depot_name'=>'West','currency'=>'AUD']);
        $this->api($party,'setup',['business_name'=>'West','currency'=>'AUD','turnaround_days'=>1]);
        $this->api($courier,'setup',['depot_name'=>'West','service_areas'=>['West'],
            'delivery_outcomes'=>['Delivered','Missing'],'currency'=>'AUD','version'=>1]);
        $asset=$this->api($hire,'assets',['sku'=>'DEP-01','name'=>'Private inventory','tracking_mode'=>'bulk',
            'total_qty'=>3,'quantity_unit'=>'each','daily_rate_cents'=>0])['asset']['id'];
        $this->api($hire,'assets',['sku'=>'DEP-02','name'=>'Private chargeable','tracking_mode'=>'bulk',
            'total_qty'=>10,'quantity_unit'=>'each','daily_rate_cents'=>600])['asset']['id'];
        $component=$this->api($party,'components',['sku'=>'MRQ-01','name'=>'Private marquee','total_qty'=>9,
            'daily_rate_cents'=>98123,'quantity_unit'=>'each'])['component']['id'];
        $kit=$this->api($party,'kits',['code'=>'K01','name'=>'Private kit','guest_capacity'=>50,
            'package_price_cents'=>1234567,'items'=>[['component_id'=>$component,'qty_required'=>3]]])['kit']['id'];
        $reservation=$this->api($party,'reservations',['event_name'=>'Private event','customer_name'=>'Private guest',
            'customer_contact'=>'Private contact','delivery_date'=>self::DAY,'event_date'=>'2030-10-06','collection_date'=>'2030-10-07',
            'kits'=>[['kit_id'=>$kit,'qty'=>1]]])['reservation']['id'];
        $this->api($party,"reservations/$reservation/confirm",[]);
        $overview=$this->runHost($party,'overview');
        self::assertTrue($overview['enabled']);
        self::assertEqualsCanonicalizing(['party','kitHire','courier'],array_column($overview['instances'],'type'));
        $business=$this->runHost($party,'business',['label'=>'Internal events'])['id'];
        return [$party,$hire,$courier,$business,(string)$asset,(string)$component,(string)$reservation];
    }

    private ?SuiteConsentFixture $courierProof=null;

    private function consent(string $source,array $data): array
    {
        $recipe=MiningContract::recipe($data['recipe']);
        $data+=['selection'=>['fields'=>$recipe['fields'],'targetFields'=>$recipe['targetFields']],
            'expiresAt'=>time()+600,'confirmedSite'=>true,'zone'=>'Australia/Sydney'];
        foreach ([$source=>$data['reference'],$data['destination']=>$data['target']] as $id=>$ref) {
            $page=$this->runHost($source,'choices',['instance'=>$id]+$data);
            self::assertSame([$ref],array_column($page['rows'],'id'));
            self::assertStringNotContainsString('Private',json_encode($page,JSON_THROW_ON_ERROR));
        }
        $this->prohibited('expiry_required',fn()=>$this->runHost($source,'preview',['expiresAt'=>null]+$data));
        $this->prohibited('grant_expired',fn()=>$this->runHost($source,'preview',['expiresAt'=>time()-1]+$data));
        $this->prohibited('owner_review_required',fn()=>$this->runHost($source,'preview',['delegate'=>'member']+$data));
        $this->prohibited('site_confirmation_required',fn()=>$this->runHost($source,'preview',['confirmedSite'=>false]+$data));
        $this->prohibited('invalid_instant',fn()=>$this->runHost($source,'preview',['zone'=>'Local']+$data));
        $preview=$this->runHost($source,'preview',$data);
        $this->prohibited('stale_preview',fn()=>$this->runHost($source,'activate',['confirm'=>'wrong','enrol'=>true]+$data));
        if ($data['recipe']==='C005' && SuiteConsentFixture::requested()) {
            $this->courierProof=new SuiteConsentFixture($this->suiteDb,$this->native,$this->suitePacks,
                $this->owner,$this->temporary,$source,$data,'West');
            $live=$this->courierProof->activate($preview['reviewFields']);
        } else {
            $live=$this->runHost($source,'activate',['confirm'=>$preview['digest'],'enrol'=>true]+$data);
        }
        $request=['link'=>$live['id'],'revision'=>$live['revision']];
        $before=$this->runHost($source,'inspect',$request);
        self::assertFalse($before['canPropose']);
        $this->prohibited('events_disabled',fn()=>$this->runHost($source,'propose',['confirm'=>$before['state']['token']]+$request));
        $this->runHost($source,'enable',['confirm'=>$before['digest']]+$request);
        $view=$this->runHost($source,'inspect',$request);
        self::assertDoesNotMatchRegularExpression('/Private|:(98123|1234567)\b/',json_encode($view,JSON_THROW_ON_ERROR));
        $request+=['confirm'=>$view['state']['token']];
        $this->prohibited('not_permitted',fn()=>$this->runHost($data['destination'],'propose',$request));
        $this->prohibited('not_permitted',fn()=>$this->runHost($source,'approve',$request));
        $this->prohibited('not_permitted',fn()=>$this->host->run($source,'other',['operation'=>'inspect']+$request));
        $_ENV['WORKSPACE_EVENTS']='0';
        $this->prohibited('events_disabled',fn()=>$this->runHost($source,'propose',$request));
        $_ENV['WORKSPACE_EVENTS']='1';
        return $request;
    }

    private function guestCount(string $app,string $table): int
    {
        return $this->native->withDatabase($app,static fn(PDO $db)=>(int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn(),true);
    }

    public function testHostReservationFlowAndLostAcknowledgement(): void
    {
        [$party,$hire,,$business,$asset,$component,$reservation]=$this->sourcePair();
        $setup=['business'=>$business,'recipe'=>'C004','destination'=>$hire,'reference'=>"$reservation/$component",'target'=>$asset];
        $req=$this->consent($party,$setup);
        self::assertSame(0,$this->guestCount($hire,'bookings'));
        $this->prohibited('stale_preview',fn()=>$this->runHost($party,'propose',['confirm'=>'wrong']+$req));
        self::assertSame('review',$this->runHost($party,'propose',$req)['status']);
        self::assertSame('review',$this->runHost($party,'propose',$req)['status']);
        $this->prohibited('approval_required',fn()=>$this->runHost($hire,'reserve',$req));
        $this->prohibited('reason_required',fn()=>$this->runHost($hire,'decline',['reason'=>'free text']+$req));
        self::assertSame('rejected',$this->runHost($hire,'decline',['reason'=>'incorrect_mapping']+$req)['status']);
        $this->prohibited('approval_required',fn()=>$this->runHost($hire,'reserve',$req));
        $this->runHost($party,'pause',$req);
        $this->prohibited('stale_revision',fn()=>$this->runHost($hire,'inspect',$req));
        $fresh=$this->consent($party,$setup);
        $this->prohibited('stale_preview',fn()=>$this->runHost($party,'propose',['confirm'=>$req['confirm']]+$fresh));
        $this->runHost($party,'propose',$fresh);
        $receiver=$this->runHost($hire,'inspect',$fresh);
        self::assertSame('3',$receiver['state']['quantity']);
        self::assertSame('2030-10-08',$receiver['state']['lastDay']);
        self::assertSame('accepted',$this->runHost($hire,'approve',$fresh)['status']);
        self::assertSame(0,$this->guestCount($hire,'bookings'));
        $this->prohibited('not_permitted',fn()=>$this->runHost($party,'reserve',$fresh));
        $event=$this->runHost($hire,'reserve',$fresh);
        self::assertSame('delivered',$event['status'],json_encode($event,JSON_THROW_ON_ERROR));
        self::assertSame($event,$this->runHost($hire,'reserve',$fresh));
        self::assertSame(1,$this->guestCount($hire,'bookings'));
        $booking=$this->api($hire,'bookings/'.$event['receipt'])['booking'];
        self::assertSame('reserved',$booking['status']);
        self::assertSame(0,$booking['hire_subtotal_cents']);
        self::assertSame('West',$booking['customer_name']);
        self::assertSame(self::DAY,$booking['start_date']);
        self::assertSame('2030-10-08',$booking['end_date']);
        // Simulate losing only the host transaction after the guest has committed its immutable receipt.
        $this->hostDb->prepare("UPDATE workspace_events SET receipt=NULL,status='accepted' WHERE link_id=?")->execute([$fresh['link']]);
        $this->runHost($hire,'pause',$fresh);
        $after=$this->consent($party,$setup);
        self::assertSame('recover',$this->runHost($hire,'inspect',$after)['state']['hireStatus']);
        self::assertSame($event,$this->runHost($hire,'reserve',$after));
        self::assertSame(1,$this->guestCount($hire,'bookings'));
        $this->native->withDatabase($hire,static function(PDO $db) {
            $db->exec("UPDATE idempotency_keys SET request_hash='mismatch' WHERE actor_user_id='workspace-kit'");
        },true);
        $this->prohibited('receipt_conflict',fn()=>$this->runHost($hire,'reserve',$after));
        self::assertSame(1,$this->guestCount($hire,'bookings'));
        $this->hostDb->prepare("DELETE FROM workspace_grants WHERE link_id=? AND operation='apply'")->execute([$after['link']]);
        $this->prohibited('not_permitted',fn()=>$this->runHost($hire,'reserve',$after));
        $this->runHost($party,'revoke',$after);
        self::assertSame(1,$this->guestCount($hire,'bookings'));
    }

    public function testExpiredApprovalAndPausedRequestCannotDeliver(): void
    {
        [$party,$hire,,$business,$asset,$component,$reservation]=$this->sourcePair();
        $setup=['business'=>$business,'recipe'=>'C004','destination'=>$hire,'reference'=>"$reservation/$component",'target'=>$asset];
        $req=$this->consent($party,$setup);
        $this->runHost($party,'propose',$req);
        $this->runHost($hire,'approve',$req);
        // Simulate elapsed time while keeping a valid host digest. No live installation or host clock is changed.
        $query=$this->hostDb->prepare('SELECT policy_json FROM workspace_links WHERE id=?');
        $query->execute([$req['link']]);
        $expired=json_decode($query->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
        $expired['expiresAt']=time()-1;
        $this->hostDb->prepare('UPDATE workspace_links SET policy_json=?,digest=? WHERE id=?')->execute([
            json_encode($expired,JSON_THROW_ON_ERROR),hash('sha256',MiningContract::canonical($expired)),$req['link']]);
        $this->prohibited('grant_expired',fn()=>$this->runHost($hire,'reserve',$req));
        $this->runHost($party,'pause',$req);
        $this->prohibited('stale_revision',fn()=>$this->runHost($hire,'reserve',$req));
        $fresh=$this->consent($party,$setup);
        $this->prohibited('approval_required',fn()=>$this->runHost($hire,'reserve',$fresh));
        $this->runHost($party,'propose',$fresh);
        $this->runHost($hire,'approve',$fresh);
        $this->native->withDatabase($party,static function(PDO $db) {
            $db->exec("UPDATE reservations SET version=version+1");
        },true);
        $this->prohibited('mapping_changed',fn()=>$this->runHost($hire,'reserve',$fresh));
        self::assertSame(0,$this->guestCount($hire,'bookings'));
    }

    public function testHostHandoffRequiresOnlyTheMappedConsignment(): void
    {
        [$party,,$courier,$business,,,$reservation]=$this->sourcePair();
        $load=$this->api($party,'loads',['van_name'=>'Private truck','load_date'=>self::DAY,
            'load_type'=>'delivery','van_capacity_kg'=>1500,'reservation_ids'=>[$reservation]])['load'];
        $this->api($party,'loads/'.$load['id'].'/pack-order/'.$reservation,[]);
        $run=$this->api($courier,'runs',['run_code'=>'R01','run_date'=>self::DAY,'driver_name'=>'Private driver',
            'vehicle_rego'=>'QA01','service_area'=>'West'])['run']['id'];
        foreach (['unrelated',$load['load_code']] as $index=>$ref) {
            $consignment=$this->api($courier,'consignments',['consignment_code'=>'C0'.$index,'sender_name'=>'Private depot',
                'external_ref_id'=>$ref,'recipient_name'=>'Private venue','pickup_address'=>'Private origin','delivery_address'=>'Private destination',
                'service_area'=>'West','booked_on'=>self::DAY,'parcels'=>[['parcel_barcode'=>'LOCAL00'.$index,'weight_grams'=>2000]]]);
            $stops[]=(string)$this->api($courier,"runs/$run/stops",['consignment_id'=>$consignment['consignment']['id'],
                'stop_type'=>'delivery','eta_window'=>'2030-10-05T09:30:00+10:00'])['stop']['id'];
        }
        $setup=['business'=>$business,'recipe'=>'C005','destination'=>$courier,'reference'=>(string)$load['id'],'target'=>$stops[1]];
        $this->prohibited('invalid_input',fn()=>$this->runHost($party,'choices',['instance'=>$courier,'business'=>$business,'recipe'=>'C005']));
        $this->prohibited('mapping_changed',fn()=>$this->runHost($party,'preview',['target'=>$stops[0],
            'selection'=>['fields'=>['load_ref'],'targetFields'=>['stop_ref','window_at']],'confirmedSite'=>true]+$setup));
        $req=$this->consent($party,$setup);
        $this->runHost($party,'propose',$req);
        $view=$this->runHost($courier,'inspect',$req);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D',$view['state']['loadRef']);
        self::assertSame('2030-10-04T23:30:00.000000Z',$view['state']['eta']['utc']);
        self::assertDoesNotMatchRegularExpression('/Private|piece_count|price|address|C00/',json_encode($view,JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('eta',$this->runHost($party,'inspect',$req)['state']);
        $this->prohibited('not_permitted',fn()=>$this->runHost($courier,'reserve',$req));
        self::assertSame('reviewed',$this->runHost($courier,'approve',$req)['status']);
        $this->courierProof?->verify(['id'=>$req['link']],fn()=>$this->runHost($courier,'inspect',$req));
        self::assertSame(2,$this->guestCount($courier,'stops'));
        $query=$this->hostDb->prepare('SELECT payload_json FROM workspace_events WHERE link_id=?');
        $query->execute([$req['link']]);
        $payload=json_decode($query->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
        self::assertSame(['load_ref'=>$view['state']['loadRef']],$payload['fields']);
        $this->hostDb->prepare("DELETE FROM workspace_grants WHERE link_id=? AND operation='handoff'")->execute([$req['link']]);
        $this->prohibited('not_permitted',fn()=>$this->runHost($courier,'inspect',$req));
    }
}
