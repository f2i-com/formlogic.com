<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use DateTimeImmutable;
use PDO;

/** Installation-bound, recipient-only projections. The authenticated host owns the binding and calendar. */
final class ScopedLookupReader extends ReviewedReader
{
    use StockLookup;

    private const PAIRS=[
        'C091'=>['FL-056','FL-060',['private','read-only']],
        'C121'=>['FL-080','FL-192',['read-only']],
        'C167'=>['FL-116','FL-117',['read-only']],
        'C180'=>['FL-129','FL-101',['read-only']],
        'C305'=>['FL-002','FL-188',['read-only']],
        'C315'=>['FL-022','FL-229',['read-only']],
        'C345'=>['FL-073','FL-098',['ledger','read-only']],
        'C358'=>['FL-094','FL-098',['ledger','read-only']],
        'C363'=>['FL-101','FL-098',['ledger','read-only']],
        'C370'=>['FL-111','FL-118',['private','read-only']],
        'C386'=>['FL-142','FL-243',['private','ledger','read-only']],
        'C401'=>['FL-164','FL-169',['private','read-only']],
        'C413'=>['FL-184','FL-185',['read-only']],
        'C442'=>['FL-232','FL-164',['private','workforce','read-only']],
    ];
    private const OMIT=['C121'=>['open_at'],'C386'=>['model_code','serial_no']];

    public function read(string $id,string $operation,array $context,array $selected): array
    {
        PolicyFailure::check(isset(self::PAIRS[$id]) && $operation==='lookup','operation_not_permitted');
        $entry=$this->verifyContext($id,$operation,$context,$selected,self::OMIT[$id]??[]);
        PolicyFailure::check($entry['mode']==='Lookup' && [$entry['source'],$entry['destination'],$entry['policies']]===self::PAIRS[$id]);
        PolicyFailure::check(($context['requesting_install']??null)===$context['destination_install']
            && ($context['single_site']??false)===true && is_string($context['reference_key']??null)
            && strlen($context['reference_key'])>=32,'receiver_required');
        // FL-232 exposes role_title, not a published role/skill eligibility result.
        // A workforce grant cannot release an alias-only schema.
        PolicyFailure::check($id!=='C442','workforce_scope_required');
        $binding=$context['binding']??null;
        PolicyFailure::check(is_array($binding) && ($binding['approved']??false)===true
            && is_int($binding['revision']??null) && $binding['revision']>0
            && is_int($binding['target_version']??null) && $binding['target_version']>0
            && is_string($binding['target']??null) && $binding['target']!=='','missing_mapping',409);
        foreach (['route','source_install','destination_install','source_site','source_business','record','version'] as $key) {
            PolicyFailure::check(($binding[$key]??null)===$context[$key],'stale_mapping',409);
        }
        $private=in_array('private',$entry['policies'],true);
        if ($private) {
            foreach (['reviewer','purpose','release_actor','expires_at'] as $key) {
                PolicyFailure::check(($binding[$key]??null)===$context[$key],'scope_changed',409);
            }
        }
        $asOf=$context['as_of']??null;
        PolicyFailure::check(is_string($asOf) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D',$asOf,$m)===1
            && checkdate((int)$m[2],(int)$m[3],(int)$m[1]),'invalid_date',422);
        $to=$this->snapshot($context['destination_install'],static fn(PDO $db)=>self::receiver($db,$id,$binding,$asOf));
        PolicyFailure::check($to['version']===$binding['target_version'],'stale_mapping',409);
        $from=$this->snapshot($context['source_install'],static fn(PDO $db)=>self::facts($db,$id,$binding,$to,$asOf));
        PolicyFailure::check($from['version']===$context['version'],'stale_record',409);
        [$refs,$fields,$local]=self::values($id,$from,$to,$context,$binding);
        $spec=[];
        $localFields=[];
        $scope=[$id,$context['source_business'],$context['source_site'],$context['source_install'],
            $context['destination_install'],$binding['revision'],$binding['record'],$binding['target']];
        $token=static fn(string $field,string $value)=>hash_hmac('sha256',
            MiningContract::canonical([$scope,$field,$value]),$context['reference_key']);
        foreach ($selected as $name) {
            if (isset($refs[$name])) {
                $subject=(string)$refs[$name];
                PolicyFailure::check($subject!=='','missing_mapping',409);
                if ($private) {
                    $spec[$name]=['class'=>'alias','origin'=>'source','as_alias'=>true];
                    $fields[$name]=self::alias($context,$name,$subject);
                } else {
                    $spec[$name]=['class'=>'document','origin'=>'source'];
                    $fields[$name]=$token($name,$subject);
                }
            } elseif (isset($local[$name])) {
                $spec[$name]=['class'=>'document','origin'=>'local'];
                $localFields[$name]=self::mapping($context,$name);
                PolicyFailure::check($localFields[$name]['value']===$local[$name]
                    && $localFields[$name]['revision']===$to['local_version'],'stale_mapping',409);
            } else {
                $spec[$name]=['origin'=>'source']+match($name) {
                    'open_at','closing_at'=>['class'=>'instant'],
                    'start_at','end_at'=>['class'=>'window'],
                    'planting_date'=>['class'=>'date'],
                    'unit'=>['class'=>'unit','values'=>[$fields['unit']]],
                    'quantity','weight_qty'=>['class'=>'quantity','scale'=>$id==='C358'?3:0,'unit'=>$fields['unit']],
                    default=>throw new PolicyFailure('unknown_field',422),
                };
            }
        }
        $definition=FieldContract::fromDesign($entry,RouteCatalogue::types(),$spec,$selected,
            isset($fields['start_at'])?[['start_at','end_at']]:[]);
        $view=RoutePolicy::project($definition,'lookup',$context,$selected,$fields,$localFields);
        $digest=$token('projection',MiningContract::canonical([$from,$to,$binding,$context['approved_calendar']??null,$view]));
        if (array_key_exists('expected_digest',$context)) {
            PolicyFailure::check($context['expected_digest']===$digest,'stale_preview',409);
        }
        // Local identifiers never travel back to the other installation.
        return ['route'=>$id,'fields'=>$view['source'],'digest'=>$digest,'command'=>null];
    }

    private static function receiver(PDO $db,string $id,array $b,string $date): array
    {
        $target=$b['target'];
        return match($id) {
            'C091'=>self::one($db,"SELECT id,version,version local_version,external_campaign_ref,install_date,pickup_date
                FROM properties WHERE id=? AND is_demo=0 AND status IN ('reserved','installed')",[$target]),
            'C121'=>self::one($db,"SELECT p.id,p.version,p.version local_version,p.zone_code FROM pitches p JOIN events e ON e.id=p.event_id
                WHERE p.id=? AND p.status='active' AND p.is_demo=0 AND e.is_demo=0 AND e.status IN ('open','allocated')
                AND e.bump_in_date<=? AND e.bump_out_date>=?",[$target,$date,$date]),
            'C167'=>self::one($db,"SELECT e.version,e.work_order_ref,e.start_at,e.end_at FROM events e JOIN assets a ON a.id=e.asset_id
                WHERE e.id=? AND e.status IN ('open','verified') AND e.end_at<>'' AND e.work_order_ref<>''
                AND a.status='active' AND e.is_demo=0 AND a.is_demo=0",[$target]),
            'C180'=>self::one($db,"SELECT f.version,v.variety_code FROM forecasts f JOIN batches b ON b.id=f.batch_id
                JOIN varieties v ON v.id=b.variety_id AND v.id=f.variety_id WHERE f.id=? AND f.status='scheduled'
                AND b.stage NOT IN ('cancelled','depleted') AND v.status='active'
                AND f.is_demo=0 AND b.is_demo=0 AND v.is_demo=0",[$target]),
            'C305'=>self::one($db,"SELECT s.version,p.id space,p.version local_version,s.session_date,s.start_time,s.end_time
                FROM sessions s JOIN spaces p ON p.id=s.space_id JOIN groups g ON g.id=s.group_id WHERE s.id=?
                AND s.status='scheduled' AND p.status='active' AND g.status='active' AND p.is_demo=0 AND s.is_demo=0 AND g.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM closures c WHERE c.space_id=p.id AND c.closure_date=s.session_date AND c.status='active'
                    AND c.is_demo=0 AND c.start_min<s.end_min AND c.end_min>s.start_min)",[$target]),
            'C315'=>self::one($db,"SELECT a.version,a.checksum_label FROM attachments a
                JOIN requirements r ON r.id=a.requirement_id AND r.tender_id=a.tender_id
                JOIN tenders t ON t.id=r.tender_id WHERE a.id=? AND a.approval_status='approved' AND a.approved_at<>''
                AND r.approved_attachment_id=a.id AND r.status='approved' AND t.status IN ('in_progress','in_review','ready_to_submit')
                AND coalesce(a.superseded_at,'')='' AND (coalesce(a.expiry_date,'')='' OR a.expiry_date>=?)
                AND a.is_internal=0 AND r.is_internal=0 AND a.is_demo=0 AND t.is_demo=0 AND r.is_demo=0",[$target,$date]),
            'C345','C358','C363'=>self::warehouse($db,$target),
            'C370'=>self::one($db,"SELECT version,start_date,end_date FROM swings WHERE id=?
                AND status IN ('planned','active') AND is_demo=0",[$target]),
            'C386'=>self::one($db,"SELECT a.version,a.asset_code,a.serial_number,a.unit FROM assets a
                JOIN locations l ON l.id=a.location_id WHERE a.id=? AND a.status='active' AND l.status='active'
                AND a.quantity=1 AND a.serial_number<>'' AND l.site_name=? COLLATE BINARY
                AND a.is_internal=0 AND l.is_internal=0 AND a.is_demo=0 AND l.is_demo=0",[$target,$b['source_site']]),
            'C401'=>self::one($db,"SELECT version,course_code FROM courses WHERE id=? AND status='open' AND is_demo=0",[$target]),
            'C413'=>self::one($db,"SELECT a.version,m.meeting_date FROM agenda_items a JOIN meetings m ON m.id=a.meeting_id
                JOIN committees c ON c.id=m.committee_id AND c.id=a.committee_id WHERE a.id=? AND a.status='scheduled'
                AND m.status='draft' AND c.status='active' AND a.is_demo=0 AND m.is_demo=0 AND c.is_demo=0",[$target]),
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function facts(PDO $db,string $id,array $b,array $to,string $date): array
    {
        $ref=$b['record'];
        return match($id) {
            'C091'=>self::one($db,"SELECT l.version,i.inspection_date,i.start_time,i.version inspection_version
                FROM listings l JOIN inspections i ON i.listing_id=l.id WHERE l.id=? AND i.id=? AND l.status='active'
                AND l.listing_code=? COLLATE BINARY AND i.status='scheduled' AND l.is_demo=0 AND i.is_demo=0
                AND i.inspection_date>=? AND i.inspection_date BETWEEN ? AND ?",
                [$ref,$b['related']??null,$to['external_campaign_ref'],$date,$to['install_date'],$to['pickup_date']]),
            'C121'=>self::one($db,"SELECT version FROM stations WHERE id=? AND status='active' AND is_demo=0
                AND station_type='return_kiosk' AND zone_location<>'' AND zone_location=? COLLATE BINARY",[$ref,$to['zone_code']]),
            'C167'=>self::one($db,"SELECT w.version,w.primary_section_id,w.planned_date FROM work_orders w
                JOIN sections s ON s.id=w.primary_section_id AND s.road_id=w.road_id JOIN roads r ON r.id=w.road_id
                WHERE w.id=? AND w.wo_code=? COLLATE BINARY AND w.status IN ('scheduled','in_progress')
                AND s.status='active' AND r.status='active' AND w.is_demo=0 AND s.is_demo=0 AND r.is_demo=0",[$ref,$to['work_order_ref']]),
            'C180'=>self::one($db,"SELECT c.version,p.species_id,p.planting_date,p.stem_count FROM plantings p
                JOIN cohorts c ON c.id=p.cohort_id AND c.plot_id=p.plot_id AND c.species_id=p.species_id
                JOIN plots l ON l.id=p.plot_id JOIN species s ON s.id=p.species_id WHERE p.id=?
                AND p.planting_type='original' AND p.status='recorded' AND p.stem_count>0 AND p.planting_date=c.planted_date
                AND p.stem_count=c.original_planted_count AND s.species_code=? COLLATE BINARY
                AND c.status='active' AND l.status='active' AND s.status='active' AND p.is_demo=0 AND c.is_demo=0
                AND l.is_demo=0 AND s.is_demo=0 AND NOT EXISTS (SELECT 1 FROM plantings other WHERE other.cohort_id=c.id
                    AND other.planting_type='original' AND other.id<>p.id AND other.status='recorded')",[$ref,$to['variety_code']]),
            'C305'=>self::one($db,"SELECT version,delivery_date FROM reservations WHERE CAST(id AS TEXT)=?
                AND is_demo=0 AND status IN ('confirmed','packed') AND event_date=? AND delivery_date=event_date",[$ref,$to['session_date']]),
            'C315'=>self::one($db,"SELECT d.version,r.id revision,r.file_checksum FROM drawings d
                JOIN projects p ON p.id=d.project_id JOIN revisions r ON r.id=d.current_revision_id
                AND r.drawing_id=d.id AND r.project_id=p.id AND r.revision_code=d.current_revision_code COLLATE BINARY
                WHERE d.id=? AND p.status='active' AND d.status='active' AND d.is_demo=0 AND r.is_demo=0 AND p.is_demo=0
                AND EXISTS (SELECT 1 FROM issue_items it JOIN issues i ON i.id=it.issue_id
                    WHERE it.revision_id=r.id AND it.drawing_id=d.id AND i.project_id=p.id AND i.status='issued'
                    AND i.purpose='for_tender' AND it.is_demo=0 AND i.is_demo=0 AND i.issued_at<>'')",[$ref]),
            'C345','C358','C363'=>self::stock($db,$id,$b,$date),
            'C370'=>self::one($db,"SELECT version,shift_date,start_time,end_time FROM shifts WHERE id=? AND is_demo=0
                AND status IN ('open','handed_over','acknowledged') AND shift_date BETWEEN ? AND ?",[$ref,$to['start_date'],$to['end_date']]),
            'C386'=>self::one($db,"SELECT version FROM devices WHERE id=? AND status='available' AND is_demo=0
                AND condition_grade IN ('excellent','good','fair') AND asset_tag=? COLLATE BINARY AND serial_number=? COLLATE BINARY",
                [$ref,$to['asset_code'],$to['serial_number']]),
            'C401'=>self::one($db,"SELECT q.version,q.role_id,q.skill_id FROM requirements q
                JOIN roles r ON r.id=q.role_id JOIN skills s ON s.id=q.skill_id WHERE q.id=? AND s.skill_code=? COLLATE BINARY
                AND r.status='active' AND s.status='active' AND q.status='active'
                AND q.is_demo=0 AND s.is_demo=0 AND r.is_demo=0",[$ref,$to['course_code']]),
            'C413'=>self::one($db,"SELECT version,close_date FROM rounds WHERE id=? AND status='open' AND is_demo=0
                AND close_date>=? AND open_date<=? AND close_date>=?",[$ref,$date,$date,$to['meeting_date']]),
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    /** A date-only source never supplies an inferred clock. Require a verified owner calendar decision. */
    private static function calendar(array $context,array $binding,string $date,bool $window): array
    {
        $slot=$context['approved_calendar']??null;
        PolicyFailure::check(is_array($slot) && ($slot['approved']??false)===true
            && ($slot['date']??null)===$date && ($slot['zone']??null)===($context['zone']??null)
            && ($slot['mapping_revision']??null)===$binding['revision'] && is_string($slot['start']??null)
            && is_string($slot['decision']??null) && $slot['decision']!=='' && is_int($slot['revision']??null)
            && $slot['revision']>0 && is_int($slot['expires_at']??null) && $slot['expires_at']>time(),'calendar_required',409);
        foreach (['route','source_install','destination_install','record','version','target','target_version','source_site','source_business'] as $key) {
            PolicyFailure::check(($slot[$key]??null)===$binding[$key],'calendar_required',409);
        }
        $start=self::clock($date,$slot['start'],$context);
        if (!$window) return [$start];
        PolicyFailure::check(is_string($slot['end']??null) && is_string($slot['end_date']??null),'calendar_required',409);
        $end=self::clock($slot['end_date'],$slot['end'],$context);
        PolicyFailure::check($end>$start && $end<=$start->modify('+1 day'),'invalid_window',409);
        return [$start,$end];
    }

    private static function utc(string $date): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\dZ$/D',$date)) $date=substr($date,0,-1).':00Z';
        $t=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$date,new \DateTimeZone('UTC'));
        PolicyFailure::check($t && $t->format('Y-m-d\TH:i:s\Z')===$date,'invalid_instant',409);
        return $t;
    }

    /** [scoped subjects, exact source values, verified local mapping values] */
    private static function values(string $id,array $f,array $to,array $c,array $b): array
    {
        $record=$b['record'];
        if ($id==='C091') {
            PolicyFailure::check($f['inspection_version']===($b['related_version']??null),'stale_record',409);
            return [['listing_ref'=>$record],['open_at'=>self::instant(self::clock($f['inspection_date'],$f['start_time'],$c))],
                ['property_ref'=>$to['id']]];
        }
        if ($id==='C121') return [['station_ref'=>$record],[],['location_ref'=>$to['id']]];
        if ($id==='C167') {
            [$start,$end]=self::calendar($c,$b,$f['planned_date'],true);
            $eventStart=self::utc($to['start_at']);
            $eventEnd=self::utc($to['end_at']);
            $start=max($start,$eventStart);
            $end=min($end,$eventEnd);
            PolicyFailure::check($start<$end,'no_overlap',409);
            $zone=new \DateTimeZone($c['zone']);
            return [['section_ref'=>$f['primary_section_id'],'work_order_ref'=>$record],
                ['start_at'=>self::instant($start->setTimezone($zone)),'end_at'=>self::instant($end->setTimezone($zone))],[]];
        }
        if ($id==='C180') {
            PolicyFailure::check(($b['unit']??null)==='stems' && is_int($f['stem_count']),'unit_mismatch',409);
            return [['species_ref'=>$f['species_id']],['quantity'=>(string)$f['stem_count'],'unit'=>'stems','planting_date'=>$f['planting_date']],[]];
        }
        if ($id==='C305') {
            [$start,$end]=self::calendar($c,$b,$f['delivery_date'],true);
            PolicyFailure::check($start>=self::clock($to['session_date'],$to['start_time'],$c)
                && $end<=self::clock($to['session_date'],$to['end_time'],$c),'outside_session',409);
            return [['booking_ref'=>$record],['start_at'=>self::instant($start),'end_at'=>self::instant($end)],['space_ref'=>$to['space']]];
        }
        if ($id==='C315') {
            PolicyFailure::check(is_string($f['file_checksum']) && preg_match('/^[a-fA-F0-9]{64}$/D',$f['file_checksum'])
                && is_string($to['checksum_label']) && strtolower($f['file_checksum'])===strtolower($to['checksum_label'])
                && ($b['approved_revision']??null)===$f['revision'],'drawing_unverified',409);
            return [['drawing_ref'=>$record,'revision_ref'=>$f['revision']],[],[]];
        }
        if (in_array($id,['C345','C358','C363'],true)) {
            PolicyFailure::check($to['sku']===($b['sku']??null) && $to['uom']===$f['unit'] && $c['unit']===$f['unit'],'unit_mismatch',409);
            return [$f['refs'],$f['values']+['unit'=>$f['unit']],$id==='C358'?['product_ref'=>$to['sku']]:[]];
        }
        if ($id==='C370') {
            $start=self::clock($f['shift_date'],$f['start_time'],$c);
            $date=$f['start_time']>$f['end_time']?$start->modify('+1 day')->format('Y-m-d'):$f['shift_date'];
            $end=self::clock($date,$f['end_time'],$c);
            PolicyFailure::check($date<=$to['end_date'] && $start<$end,'outside_swing',409);
            return [['shift_ref'=>$record,'site_ref'=>$c['source_site']],['start_at'=>self::instant($start),'end_at'=>self::instant($end)],[]];
        }
        if ($id==='C386') {
            PolicyFailure::check($to['unit']===$c['unit'] && in_array($c['unit'],['unit','each'],true),'unit_mismatch',409);
            return [['device_ref'=>$record],[],[]];
        }
        if ($id==='C401') return [['role_ref'=>$f['role_id'],'skill_ref'=>$f['skill_id']],[],[]];
        if ($id==='C413') {
            [$deadline]=self::calendar($c,$b,$f['close_date'],false);
            return [['round_ref'=>$record],['closing_at'=>self::instant($deadline)],[]];
        }
        throw new PolicyFailure('unknown_contract',422);
    }
}
