<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** Registered only by the isolated test builder for these six exact guest packages. */
final class AcceptedAuthority
{
    public const PLANS=[
        'C075'=>['FL-045','FL-098','Assigned van load','Open pane order for this SKU and route','line',[]],
        'C176'=>['FL-125','FL-129','Verified sample receipt','Recorded observation on the same plot','observation',[]],
        'C260'=>['FL-208','FL-201','Approved proof run','Draft job for the approved edition','job',[]],
        'C253'=>['FL-202','FL-201','Licensed selection','Draft job in approved size and quantity','job',[]],
        'C281'=>['FL-229','FL-224','Awarded requirement','Planned external milestone on the contractual date','milestone',[]],
    ];

    private static function profile(): array
    {
        static $profile;
        PolicyFailure::check(PHP_SAPI==='cli' && getenv('APP_ENV')==='testing'
            && getenv('FORMLOGIC_TEST_INBOX')==='1' && getenv('DB_HOST')==='127.0.0.1'
            && preg_match('/^fl_test_[0-9a-f]{16}$/D',(string)getenv('DB_DATABASE'))===1);
        return $profile??=json_decode(file_get_contents(__DIR__.'/authority.json'),true,10,JSON_THROW_ON_ERROR);
    }

    public static function packs(): array
    {
        return self::profile()['apps'];
    }

    public static function ready(string $id): bool
    {
        return !isset(self::PLANS[$id]) || in_array($id,self::profile()['routes'],true);
    }

    public static function query(string $id,bool $source): ?string
    {
        if (!isset(self::PLANS[$id])) return null;
        if ($source) return match ($id) {
            'C075'=>"SELECT CAST(id AS TEXT) id,version,sku code,app_id,actor_id creator,service_date day,
                job_id job_ref,part_id part_ref,route_ref,quantity,unit,sku,load_id,load_version,job_version,
                part_version,van_version,vehicle_version FROM suite_active_authorities",
            'C176'=>"SELECT id,version,code,app_id,created_by creator,sample_id sample_ref,receipt_id receipt_ref,
                plot_code plot_ref,received_at,utc_offset_minutes,receipt_version,sample_version,trip_version,
                site_version,expires_at,evidence_ref FROM suite_active_authorities",
            'C260'=>"SELECT id,version,book_code code,app_id,created_by creator,book_id book_ref,edition_ref,
                proof_ref,book_version,manifest_sha256,quantity,unit,expires_at,approved_at,evidence_ref FROM suite_active_authorities",
            'C253'=>"SELECT id,version,code,app_id,created_by creator,selection_id selection_ref,id release_ref,
                print_size,quantity,unit,width_mm,height_mm,expires_at,evidence_ref,selection_version,session_version,
                gallery_version,preview_version FROM suite_active_authorities",
            'C281'=>"SELECT id,version,requirement_code code,app_id,created_by creator,tender_id tender_ref,
                requirement_id requirement_ref,delivery_date due_date,award_ref,evidence_ref,awarded_at,signed_at,
                tender_version,pack_version,requirement_version FROM suite_active_authorities",
        };
        return match ($id) {
            'C075'=>"SELECT l.id,l.version,o.order_number code,o.customer_reference run,o.due_date day,s.sku_code sku,
                l.outstanding_qty need,s.version skuVersion,o.version orderVersion
                FROM lines l JOIN orders o ON o.id=l.order_id JOIN skus s ON s.id=l.sku_id
                WHERE s.uom='pane' AND s.status='active' AND o.status='open' AND l.status='open'
                AND l.picked_qty=0 AND l.outstanding_qty=l.ordered_qty AND l.ordered_qty>0
                AND l.is_demo=0 AND o.is_demo=0 AND s.is_demo=0",
            'C176'=>"SELECT o.id,o.version,v.visit_code code,p.plot_code plot,v.visit_date day,
                p.version plot_version,v.version visit_version,h.version cohort_version
                FROM observations o JOIN visits v ON v.id=o.visit_id AND v.plot_id=o.plot_id
                JOIN plots p ON p.id=o.plot_id JOIN cohorts h ON h.id=o.cohort_id AND h.plot_id=p.id
                WHERE o.status='recorded' AND p.status='active' AND v.status='completed' AND h.status='active'
                AND p.is_demo=0 AND o.is_demo=0 AND v.is_demo=0 AND h.is_demo=0",
            'C253','C260'=>"SELECT j.id,j.version,j.job_code code,j.width_mm width,j.height_mm height,j.quantity need,
                j.unit_label uom,j.delivery_date day,c.version clientVersion
                FROM jobs j JOIN clients c ON c.id=j.client_id
                WHERE c.status='active' AND j.status='draft' AND j.is_demo=0 AND c.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM proofs p WHERE p.job_id=j.id)",
            'C281'=>"SELECT m.id,m.version,m.milestone_code code,m.approved_due_date day,p.version projectVersion
                FROM milestones m JOIN projects p ON p.id=m.project_id
                WHERE p.status='active' AND m.status='planned' AND m.is_internal=0 AND m.is_demo=0 AND p.is_demo=0
                AND p.start_date<=m.approved_due_date AND p.approved_due_date>=m.approved_due_date",
        };
    }

    public static function context(string $id,array $c,array $p): array
    {
        if ($id==='C075') {
            $c['item_resolved']=$c['unit_resolved']=$c['period_open']=$p['checkPeriodConfirmed'];
            $c['unit']='pane';
        }
        return $c;
    }

    public static function project(array $entry,array $c,array $p,string $op,string $read,array $a,array $b): array
    {
        $id=$p['recipe'];
        $fields=$p['selection']['fields'];
        $c=self::context($id,$c,$p);
        RoutePolicy::authorizeRead($entry,$op,$c,$fields);
        PolicyFailure::check($a['app_id']===$c['source_install'] && $a['creator']===$p['actor'],'authority_changed',409);
        if ($id==='C075') {
            PolicyFailure::check($a['sku']===$b['sku'] && $a['route_ref']===$b['run'] && $a['day']===$b['day']
                && $a['unit']==='pane' && $a['quantity']===$b['need'],'wrong_van_order',409);
        } elseif ($id==='C176') {
            $instant=strtotime($a['received_at']);
            PolicyFailure::check($instant!==false && $instant<=time() && $a['evidence_ref']!=='' &&
                $p['expiresAt']<=strtotime($a['expires_at']) && $a['plot_ref']===$b['plot'] &&
                gmdate('Y-m-d',$instant+60*$a['utc_offset_minutes'])===$b['day'],'outside_release',409);
        } elseif ($id==='C260') {
            PolicyFailure::check($a['quantity']===$b['need'] && $a['unit']===$b['uom'] && $a['unit']==='copies'
                && $a['proof_ref']!=='' && $a['edition_ref']!=='' && $a['evidence_ref']!==''
                && $b['day']>=gmdate('Y-m-d') && $b['day']<substr($a['expires_at'],0,10)
                && $p['expiresAt']<=strtotime($a['expires_at']),'outside_release',409);
        } elseif ($id==='C253') {
            PolicyFailure::check($a['width_mm']===$b['width'] && $a['height_mm']===$b['height']
                && $a['quantity']===$b['need'] && $a['unit']===$b['uom'] && $a['unit']==='prints'
                && $a['print_size']==='A4' && $a['width_mm']===210 && $a['height_mm']===297
                && $a['evidence_ref']!=='' && $b['day']>=gmdate('Y-m-d')
                && $b['day']<substr($a['expires_at'],0,10) && $p['expiresAt']<=strtotime($a['expires_at']),
                'outside_release',409);
        } else {
            PolicyFailure::check($a['award_ref']!=='' && $a['evidence_ref']!=='' && $a['due_date']===$b['day']
                && $b['day']>=gmdate('Y-m-d'),'wrong_contract_date',409);
        }
        $c=(new RequestBindings())->bind($c,$a);
        $data=$bindings=[];
        foreach ($fields as $key) {
            if (str_ends_with($key,'_ref')) {
                PolicyFailure::check(isset($c['alias_bindings'][$key]));
                $value=$c['alias_bindings'][$key]['value'];
                if (in_array($id,['C176','C253','C260'],true)) {
                    $bindings[$key]=['origin'=>'source','class'=>'alias','as_alias'=>true];
                    $value=$c['alias_bindings'][$key]['value']=substr($value,0,40);
                } else {
                    $bindings[$key]=['origin'=>'source','class'=>'document'];
                }
                $data[$key]=$value;
            } elseif ($key==='received_at') {
                $bindings[$key]=['origin'=>'source','class'=>'instant'];
                $data[$key]=['value'=>$a[$key],'zone'=>'UTC'];
            } else {
                $bindings[$key]=['origin'=>'source']+match ($key) {
                    'quantity'=>['class'=>'quantity','scale'=>0,'unit'=>$a['unit']],
                    'unit'=>['class'=>'unit','values'=>[$a['unit']]],
                    'due_date'=>['class'=>'date'],
                    'print_size'=>['class'=>'status','values'=>['A4']],
                };
                $data[$key]=$key==='quantity'?(string)$a[$key]:$a[$key];
            }
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($contract,$read,$c,$fields,$data,[])['source'];
    }
}
