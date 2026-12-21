<?php
declare(strict_types=1);
namespace FormLogic\Tests\Unit;

use FormLogic\Database\WorkspaceSchema;
use FormLogic\Services\Suites\SuiteRoutes;
use FormLogic\Services\Workspace\{ExtensionReview,FieldContract,PolicyFailure,ReviewJournal};
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Synthetic, resolved facts only. No installed reader or production qualification implied. */
final class SuiteExtensionTest extends TestCase
{
    public static function extensions(): iterable
    {
        for ($i=1;$i<=31;$i++) {
            $id=sprintf('X%03d',$i);
            yield $id=>[$id];
        }
    }

    private function fails(callable $work, string $code): void
    {
        try { $work(); self::fail("Expected $code"); }
        catch (PolicyFailure $e) { self::assertSame($code,$e->getMessage()); }
    }

    private function proof(string $id,array $values): array
    {
        // First value is changed at review time to test the specific denial.
        return match ($id) {
            'X001'=>['approvedSite'=>$values['site_ref']],
            'X002'=>['collected'=>false,'pickup'=>true,'ready'=>true],
            'X003'=>['verifiedCupCount'=>3],
            'X004'=>['remaining'=>4],
            'X005'=>['approvedServings'=>3],
            'X006'=>['cancelled'=>false,'ready'=>true,'pickup'=>true],
            'X007'=>['setOnThisVehicle'=>$values['tyre_set_ref']],
            'X008'=>['currentQuoteRevision'=>3,'issuedQuote'=>$values['quote_ref']],
            'X009'=>['existingAgreement'=>false,'approvedRound'=>$values['round_ref']],
            'X010'=>['conflictingAllocation'=>false,'availabilityUntil'=>time()+360],
            'X011'=>['committeeDecision'=>false,'approvedStrataRequest'=>$values['request_ref']],
            'X012'=>['checkoutWindow'=>$values['turnover_at'],'verifiedSets'=>3],
            'X013'=>['charge'=>false,'hold'=>false,'saleVersion'=>3],
            'X014'=>['jobUnit'=>'each','available'=>4],
            'X015'=>['machineConflict'=>false,'availabilityUntil'=>time()+360],
            'X016'=>['custodianApproved'=>true,'custodianPermissionUntil'=>time()+360],
            'X017'=>['approvedZone'=>$values['zone_ref']],
            'X018'=>['roomConflict'=>false,'slotDurationVerified'=>true],
            'X019'=>['chairOverlap'=>false,'approvedChair'=>$values['chair_ref']],
            'X020'=>['enrolment'=>false,'remaining'=>4],
            'X021'=>['shortfallVisible'=>true,'returnsReconciled'=>true],
            'X022'=>['publishedStart'=>$values['start_at'],'publishedEnd'=>$values['end_at']],
            'X023'=>['recurrenceConflict'=>false,'matchedHall'=>$values['hall_ref']],
            'X024'=>['wipe'=>false,'assignment'=>false,'matchedDevice'=>$values['asset_ref']],
            'X025','X026'=>['entityCurrency'=>$values['currency'],'selectedEntity'=>$values['entity_ref'],
                'openPeriod'=>$values['period_ref'],'posting'=>false,'filing'=>false],
            'X027'=>['revoked'=>false,'approvedStart'=>true,'approvedDate'=>$values['start_date']],
            'X028'=>['certification'=>false,'approvedRole'=>$values['role_ref'],'approvedCourse'=>$values['course_ref']],
            'X029'=>['refund'=>false,'coverageDecision'=>false,'matchedProduct'=>$values['product_ref']],
            'X030'=>['slotUntil'=>time()+120,'supportedCapability'=>true,'callerAgreement'=>true,
                'missedCall'=>false,'agreementAt'=>$values['confirmed_at']],
            'X031'=>['cost'=>false,'payment'=>false,'matchedJob'=>$values['job_ref'],'jobCurrency'=>$values['currency']],
        };
    }

    #[DataProvider('extensions')]
    public function testReviewBoundaries(string $id): void
    {
        $db=new PDO('sqlite::memory:');
        WorkspaceSchema::ensure($db);
        $spec=ExtensionReview::specification($id);
        $route=ExtensionReview::contract($id);
        $purpose='manual-review/'.$id;
        $values=$aliases=[];
        foreach ($route['field_types'] as $key=>$type) {
            $stamp=in_array($key,['available_to','end_at','window_end'],true)?'12:00':'09:00';
            $values[$key]=match($type['type']) {
                'code'=>$type['values'][0],
                'instant'=>['value'=>"2090-10-10T{$stamp}:00Z",'zone'=>'UTC'],
                'date'=>'2090-10-10',
                'integer'=>3,
                'alias'=>hash('sha256','synthetic/'.$key),
            };
            if ($type['type']==='alias') $aliases[$key]=['active'=>true,'value'=>$values[$key],'purpose'=>$purpose,
                'expires_at'=>time()+7200,'source_install'=>'left','destination_install'=>'right','source_site'=>'A','source_business'=>'B'];
        }
        $proof=$this->proof($id,FieldContract::project($route,$route['fields'],$values)['source']);
        $context=['link'=>'link','purpose'=>$purpose,'grant_purpose'=>$purpose,'source_install'=>'left','destination_install'=>'right',
            'source_business'=>'B','destination_business'=>'B','source_site'=>'A','destination_site'=>'A',
            'read'=>true,'write'=>true,'active'=>true,'owners_approved'=>true,'grants_current'=>true,'versions_current'=>true,
            'mapping_verified'=>true,'authority_verified'=>true,'source_current'=>true,'approved_version'=>true,'period_open'=>true,
            'duplicates_checked'=>true,'purpose_justified'=>true,'fields_previewed'=>true,'restricted_audit'=>true,
            'release_confirmed'=>true,'aggregates_safe'=>true,'originator'=>'sender','release_actor'=>'sender','reviewer'=>'receiver',
            'finance_reviewer'=>'receiver','manual_finance_approval'=>true,'permitted_fields'=>$spec['fields'],'expires_at'=>time()+300,
            'alias_bindings'=>$aliases,'currency'=>$values['currency']??null,'proof'=>$proof,'requested_record'=>'one','requested_version'=>3,
            'record'=>'one','effect'=>'review/'.$id,'version'=>3,'committed_at'=>time()-10,'grant_revision'=>1,'replicated'=>false];
        foreach ($spec['evidence'] as $side=>$e) {
            $context[$side.'_pack']=$spec[$side];
            foreach (['version','archive','schema'] as $key) $context[$side.'_'.$key]=$e[$key];
        }
        $journal=new ReviewJournal($db);
        $run=static function(string $operation,array $override=[],?string $digest=null,array $fieldChanges=[]) use($id,$journal,$route,$context,$values) {
            $c=$override+$context+['actor'=>$operation==='propose'?'sender':'receiver','grants'=>[$operation,...$route['policies']]];
            return $journal->run($id,$operation,fn()=>[$route,$c,fn()=>[$fieldChanges+$values,[]]],$digest);
        };
        self::assertFalse(SuiteRoutes::capability($id,...array_values($spec['versions']))['ready']);
        $event=$run('propose');
        self::assertSame('pending',$event['status']);
        self::assertSame($event,$run('propose'));
        $view=$run('review');
        $digest=$view['digest'];
        self::assertSame($spec['fields'],array_keys($view['fields']));
        $key=array_key_first($proof);
        $proof[$key]=is_bool($proof[$key])?!$proof[$key]:(is_int($proof[$key])?0:'mismatch');
        $this->fails(fn()=>$run('accept',['proof'=>$proof],$digest),'review_prerequisite_changed');
        $this->fails(fn()=>$run('review',['destination_site'=>'other']),'cross_site');
        $this->fails(fn()=>$run('review',['expires_at'=>time()-1]),'reference_required');
        $this->fails(fn()=>$run('review',['source_archive'=>'other']),'endpoint_changed');
        $this->fails(fn()=>$run('review',[],null,['patient_name'=>'hidden']),'invalid_payload');
        $this->fails(fn()=>$run('review',['alias_bindings'=>[]]),'not_permitted');
        if ($id==='X003') $this->fails(fn()=>$run('review',[],null,['cup_count'=>1.5]),'invalid_field');
        if ($id==='X005') $this->fails(fn()=>$run('review',[],null,['due_at'=>['value'=>'2020-10-10T12:00:00Z','zone'=>'UTC']]),'review_prerequisite_changed');
        if ($id==='X030') $this->fails(fn()=>$run('review',['proof'=>['missedCall'=>true]+$context['proof']]),'review_prerequisite_changed');
        if ($id==='X025'||$id==='X026') $this->fails(fn()=>$run('review',[],null,['currency'=>$id==='X025'?'USD':'AUD']),'invalid_field');
        self::assertSame('accepted',$run('accept',[],$digest)['status']);
        $this->fails(fn()=>$run('apply',[],$digest),'review_only');
        self::assertSame(1,$db->query('SELECT COUNT(*) FROM workspace_events')->fetchColumn());
        self::assertSame(0,$db->query('SELECT COUNT(*) FROM workspace_grants')->fetchColumn());
    }
}
