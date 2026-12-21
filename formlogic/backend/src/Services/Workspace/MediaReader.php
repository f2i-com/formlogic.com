<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** Local proposal previews only. Both guests and all host bindings must be reviewed separately. */
final class MediaReader extends ReviewedReader
{
    use MediaQueries;
    use MediaPicker;

    private const PAIRS=[
        'C214'=>['FL-163','FL-194','Restricted','private'],
        'C241'=>['FL-190','FL-204','Propose','private'],
        'C243'=>['FL-192','FL-198','Propose','standard'],
        'C244'=>['FL-193','FL-194','Propose','standard'],
        'C247'=>['FL-196','FL-002','Propose','standard'],
        'C248'=>['FL-197','FL-001','Propose','standard'],
        'C252'=>['FL-201','FL-091','Propose','ledger'],
        'C253'=>['FL-202','FL-201','Restricted','private'],
        'C254'=>['FL-203','FL-207','Propose','standard'],
        'C255'=>['FL-204','FL-210','Propose','private'],
        'C256'=>['FL-205','FL-213','Propose','standard'],
        'C257'=>['FL-205','FL-203','Propose','standard'],
        'C258'=>['FL-206','FL-088','Propose','standard'],
        'C260'=>['FL-208','FL-201','Restricted','private'],
        'C261'=>['FL-209','FL-201','Propose','standard'],
        'C262'=>['FL-210','FL-204','Restricted','private'],
        'C344'=>['FL-072','FL-201','Propose','standard'],
        'C418'=>['FL-193','FL-201','Propose','standard'],
        'C419'=>['FL-195','FL-194','Restricted','private'],
        'C421'=>['FL-197','FL-201','Propose','standard'],
        'C424'=>['FL-202','FL-203','Propose','private'],
        'C428'=>['FL-207','FL-210','Propose','standard'],
        'C429'=>['FL-208','FL-223','Restricted','private'],
    ];
    public const OMIT=[
        'C214'=>['stage_ref'],'C344'=>['quantity','unit'],'C421'=>['quantity','unit'],
        'C424'=>['due_at'],'C428'=>['duration_min'],
    ];
    private const BLOCKED=[
        'C253'=>'print_licence_required','C260'=>'edition_authority_required','C418'=>'artwork_release_required',
    ];

    public function read(string $id,string $operation,array $c,array $selected): array
    {
        PolicyFailure::check(isset(self::PAIRS[$id]) && in_array($operation,['propose','review'],true),'operation_not_permitted');
        $entry=$this->verifyContext($id,$operation,$c,$selected,self::OMIT[$id]??[]);
        [$source,$destination,$mode,$policy]=self::PAIRS[$id];
        PolicyFailure::check([$entry['source'],$entry['destination'],$entry['mode'],$entry['policies']]===[$source,$destination,$mode,[$policy]]);
        PolicyFailure::check(($c['single_site']??false)===true && ($c['actor']===($operation==='propose'?$c['release_actor']??null:$c['reviewer']??null))
            && ($c['release_actor']??null)!==($c['reviewer']??null) && is_string($c['reference_key']??null)
            && strlen($c['reference_key'])>=32);
        if (isset(self::BLOCKED[$id])) throw new PolicyFailure(self::BLOCKED[$id],409);
        $b=$c['binding']??null;
        PolicyFailure::check(is_array($b) && ($b['approved']??false)===true && is_int($b['revision']??null) && $b['revision']>0
            && is_string($b['target']??null) && $b['target']!=='' && is_int($b['target_version']??null) && $b['target_version']>0
            && is_int($b['expires_at']??null) && $b['expires_at']>time(),'missing_mapping',409);
        foreach (['route','source_install','destination_install','source_business','source_site','record','version',
            'release_actor','reviewer','purpose','expires_at','zone'] as $key) {
            PolicyFailure::check(isset($c[$key]) && ($b[$key]??null)===$c[$key],'stale_mapping',409);
        }
        $target=$this->snapshot($c['destination_install'],static fn($db)=>self::receiver($db,$id,$b));
        PolicyFailure::check($target['version']===$b['target_version'],'stale_mapping',409);
        $sourceRow=$this->snapshot($c['source_install'],static fn($db)=>self::source($db,$id,$b));
        PolicyFailure::check($sourceRow['version']===$c['version'] && (!isset($sourceRow['related_version'])
            || $sourceRow['related_version']===($b['related_version']??null)),'stale_record',409);
        $result=self::projection($entry,$operation,$c,$selected,$b,$sourceRow,$target);
        if ($operation==='review' || array_key_exists('expected_digest',$c)) {
            PolicyFailure::check(($c['expected_digest']??null)===$result['digest'],'stale_preview',409);
        }
        return $result;
    }

    private static function projection(array $entry,string $operation,array $c,array $selected,array $b,array $sourceRow,array $target): array
    {
        $id=$entry['id'];
        $policy=$entry['policies'][0];
        $row=self::derive($id,$sourceRow,$target,$c,$b);
        $scope=[$id,$c['source_business'],$c['source_site'],$c['source_install'],$c['destination_install'],
            $c['purpose'],$b['revision'],$b['record'],$b['target']];
        $token=static fn(string $field,string $value)=>hash_hmac('sha256',MiningContract::canonical([$scope,$field,$value]),$c['reference_key']);
        $spec=$fields=$local=[];
        foreach ($selected as $key) {
            if (isset($target[$key])) {
                $mapping=self::mapping($c,$key);
                PolicyFailure::check($mapping['value']===$target[$key] && $mapping['revision']===$target['version'],'stale_mapping',409);
                $spec[$key]=['origin'=>'local']+(str_ends_with($key,'_ref')?['class'=>'document']:['class'=>'service','values'=>[$mapping['value']]]);
                $local[$key]=$mapping;
                continue;
            }
            PolicyFailure::check(isset($row[$key]),'missing_field',409);
            $value=$row[$key];
            if (str_ends_with($key,'_ref')) {
                PolicyFailure::check(is_string($value) && $value!=='','missing_mapping',409);
                if ($policy==='private') {
                    $spec[$key]=['origin'=>'source','class'=>'alias','as_alias'=>true];
                    $fields[$key]=self::alias($c,$key,$value);
                } else {
                    $spec[$key]=['origin'=>'source','class'=>'document'];
                    $fields[$key]=$token($key,$value);
                }
                continue;
            }
            $spec[$key]=['origin'=>'source']+match($key) {
                'start_at','end_at','air_at','released_at','due_at','doors_at'=>['class'=>'instant'],
                'duration_min'=>['class'=>'duration','min'=>1,'max'=>1440],
                'due_date'=>['class'=>'date'],
                'quantity','width_qty','height_qty'=>['class'=>'quantity','scale'=>0,'unit'=>$row['unit']],
                'unit'=>['class'=>'unit','values'=>[$row['unit']]],
                default=>throw new PolicyFailure('unknown_field',422),
            };
            $fields[$key]=$value;
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$spec,$selected,
            $id==='C244'?[['doors_at','start_at']]:[]);
        $view=RoutePolicy::project($contract,$operation,$c,$selected,$fields,$local);
        $digest=$token('projection',MiningContract::canonical([$sourceRow,$target,$b,$view]));
        return ['route'=>$id,'fields'=>$view['source'],'digest'=>$digest,'command'=>null];
    }

    private static function hm(int $minutes): string
    {
        PolicyFailure::check($minutes>=0 && $minutes<1440,'invalid_window',409);
        return sprintf('%02d:%02d',intdiv($minutes,60),$minutes%60);
    }

    private static function derive(string $id,array $f,array $to,array $c,array $b): array
    {
        if (isset($to['opening_date'])) {
            PolicyFailure::check($to['opening_date']<=$f['day'] && $to['closing_date']>=$f['day'],'outside_production',409);
        }
        if (isset($f['start_min'])) {
            foreach (['start','end'] as $edge) {
                $expected=self::hm($f[$edge.'_min']);
                PolicyFailure::check(($f[$edge.'_time']??$expected)===$expected,'invalid_window',409);
                $f[$edge.'_time']=$expected;
            }
        }
        if (isset($f['day'])) {
            $start=self::clock($f['day'],$f['start_time'],$c);
            if ($id==='C241') {
                $end=self::clock($f['day'],$f['end_time'],$c);
                PolicyFailure::check($to['show_code']===$f['show_code'] && is_int($f['duration_min'])
                    && $end->getTimestamp()-$start->getTimestamp()===$f['duration_min']*60,'slot_changed',409);
                $f['air_at']=self::instant($start);
            } else {
                $f['start_at']=self::instant($start);
                if (isset($f['doors_time'])) $f['doors_at']=self::instant(self::clock($f['day'],$f['doors_time'],$c));
                if (isset($f['end_time'])) $f['end_at']=self::instant(self::clock($f['day'],$f['end_time'],$c));
            }
        }
        if (isset($f['deadline'])) {
            // A date-only record needs a time explicitly approved for this record, version and zone.
            PolicyFailure::check(($b['approved_date']??null)===$f['deadline'] && is_string($b['approved_clock']??null)
                && is_string($b['clock_decision']??null) && $b['clock_decision']!=='','calendar_required',409);
            $f['due_at']=self::instant(self::clock($f['deadline'],$b['approved_clock'],$c));
        }
        if ($id==='C247') PolicyFailure::check($to['code']===$f['prop_code'],'stale_mapping',409);
        if ($id==='C248') PolicyFailure::check($to['sku']===$f['item_code'] && $to['quantity_unit']===$f['unit_label'],'stale_mapping',409);
        if ($id==='C252') {
            PolicyFailure::check($to['unit_label']===$f['unit'] && $f['unit']===$c['unit'] && is_int($f['quantity']),'unit_mismatch',409);
            $f['quantity']=(string)$f['quantity'];
        }
        if ($id==='C255') {
            PolicyFailure::check(is_int($f['duration_secs']) && $f['duration_secs']%60===0,'fractional_duration',409);
            $f['duration_min']=intdiv($f['duration_secs'],60);
        }
        if ($id==='C256') PolicyFailure::check($f['deadline']===$to['content_due_date'],'stale_mapping',409);
        if ($id==='C257') PolicyFailure::check($f['due_date']>=$to['start_date'] && $f['due_date']<=$to['delivery_due_date'],'stale_mapping',409);
        if ($id==='C258') {
            PolicyFailure::check(is_int($f['width_qty']) && is_int($f['height_qty']) && ($b['unit']??null)==='mm','unit_mismatch',409);
            $f['width_qty']=(string)$f['width_qty'];
            $f['height_qty']=(string)$f['height_qty'];
            $f['unit']='mm';
        }
        if ($id==='C261' || $id==='C421') {
            PolicyFailure::check($f['width_mm']===$to['width_mm'] && $f['height_mm']===$to['height_mm']
                && $f['width_mm']>0 && $f['height_mm']>0,'stale_mapping',409);
        }
        if ($id==='C262') {
            PolicyFailure::check($f['deliverable_type']===($b['deliverable_type']??null),'mix_changed',409);
            $f['released_at']=['value'=>$f['dispatched_at'],'zone'=>'UTC'];
        }
        if ($id==='C429') PolicyFailure::check(preg_match('/^[a-f0-9]{64}$/Di',$f['file_sha256'])===1,'invalid_revision',409);
        return $f;
    }
}
