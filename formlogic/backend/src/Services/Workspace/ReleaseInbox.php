<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** An independently confirmed release of a specific revision. Never a guest command.
 * All local joins and comparison values remain in the guest or are covered by the keyed proof.
 */
final class ReleaseInbox extends ReviewedReader
{
    public const PLANS=[
        'C025'=>['FL-013','FL-028','Finalised board visit revision','Open property defect','defect',[]],
        'C043'=>['FL-023','FL-229','Invited scope item','Matching draft tender','tender',['closing_at']],
        'C052'=>['FL-029','FL-022','Sealed parcel deliverable','Active drawing project','project',[]],
        'C072'=>['FL-043','FL-049','Available vehicle','Catalogued lot with identical VIN and year','lot',['model_code','year_no']],
        'C086'=>['FL-052','FL-023','Approved common property motion','Open motion-linked tender item','scope_ref',['due_date']],
        'C146'=>['FL-104','FL-097','Recorded machine work','Matching local meter and due service plan','plan',['reading_qty','unit','logged_at']],
        'C327'=>['FL-044','FL-091','Approved repair part','Existing factory order for this repair','order',[]],
        'C418'=>['FL-193','FL-201','Confirmed show','Poster with current signed print proof','proof',['quantity','unit']],
        'C164'=>['FL-113','FL-120','Open rebuild','Matching work order and mandatory part','part_ref',['quantity','unit']],
        'C178'=>['FL-127','FL-013','Current customer acceptance','Active electrical site','site',[]],
        'C179'=>['FL-128','FL-109','Water register reading in kL','Matching meter serial','meter',[]],
        'C199'=>['FL-148','FL-142','Completed equipment handover','Matching active loan','loan_ref',[]],
        'C215'=>['FL-164','FL-231','Current verified competency','Matching certification role','role_ref',[]],
        'C368'=>['FL-109','FL-104','Measured irrigation event','Overlapping booked field','field_ref',[]],
    ];
    private const PACKS=[
        'FL-013'=>['fl-013-electrical-contractor','settings','contractor_name','0d8197e1c91ea602a50c42f21da8db71fa7b00c216e3c476f5fc43b355c16217'],
        'FL-023'=>['fl-023-subcontractor-tenders','settings','company_name','3858b5ebc6d1dc1c50bc47234b1ee8fe48cb41460ecf5453b97f1cb68e0e7e9f'],
        'FL-043'=>['fl-043-vehicle-sales-enquiries','settings','dealership_name','22c4b6c2f9e6d97d748c1175e90d7434e0143d90837378c7ed332caaff2a4417'],
        'FL-049'=>['fl-049-vehicle-auction-intake','settings','auction_house_name','81d583033dae499b0c57fde96719deaae19a3d906c73856c7d01f8d24616d0b6'],
        'FL-104'=>['fl-104-farm-machinery-scheduling','settings','business_name','84741e4f675b2fc13027e12d902176acb37b6c428a9ee708524f7e93cf46e5cf'],
        'FL-109'=>['fl-109-irrigation-water-usage','app_settings','property_name','19eb203eaac3d8819e729632fddbaa1dd94061ead9ac05273b52a9f5fd03aaa3'],
        'FL-113'=>['fl-113-mining-component-rebuilds','settings','business_name','3a1447bc6b26ea2709ef6ea2769f2e1ae85c1250cd3c49a5417edeed67f8e06c'],
        'FL-120'=>['fl-120-industrial-shutdown-kitting','settings','site_name','9aa34897f147292a08fb1906a9a9f8c6d2a1c773347b9eb29c7923261668d1c9'],
        'FL-127'=>['fl-127-solar-installation-enquiries','settings','company_name','293dcb5b2ca9fbce4e08d451b1a0696394d4ecf94b0996ddf5d72717c9cfc886'],
        'FL-128'=>['fl-128-commercial-utility-meters','settings','site_name','9fb395e5e74bc6676b1f6be9735273726372a299ed5bb1d9ffdc2b7a7b7ba882'],
        'FL-142'=>['fl-142-mobility-equipment-loans','settings','service_name','06168a973e119d7a52bcc1b357f7c530859a314b41c8c4d7c3dbf6bbfc6f11db'],
        'FL-148'=>['fl-148-community-equipment-delivery','settings','service_name','efbff18a6a356124e1ffdd7474fbc545498c22d96b3c4b15deed94968721bac6'],
        'FL-164'=>['fl-164-workplace-competency-matrix','settings','organisation_name','589f305f14276c111760d42ac23fe1520837674a55e26ee535c615a6a52e870c'],
        'FL-229'=>['fl-229-tender-response-coordination','settings','practice_name','9ea46fb9fbeba630ad536b32127330bfeb5a92435abb4947c0d24251afd82792'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::PLANS[$id]) && SuiteFlags::releaseReview();
    }

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $code=>[$slug,$settings,$site,$hash]) {
            $family=match ($code) {'FL-109'=>'irrigation','FL-127'=>'solar','FL-128'=>'utility',default=>$code};
            $out[$code]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out+['FL-231'=>RosterInbox::packs()['FL-231']];
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id));
        [$a,$b,$label,$target,$key,$omit]=self::PLANS[$id];
        $entry=RouteCatalogue::entry($id);
        PolicyFailure::check([$entry['source'],$entry['destination']]===[$a,$b]);
        return ['source'=>RequestCatalogue::pack($a)['family'],'destination'=>RequestCatalogue::pack($b)['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$key,
            'title'=>$entry['purpose'],'sourceLabel'=>$label,'destinationLabel'=>$target,
            'fields'=>array_values(array_diff($entry['fields'],$omit)),'targetFields'=>[$key],
            'ownerOnly'=>true,'confirmSite'=>true,'desk'=>true,'release'=>true,'requiresReviewer'=>true,
            'effect'=>match($id) {
                'C072'=>'Compare VIN and build year locally. Only a vehicle alias is sent. No nomination.',
                'C146'=>'Compare the work docket with the existing local meter and service plan. No reading is derived or sent.',
                'C327'=>'Check the approved need against an existing internal order. No procurement or fabrication is authorised.',
                'C418'=>'Compare the show with an approved local poster revision. No file transfer, printing or new release.',
                'C164'=>'Review the linked requirement only. No quantities, stock movements or order.',
                'C215'=>'Review the competency release only. No worker assignment or permission changes.',
                default=>'Independent review of this record and evidence reference only. No edits to either app.',
            },'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function consent(string $id,array $in): array
    {
        $keys=['confirmedRelease'];
        if (in_array($id,['C072','C199','C215'],true)) $keys[]='confirmedPrivate';
        if (in_array($id,['C146','C164','C327'],true)) $keys[]='checkPeriodConfirmed';
        foreach ($keys as $name) PolicyFailure::check(($in[$name]??false)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['reviewerId']??null) && $in['reviewerId']!=='','reviewer_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        if (in_array($id,['C025','C178','C179','C199','C215','C368'],true)) {
            foreach ($id==='C368'?['scheduledFor','scheduledEnd']:['scheduledFor'] as $name) {
                PolicyFailure::check(is_string($in[$name]??null)
                    && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/D',$in[$name]),'schedule_required',422);
                $keys[]=$name;
            }
        }
        return array_intersect_key($in,array_flip([...$keys,'reviewerId','evidenceRef']));
    }

    private static function source(string $id): string
    {
        return match ($id) {
            'C025'=>"SELECT r.id,v.version,v.visit_ref||' / '||r.revision_number code,r.site_id site_ref,r.board_id board_ref,
                r.id revision_ref,v.visit_date day,v.snapshot_hash,v.snapshot_locked_at,r.revision_number
                FROM revisions r JOIN visits v ON v.id=r.visit_id AND v.board_id=r.board_id AND v.site_id=r.site_id
                JOIN boards b ON b.id=r.board_id AND b.site_id=r.site_id
                WHERE r.entity_kind='board' AND r.change_type='visit_finalised' AND v.status='finalised' AND b.status='active' AND length(v.snapshot_hash)=64 AND v.snapshot_locked_at<>''
                AND r.is_demo=0 AND v.is_demo=0 AND b.is_demo=0",
            'C043'=>"SELECT i.id,i.version,p.package_code||' / '||i.item_code code,i.id scope_ref,p.id package_ref,
                p.package_code link,p.due_date day,p.version package_version,b.id bid,b.version bid_version
                FROM scope_items i JOIN packages p ON p.id=i.package_id JOIN bids b ON b.package_id=p.id
                JOIN bidders d ON d.id=b.bidder_id WHERE p.status='open' AND b.status='invited' AND d.status='active'
                AND i.is_demo=0 AND p.is_demo=0 AND b.is_demo=0 AND d.is_demo=0",
            'C052'=>"SELECT d.id,p.version,d.deliverable_ref code,d.parcel_id parcel_ref,d.id survey_ref,d.revision_code revision_ref,
                p.job_ref,d.file_manifest_snapshot_json,d.manifest_seal_sha256,d.issued_at FROM deliverables d
                JOIN parcels p ON p.id=d.parcel_id AND p.latest_revision_code=d.revision_code
                WHERE p.status='issued' AND length(d.manifest_seal_sha256)=64 AND d.issued_at<>'' AND d.is_demo=0 AND p.is_demo=0",
            'C072'=>"SELECT id,version,stock_number code,id vehicle_ref,upper(trim(vin)) link,build_year year
                FROM vehicles WHERE status='available' AND is_demo=0 AND length(trim(vin))=17 AND build_year BETWEEN 1886 AND 2200",
            'C086'=>"SELECT d.id,d.version,d.motion_number code,d.motion_number link,d.id decision_ref,r.building_id building_ref,
                d.decision_date day,r.version request_version FROM decisions d JOIN requests r ON r.id=d.request_id
                JOIN buildings b ON b.id=r.building_id WHERE d.outcome='approved' AND d.quorum_met=1 AND d.votes_for>d.votes_against
                AND r.scope='common_property' AND r.status='approved' AND b.status='active' AND d.is_demo=0 AND r.is_demo=0 AND b.is_demo=0",
            'C146'=>"SELECT l.id,l.version,l.docket_ref code,l.log_date day,m.machine_code link,m.id machine_ref,
                m.version machine_version,b.version booking_version,l.work_minutes FROM logs l
                JOIN bookings b ON b.id=l.booking_id JOIN machines m ON m.id=b.machine_id
                WHERE l.entry_type='field_work' AND l.work_minutes>0 AND l.status='recorded'
                AND b.status='completed' AND b.completed_date>=l.log_date AND m.status='active'
                AND l.is_demo=0 AND b.is_demo=0 AND m.is_demo=0",
            'C327'=>"SELECT p.id,p.version,p.part_number code,p.part_number link,p.id part_ref,p.vehicle_id job_ref,
                v.job_number job,p.quantity,p.unit_label unit,a.version approval_version,e.version line_version,v.version job_version
                FROM parts p JOIN estimates e ON e.id=p.estimate_id AND e.vehicle_id=p.vehicle_id
                JOIN approvals a ON a.id=e.approval_id AND a.vehicle_id=p.vehicle_id JOIN vehicles v ON v.id=p.vehicle_id
                WHERE p.status='needed' AND p.supplier_order_ref='' AND p.ordered_date='' AND p.received_date=''
                AND v.status='approved' AND v.job_number<>'' AND e.status='active' AND e.line_type='part_aftermarket'
                AND p.part_type='aftermarket' AND p.quantity=e.quantity AND p.quantity>0 AND p.unit_label='pcs'
                AND e.unit_label=p.unit_label AND a.status='approved' AND a.authority_ref<>'' AND a.decided_date<>''
                AND p.is_demo=0 AND v.is_demo=0 AND e.is_demo=0 AND a.is_demo=0",
            'C418'=>"SELECT id,version,show_code code,id show_ref,show_date day FROM shows
                WHERE status='confirmed' AND show_date<>'' AND is_demo=0",
            'C164'=>"SELECT id,version,rebuild_ref code,rebuild_ref link,id rebuild_ref FROM rebuilds WHERE status='open' AND is_demo=0",
            'C178'=>"SELECT x.*,o.site_id site_ref,x.optionId array_ref FROM (".FinanceChoices::approvedSolar().") x
                JOIN options o ON o.id=x.optionId JOIN sites s ON s.id=o.site_id AND s.lead_id=o.lead_id WHERE s.is_demo=0",
            'C179'=>"SELECT r.id,r.version,m.meter_code||' / '||r.reading_date code,r.meter_id meter_ref,m.nmi_or_serial link,
                r.reading_date day,r.closing_tenths,r.unit,m.version meter_version FROM readings r JOIN meters m ON m.id=r.meter_id
                WHERE r.status='active' AND m.status='active' AND m.utility_type='water' AND r.unit='kL' AND m.unit=r.unit
                AND m.nmi_or_serial<>'' AND r.closing_tenths>=0 AND r.is_demo=0 AND m.is_demo=0",
            'C199'=>"SELECT h.id,h.version,h.signoff_code code,h.signoff_date day,h.handover_checklist_ref link,
                h.visit_id visit_ref,h.outcome status,v.version visit_version FROM signoffs h JOIN visits v ON v.id=h.visit_id
                AND v.request_id=h.request_id AND v.site_id=h.site_id WHERE h.status='active' AND h.outcome='completed'
                AND h.handover_checklist_ref<>'' AND v.status='completed' AND v.delivered_date<=h.signoff_date AND h.is_demo=0 AND v.is_demo=0",
            'C215'=>"SELECT x.id,x.version,x.review_code code,x.staff_id worker_ref,r.role_code link,x.outcome eligibility_code,
                x.valid_until_date day,x.verification_ref,e.version evidence_version,h.version requirement_version
                FROM reviews x JOIN evidence e ON e.id=x.evidence_id AND e.staff_id=x.staff_id AND e.skill_id=x.skill_id
                JOIN staff w ON w.id=x.staff_id JOIN roles r ON r.id=w.role_id JOIN skills k ON k.id=x.skill_id
                JOIN requirements h ON h.role_id=r.id AND h.skill_id=k.id
                WHERE x.outcome='competent' AND x.valid_until_date>=x.review_date AND x.verification_ref<>''
                AND w.status='active' AND e.status='reviewed' AND r.status='active' AND k.status='active' AND h.status='active'
                AND x.is_demo=0 AND e.is_demo=0 AND w.is_demo=0 AND r.is_demo=0 AND k.is_demo=0 AND h.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM reviews y WHERE y.staff_id=x.staff_id AND y.skill_id=x.skill_id
                   AND y.id<>x.id AND y.review_date>=x.review_date AND y.is_demo=0 AND y.outcome<>'voided')",
            'C368'=>"SELECT id,version,event_code code,event_date day,duration_minutes FROM events
                WHERE status='active' AND duration_minutes>0 AND is_anomaly=0 AND is_demo=0",
        };
    }

    private static function destination(string $id): string
    {
        return match ($id) {
            'C025'=>"SELECT id,version,defect_no code FROM defects WHERE status IN ('open','assigned','reopened') AND is_demo=0",
            'C043'=>"SELECT id,version,tender_code code,rft_reference link,submission_due_date day,submission_due_time clock
                FROM tenders WHERE status='draft' AND submission_due_time<>'' AND is_demo=0",
            'C052'=>"SELECT id,version,project_code code FROM projects WHERE status='active' AND is_demo=0",
            'C072'=>"SELECT id,version,lot_number code,upper(trim(vin)) link,year FROM lots WHERE status='catalogued' AND is_demo=0",
            'C086'=>"SELECT i.id,i.version,p.package_code||' / '||i.item_code code,p.external_ref_id link,i.id scope_ref,
                p.version package_version,p.issue_date,p.due_date FROM scope_items i JOIN packages p ON p.id=i.package_id
                WHERE p.status='open' AND p.issue_date<=p.due_date AND p.is_demo=0 AND i.is_demo=0",
            'C146'=>"SELECT p.id,p.version,m.asset_code code,m.asset_code link,m.meter_unit unit,m.version machine_version,
                m.last_reading_date day,r.id reading,r.meter_value_x10,r.lifetime_meter_after_x10,p.next_due_lifetime_x10
                FROM plans p JOIN machines m ON m.id=p.machine_id JOIN readings r ON r.machine_id=m.id
                WHERE m.status='active' AND m.meter_unit='hrs' AND p.status='active' AND p.trigger_mode IN ('hours','both')
                AND p.next_due_lifetime_x10>0 AND r.reading_type='normal' AND r.reading_date=m.last_reading_date
                AND r.meter_value_x10=m.current_meter_x10 AND r.lifetime_meter_after_x10=m.lifetime_meter_x10
                AND r.lifetime_meter_after_x10>=p.next_due_lifetime_x10 AND m.is_demo=0 AND p.is_demo=0 AND r.is_demo=0
                AND NOT EXISTS(SELECT 1 FROM readings x WHERE x.machine_id=m.id AND x.id<>r.id AND x.is_demo=0
                    AND (x.reading_date>=r.reading_date OR x.corrected_reading_id=r.id))",
            'C327'=>"SELECT o.id,o.version,o.order_code code,p.sku link,o.customer_po_ref job,o.planned_qty need,
                p.version product_version,p.spec_url FROM orders o JOIN products p ON p.id=o.product_id
                WHERE o.status='planned' AND o.planned_qty>0 AND o.customer_po_ref<>'' AND p.status='active'
                AND p.sku=o.product_sku_snapshot AND p.spec_url<>'' AND o.unit_label_snapshot='pcs' AND p.unit_label='pcs'
                AND o.is_demo=0 AND p.is_demo=0 AND EXISTS(SELECT 1 FROM operations x
                    JOIN work_centres w ON w.id=x.work_centre_id WHERE x.product_id=p.id AND x.status='active'
                    AND w.status='active' AND w.is_demo=0 AND x.is_demo=0)",
            'C418'=>"SELECT p.id,p.version,j.job_code||' / '||p.proof_code code,r.id artwork_ref,
                j.delivery_date day,r.file_checksum,j.quantity,j.unit_label,j.version job_version,r.version revision_version,d.id decision
                FROM proofs p JOIN jobs j ON j.id=p.job_id AND j.client_id=p.client_id JOIN clients c ON c.id=j.client_id
                JOIN revisions r ON r.proof_id=p.id AND r.job_id=j.id AND r.client_id=c.id
                JOIN decisions d ON d.revision_id=r.id AND d.proof_id=p.id AND d.job_id=j.id AND d.client_id=c.id
                WHERE j.job_type='poster' AND j.status='approved_for_print' AND j.delivery_date<>'' AND c.status='active'
                AND p.status='approved' AND r.status='approved' AND d.decision_type='approved' AND d.decided_at<>'' AND r.approved_at<>''
                AND p.approved_revision_id=r.id AND p.current_revision_no=r.revision_no AND p.approved_revision_no=r.revision_no
                AND d.revision_no=r.revision_no AND d.revision_checksum=r.file_checksum AND p.approved_checksum=r.file_checksum
                AND r.file_checksum<>'' AND j.quantity>0 AND j.quantity=r.quantity AND j.unit_label<>''
                AND j.width_mm=r.width_mm AND j.height_mm=r.height_mm AND j.bleed_mm=r.bleed_mm
                AND p.is_demo=0 AND r.is_demo=0 AND d.is_demo=0 AND j.is_demo=0 AND c.is_demo=0
                AND NOT EXISTS (SELECT 1 FROM decisions x WHERE x.revision_id=r.id AND x.decision_type='revoked')
                AND NOT EXISTS (SELECT 1 FROM revisions x WHERE x.proof_id=p.id AND x.revision_no>r.revision_no)",
            'C164'=>"SELECT a.id,a.version,a.req_code code,j.work_order_ref link,j.id job_ref,a.id part_ref,j.version job_version,
                a.unit,a.required_qty FROM requirements a JOIN jobs j ON j.id=a.job_id AND j.shutdown_id=a.shutdown_id
                JOIN shutdowns s ON s.id=j.shutdown_id WHERE a.is_mandatory=1 AND a.status='pending' AND a.required_qty>0
                AND a.unit<>'' AND a.part_number<>'' AND j.status IN ('planned','kitting') AND s.status IN ('planning','kitting')
                AND a.is_demo=0 AND j.is_demo=0 AND s.is_demo=0",
            'C178'=>"SELECT id,version,site_code code FROM sites WHERE status='active' AND is_demo=0",
            'C179'=>"SELECT id,version,meter_code code,serial_number link FROM meters WHERE status='active' AND is_demo=0",
            'C199'=>"SELECT id,version,loan_code code,loan_code link,id loan_ref,issued_date FROM loans WHERE status='active' AND is_demo=0",
            'C215'=>"SELECT id,version,role_code code,role_code link,id role_ref FROM roles
                WHERE status='active' AND requires_certification=1 AND is_demo=0",
            'C368'=>"SELECT id,version,booking_ref code,field_id field_ref,scheduled_start_date,scheduled_end_date
                FROM bookings WHERE status='scheduled' AND field_id<>'' AND is_demo=0",
        };
    }

    /** Reject ambiguous roots instead of picking an arbitrary invitation or line. */
    private static function selection(PDO $db,string $id,bool $source,string $key,bool $exact): array
    {
        $sql=$source?self::source($id):self::destination($id);
        $q=$db->prepare("SELECT * FROM (SELECT p.*,count(*) OVER (PARTITION BY id) matches FROM ($sql) p)
            WHERE matches=1 AND version>0 AND length(trim(code)) BETWEEN 1 AND 100 AND id".
            ($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([$key]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (!$exact) return $rows;
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        return $rows[0];
    }

    private static function signed(array $row): array
    {
        return ['id'=>$row['id'],'version'=>$row['version'],'code'=>(string)$row['code'],
            'proof'=>hash_hmac('sha256',MiningContract::canonical($row),MiningContract::epoch())];
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id) && ($source || $from!==null),'missing_mapping',409);
        $rows=self::selection($db,$id,$source,$key,$exact);
        if ($exact) return self::signed($rows);
        return array_map(static fn(array $r)=>['id'=>$r['id'],'version'=>$r['version'],'code'=>(string)$r['code'],
            'label'=>$r['day']??($source?'Verify release':'Verify local mapping')],$rows);
    }

    private static function instants(string $id,array $p,array $a,array $b): array
    {
        if ($id==='C052') {
            $seal=hash('sha256',$a['job_ref'].'|'.$a['revision_ref'].'|'.$a['file_manifest_snapshot_json']);
            PolicyFailure::check(hash_equals($seal,$a['manifest_seal_sha256']),'invalid_revision',409);
            return ['issued_at'=>['value'=>$a['issued_at'],'zone'=>'UTC']];
        }
        if (!isset($p['scheduledFor'])) return [];
        [$day,$clock]=explode('T',$p['scheduledFor']);
        PolicyFailure::check($day===$a['day'],'appointment_mismatch',409);
        $start=self::clock($day,$clock,$p);
        if ($id==='C368') {
            [$last,$endClock]=explode('T',$p['scheduledEnd']);
            $end=self::clock($last,$endClock,$p);
            PolicyFailure::check($day===$last && $b['scheduled_start_date']<=$day && $b['scheduled_end_date']>=$day
                && $end->getTimestamp()-$start->getTimestamp()===60*$a['duration_minutes'],'invalid_window',409);
            return ['start_at'=>self::instant($start),'end_at'=>self::instant($end)];
        }
        if ($id==='C025') {
            $locked=strtotime($a['snapshot_locked_at']);
            PolicyFailure::check($locked!==false && $locked<=$start->getTimestamp(),'invalid_revision',409);
        }
        if ($id==='C215') PolicyFailure::check($start->getTimestamp()>time(),'expired',409);
        $field=match($id) {
            'C025'=>'issued_at','C178'=>'approved_at','C179'=>'read_at','C199'=>'signed_at','C215'=>'valid_until',
        };
        return [$field=>self::instant($start)];
    }

    public function project(array $p,array $c,string $op,string $read): array
    {
        $id=$p['recipe'];
        self::consent($id,$p);
        $fields=$p['selection']['fields'];
        $c['actor']=$read==='propose'?$p['actor']:$p['reviewerId'];
        $c['reviewer']=$p['reviewerId'];
        $c['release_actor']=$p['actor'];
        $c['grant_purpose']=$c['purpose'];
        $c['purpose_justified']=$c['fields_previewed']=$c['restricted_audit']=$p['confirmedPrivate']??false;
        if (in_array($id,['C146','C164','C327'],true)) $c['item_resolved']=$c['unit_resolved']=$c['period_open']=$p['checkPeriodConfirmed'];
        if ($id==='C215') $c['schedule_only']=$c['published']=$p['confirmedRelease'];
        $load=function(string $side) use ($id,$p,$c): array {
            $m=$p['map'][$side];
            $row=$this->snapshot($c[$side.'_install'],static fn(PDO $db)=>self::selection($db,$id,$side==='source',$m['id'],true));
            PolicyFailure::check(self::signed($row)===$m,'mapping_changed',409);
            return $row;
        };
        $a=$load('source');
        $b=$load('destination');
        if (in_array($id,['C146','C164'],true)) $c['unit']=$b['unit'];
        if ($id==='C327') $c['unit']='pcs';
        $entry=$this->verifyContext($id,$read,$c,$fields,self::PLANS[$id][5]);
        RoutePolicy::authorizeRead($entry,$op,$c,$fields);
        if (array_key_exists('link',$a)) {
            PolicyFailure::check(is_string($a['link']) && trim($a['link'])!=='' && $a['link']===$b['link'],'missing_mapping',409);
        }
        if ($id==='C072') PolicyFailure::check((string)$a['year']===(string)$b['year'],'missing_mapping',409);
        if ($id==='C086') PolicyFailure::check($b['issue_date']>=$a['day'],'missing_mapping',409);
        if ($id==='C418') PolicyFailure::check($b['day']<=$a['day'],'poster_due_after_show',409);
        if ($id==='C146') PolicyFailure::check($b['day']>=$a['day'],'meter_predates_work',409);
        if ($id==='C327') {
            PolicyFailure::check($a['job']===$b['job'] && is_int($a['quantity']) && $a['quantity']===$b['need'],'missing_mapping',409);
            $a['quantity']=(string)$a['quantity'];
        }
        if ($id==='C178') FinanceSupplement::solarAmount($a);
        if ($id==='C199') PolicyFailure::check($b['issued_date']<=$a['day'],'missing_mapping',409);
        if ($id==='C043') {
            PolicyFailure::check($a['day']===$b['day'],'appointment_mismatch',409);
            // Closing time belongs to the matching local tender. Never export it as supplier evidence.
            self::clock($b['day'],$b['clock'],$p);
        }
        if ($id==='C179') {
            PolicyFailure::check(is_int($a['closing_tenths']),'invalid_quantity',409);
            $a['reading_qty']=intdiv($a['closing_tenths'],10).'.'.($a['closing_tenths']%10);
        }
        $times=self::instants($id,$p,$a,$b);
        $c=(new RequestBindings())->bind($c,$a);
        $bindings=$payload=$local=[];
        foreach ($fields as $key) {
            if (isset($b[$key])) {
                $bindings[$key]=['origin'=>'local','class'=>'document'];
                $local[$key]=['authority'=>$c['destination_install'],'revision'=>$b['version'],'value'=>$b[$key]];
                $c['local_revisions'][$key]=$b['version'];
            } elseif (isset($times[$key])) {
                $bindings[$key]=['origin'=>'source','class'=>$id==='C368'?'window':'instant'];
                $payload[$key]=$times[$key];
            } elseif (str_ends_with($key,'_ref')) {
                $value=$a[$key]??null;
                PolicyFailure::check(is_string($value) && trim($value)!=='','missing_mapping',409);
                if (in_array('private',$entry['policies'],true)) {
                    $bindings[$key]=['origin'=>'source','class'=>'alias','as_alias'=>true];
                    $c['alias_bindings'][$key]['value']=substr($c['alias_bindings'][$key]['value'],0,40);
                    $payload[$key]=self::alias($c,$key,$key.':'.$value);
                } else {
                    $bindings[$key]=['origin'=>'source','class'=>'document'];
                    $payload[$key]=$c['alias_bindings'][$key]['value'];
                }
            } else {
                $bindings[$key]=['origin'=>'source']+match ($key) {
                    'eligibility_code'=>['class'=>'eligibility','values'=>['competent']],
                    'status'=>['class'=>'status','values'=>['completed']],
                    'unit'=>['class'=>'unit','values'=>[$id==='C327'?'pcs':'kL']],
                    'quantity'=>['class'=>'quantity','scale'=>0,'unit'=>'pcs'],
                    'reading_qty'=>['class'=>'quantity','scale'=>1,'unit'=>'kL'],
                };
                $payload[$key]=$a[$key];
            }
        }
        $contract=FieldContract::fromDesign($entry,RouteCatalogue::types(),$bindings,$fields);
        return RoutePolicy::project($contract,$read,$c,$fields,$payload,$local)['source'];
    }
}
