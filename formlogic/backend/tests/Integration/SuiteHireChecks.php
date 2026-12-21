<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\AppUserService;
use FormLogic\Services\Workspace\{HireInbox,WorkspaceService};
use FormLogic\Tests\Suites\SuiteConsentFixture;

trait SuiteHireChecks
{
    private function hireInbox(string $id,string $a,string $b): void
    {
        if (!SuiteConsentFixture::requested()) return;
        $old=$_ENV;
        try {
            foreach (['SUITES_REVIEW_INBOX','SUITES_DELIVERY','WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) $_ENV[$flag]='1';
            $_ENV['WORKSPACE_CONNECTION_EPOCH']=bin2hex(random_bytes(20));
            $repair=$id==='C002';
            $this->seed($a,"UPDATE settings SET setup_completed=1,depot_name='Site A'");
            if ($repair) {
                $this->seed($b,"UPDATE settings SET setup_completed=1,plant_name='Site A'");
                $this->seed($b,"INSERT INTO machines(id,asset_code,name,serial_number,status,created_at,updated_at)
                    VALUES('m1','A','PRIVATE','0001','active','t','t'),('m2','B','PRIVATE','001','active','t','t')");
            } else {
                $this->api($b,'/api/setup',['depot_name'=>'Site A','service_areas'=>['West'],
                    'delivery_outcomes'=>['Delivered','Missing'],'currency'=>'AUD','version'=>1]);
                $run=$this->api($b,'/api/runs',['run_code'=>'R01','run_date'=>'2026-09-01','driver_name'=>'PRIVATE',
                    'vehicle_rego'=>'QA01','service_area'=>'West'])['run']['id'];
                foreach (['unrelated','H1'] as $i=>$code) {
                    $consignment=$this->api($b,'/api/consignments',['consignment_code'=>'C'.$i,'sender_name'=>'PRIVATE',
                        'external_ref_id'=>$code,'recipient_name'=>'PRIVATE','pickup_address'=>'PRIVATE','delivery_address'=>'PRIVATE',
                        'service_area'=>'West','booked_on'=>'2026-09-01','parcels'=>[['parcel_barcode'=>'LOCAL00'.$i,'weight_grams'=>2000]]]);
                    $this->api($b,"/api/runs/$run/stops",['consignment_id'=>$consignment['consignment']['id'],
                        'stop_type'=>'delivery','eta_window'=>'2026-09-01T09:30:00+10:00']);
                }
            }
            $host=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
            $call=fn($app,$op,$in=[])=>$host->run($app,$this->user,['operation'=>$op]+$in);
            $recipe=$call($a,'overview')['recipes'][$id];
            $base=['recipe'=>$id,'business'=>$call($a,'business',['label'=>'Hire tests'])['id'],'destination'=>$b,
                'confirmedSite'=>true,'zone'=>'Australia/Sydney',HireInbox::CONSENT[$id]=>true,'expiresAt'=>time()+300,
                'selection'=>array_intersect_key($recipe,array_flip(['fields','targetFields']))];
            foreach (['reference'=>$a,'target'=>$b] as $key=>$app) {
                $rows=$call($a,'choices',['instance'=>$app]+$base)['rows'];
                self::assertCount(1,$rows);
                self::assertArrayNotHasKey('serial',$rows[0]);
                $base[$key]=$rows[0]['id'];
            }
            $this->denied('suite_review_required',fn()=>$call($a,'preview',$base));
            $proof=new SuiteConsentFixture($this->mysql,$this->native,$this->pack,$this->user,$this->tmp,$a,$base);
            $link=$proof->activate(static function(array $facts) use($repair) {
                self::assertSame($repair?['asset_ref','fault_code','inspected_at']:['booking_ref','asset_ref'],array_keys($facts));
                if ($repair) self::assertSame('damaged',$facts['fault_code']);
                self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D',$facts['asset_ref']);
                self::assertStringNotContainsString('PRIVATE',json_encode($facts));
            });
            $q=['link'=>$link['id'],'revision'=>$link['revision']];
            $send=$q+['confirm'=>$link['digest']];
            $call($a,'enable',$send);
            for ($i=0;$i<2;$i++) self::assertSame('review',$call($a,'propose',$send)['status']);
            $review=$call($b,'inspect',$q)['state'];
            self::assertCount(1,$review['references']);
            $accept=$q+['confirm'=>$review['decisionToken']];
            for ($i=0;$i<2;$i++) self::assertSame('reviewed',$call($b,'acknowledge',$accept)['status']);
            self::assertSame('reviewed',$call($a,'inspect',$q)['state']['requestStatus']);
            self::assertSame($repair?0:2,$this->countRows($b,$repair?'orders':'consignments'));
            $proof->verify($link,fn()=>$call($a,'inspect',$q));
            $this->seed($b,$repair?"UPDATE machines SET serial_number='changed'":"UPDATE stops SET version=version+1");
            $this->denied('mapping_changed',fn()=>$call($a,'inspect',$q));
        } finally { $_ENV=$old; }
    }
}
