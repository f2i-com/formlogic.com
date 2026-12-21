<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Reviewed single-site lookups. Each source remains the authority for its own records. */
final class AuthorityLookup
{
    // Archive identity and settings columns are fixed by the host, never by a submitted recipe.
    public const PACKS = [
        'testing'=>['fl-216-uat-release-decisions','1.0.0',2,'40608f656c6dbe24ac3cd96640ae049e79dea7f21d024bde96c6a98c0a2d935e','settings.workspace_name'],
        'imports'=>['fl-217-data-import-reconciliation','2.0.0',2,'0af3ec80bffea855a794af431ff6488fa25acb8a0455daefdc8095c6a4bc09b4','settings.practice_name'],
        'cleaning'=>['fl-019-solar-panel-cleaning','1.0.0',2,'44465029569797a63226f20289294dfcf4bf2db5e0b26e51f8776c85b29a85d3', 'settings.business_name'],
        'travel'=>['fl-064-travel-agent-itinerary','1.0.0',2,'a39ddcf614d9de3778a5a922ce9f59cd5e8505c2cfd29fc64ee616c803056acd', 'settings.agency_name'],
        'referrals'=>['fl-069-visitor-centre-referrals','1.0.0',2,'badce58e70fb52c3d6bcaf2d352657fa9f6deeb06332e3b4a9a2cbdf60026f4a', 'settings.centre_name'],
        'solar'=>['fl-127-solar-installation-enquiries','1.0.0',2,'293dcb5b2ca9fbce4e08d451b1a0696394d4ecf94b0996ddf5d72717c9cfc886', 'settings.company_name'],
        'riding'=>['fl-133-horse-riding-lessons','1.0.0',2,'fb72d40c16b0fd5f9565acea5eedecfd287d3cdbb727cf9e980f9a0f9a27f4ee', 'settings.school_name'],
        'boarding'=>['fl-136-equestrian-stable-boarding','1.0.0',2,'eb7d7c72676dc2fe97768aa5dc3ecc9a945a89572154a97359fead03db352359', 'settings.facility_name'],
        'voice'=>['fl-207-voiceover-script-pickups','1.0.0',2,'095cba703379b8fe4be1db4c9af528ae79751da30ebff8c9796fe63881fec036', 'settings.studio_name'],
        'recording'=>['fl-210-recording-studio-mixes','1.1.0',3,'8ddae0dd016796ca63254bd852fdeb07ffcd85d42ef8485f23ceb9cba76fdffa', 'app_settings.studio_name'],
        'support'=>['fl-211-it-support-retainers','1.0.0',2,'28d76414c13998cbb978133b254b72b0b93a69441da77b5ed245f253ce6ad61f', 'settings.provider_name'],
        'hosting'=>['fl-212-domain-hosting-renewals','1.0.0',2,'0fe1c093a36b44e7c67bec1d3c45f03ca7237ed327e170ef6c1e3001c7cee526', 'app_settings.agency_name'],
        'builder'=>['fl-021-builder-selections','1.0.0',2,'4569bc086553cedb76e43fa5802b41f222bfb15009fcc6d4a9d275cbad050238', 'settings.business_name'],
        'drawing'=>['fl-022-architectural-drawing-register','1.0.0',2,'5276c7ed6a8d762433e50a57798429c1b579d7ff4f5827edffd12e04ee5154b9', 'settings.practice_name'],
        'tyre'=>['fl-042-tyre-storage-changeovers','1.0.0',2,'f4fb17404acd583df5c6ab09f55a18cd075232bfacfcaa8e99919e49a2e66f9b', 'settings.business_name'],
        'irrigation'=>['fl-109-irrigation-water-usage','1.0.0',2,'19eb203eaac3d8819e729632fddbaa1dd94061ead9ac05273b52a9f5fd03aaa3', 'app_settings.property_name'],
        'salvage'=>['fl-123-reusable-building-salvage','1.0.0',2,'aec434ff6c960a755881e7d2d4b55543f413cb7999fc16c27f7a78f52a1eb959', 'settings.yard_name'],
        'utility'=>['fl-128-commercial-utility-meters','1.0.0',2,'9fb395e5e74bc6676b1f6be9735273726372a299ed5bb1d9ffdc2b7a7b7ba882', 'settings.site_name'],
        'wardrobe'=>['fl-156-personal-styling-wardrobe','1.0.0',2,'011cdab14163f3edcb62206f50e95ce221d13cefac02e52920c13a3bb6e37778', 'settings.studio_name'],
        'samples'=>['fl-159-fashion-sample-loans','1.0.0',2,'ff9ca7af6e5b512f2710eb4b1c94d60023c669557c55df05e29a898712bebfce', 'app_settings.showroom_name'],
        'furniture'=>['fl-228-interior-furniture-procurement','1.0.0',2,'94d775943c072164e272eee20fa5aecf4291aaa3b41514cc6dd1f78731d1ddd5', 'settings.studio_name'],
        'pool'=>['fl-239-work-vehicle-pool','1.0.0',2,'186764a388726ba06e535d85bf19984495a0c5a7ca79ff6a1fbb9514a5f60c3d', 'settings.default_depot'],
    ];

    private const LINKS = [
        'C269'=>['imports','testing','FL-217','FL-216','issues','outcomes','import_code','scenario_code',
            ['import_ref','error_count'],
            'Count visible open import errors for the selected current test outcome. Internal issues and uploaded rows stay private. A count cannot pass a test.'],
        'C035'=>['cleaning','solar','FL-019','FL-127','visits','sites','site_code','site_code',
            ['site_ref','array_ref','service_date'],
            'Check the most recent completed clean for each active array at one site. Skipped arrays stay off the list.'],
        'C187'=>['boarding','riding','FL-136','FL-133','moves','horses','horse_code','horse_code',
            ['horse_ref','stable_ref'],
            'Read the current stall confirmed by a recorded move. This cannot make a horse available for lessons.'],
        'C259'=>['voice','recording','FL-207','FL-210','takes','takes','take_code','take_code',
            ['script_ref','line_ref','take_ref','revision_ref'],
            'Find a selected or approved take for the current line revision. Audio files and script text stay private.'],
        'C342'=>['referrals','travel','FL-069','FL-064','listings','suppliers','operator_code','supplier_code',
            ['operator_ref','listing_ref'],
            'Identify current listings from a mapped operator. This neither books a trip nor confirms a referral.'],
        'C432'=>['hosting','support','FL-212','FL-211','services','clients','client_code','client_code',
            ['client_ref','service_ref','renewal_date'],
            'Read the recorded provider renewal date for each active service. Approval and payment stay in the hosting app.'],
        'C041'=>['drawing','builder','FL-022','FL-021','revisions','projects','project_code','project_code',
            ['drawing_ref','revision_ref','project_ref','issued_at'],
            'Read current issued drawing references for the mapped project. Files and recipients stay private.'],
        'C071'=>['pool','tyre','FL-239','FL-042','vehicles','vehicles','vehicle_code','external_ref_id',
            ['vehicle_ref'],
            'Use the pool code recorded as the tyre vehicle’s external reference. Plates, owner details and costs stay private.'],
        'C151'=>['irrigation','utility','FL-109','FL-128','meters','meters','meter_code','meter_code',
            ['meter_ref','zone_ref','unit'],
            'Check the water meter and irrigation zone. The source records litres. This shares no readings or tariffs.'],
        'C174'=>['salvage','furniture','FL-123','FL-228','items','products','tag_code','product_code',
            ['item_ref','condition_code','available_flag'],
            'Check one tagged furniture candidate for an open product. Confirm dimensions in the source app before placing a hold.'],
        'C210'=>['samples','wardrobe','FL-159','FL-156','loans','garments','sample_code','garment_code',
            ['sample_ref','loan_ref','due_date'],
            'Read the agreed return date for an active sample loan. Client and stylist details stay private.'],
    ];

    public static function settings(string $family): string
    {
        [$table,$field]=explode('.',self::PACKS[$family][4]);
        return "SELECT $field AS site,setup_completed FROM $table";
    }

    public static function supports(string $id): bool
    {
        return isset(self::LINKS[$id]);
    }

    public static function recipes(): array
    {
        $recipes=[];
        foreach (self::LINKS as $id=>[$from,$to,$left,$right,$table,$target,$code,$local,$fields,$effect]) {
            $row=RouteCatalogue::entry($id);
            PolicyFailure::check($row['mode']==='Lookup' && $row['policies']===['read-only']
                && $row['source']===$left && $row['destination']===$right
                && $row['source_hint']===$table && $row['destination_hint']===$target
                && !array_diff($fields,$row['fields']));
            $recipes[$id]=['source'=>$from,'destination'=>$to,'provides'=>$table,'consumes'=>$target,
                'key'=>$code,'targetKey'=>$local,'fields'=>$fields,'targetFields'=>[$local],'confirmSite'=>true,
                'lookup'=>true,'actions'=>[],'events'=>[],'effect'=>$effect];
        }
        return $recipes;
    }

    private static function read(PDO $db,string $sql,array $args): array
    {
        $query=$db->prepare($sql);
        $query->execute($args);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Only owner-visible bounded codes. Never expose a name, free-form external reference or registration. */
    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact): array
    {
        $sql=match ([$id,$source]) {
            ['C269',true]=>"SELECT id,import_code code,version FROM imports
                WHERE status IN ('mapped','in_review','approved','exported') AND is_demo=0 AND is_internal=0",
            ['C269',false]=>"SELECT o.id,s.scenario_code code,o.version FROM outcomes o
                JOIN runs r ON r.id=o.run_id AND r.build_id=o.build_id AND r.scenario_id=o.scenario_id
                JOIN builds b ON b.id=o.executed_build_id AND b.id=o.build_id AND r.build_seq_snapshot=b.build_seq
                JOIN scenarios s ON s.id=o.scenario_id WHERE o.status='recorded' AND s.status='active'
                AND r.latest_outcome_id=o.id AND r.latest_outcome_build_id=b.id AND b.status IN ('in_testing','ready_for_decision')
                AND r.status=o.result AND r.status IN ('passed','failed','blocked')
                AND (r.status<>'passed' OR r.passed_on_build_id=b.id)
                AND s.is_demo=0 AND b.is_demo=0 AND r.is_demo=0 AND o.is_demo=0
                AND o.is_internal=0 AND r.is_internal=0 AND s.is_internal=0",
            ['C035',true]=>"SELECT s.id,s.site_code code,s.version FROM sites s JOIN customers c ON c.id=s.customer_id
                WHERE s.status='active' AND s.is_demo=0 AND c.status='active' AND c.is_demo=0",
            ['C035',false]=>"SELECT s.id,s.site_code code,s.version FROM sites s JOIN leads l ON l.id=s.lead_id
                WHERE s.is_demo=0 AND l.is_demo=0 AND l.stage IN ('site_assessed','quoted','approved','handover_ready','won')",
            ['C187',true],['C187',false]=>"SELECT id,horse_code code,version FROM horses WHERE status='active' AND is_demo=0",
            ['C259',true]=>"SELECT t.id,t.take_code code,t.version FROM takes t JOIN scripts s ON s.id=t.script_id
                JOIN lines l ON l.id=t.line_id AND l.script_id=s.id
                WHERE t.is_demo=0 AND s.is_demo=0 AND l.is_demo=0 AND s.status IN ('in_recording','in_review','approved','delivered','pickup_required')
                AND l.revision_no=t.line_revision_no AND t.line_revision_no>0
                AND ((t.status='selected' AND l.status='recorded') OR (t.status='approved' AND l.status='approved' AND l.approved_take_id=t.id))",
            ['C259',false]=>"SELECT t.id,t.take_code code,t.version FROM takes t JOIN projects p ON p.id=t.project_id
                JOIN tracks k ON k.id=t.track_id AND k.project_id=p.id WHERE p.status='active' AND k.status='tracking'
                AND t.status='logged' AND t.is_internal=0 AND t.is_demo=0 AND p.is_demo=0 AND k.is_demo=0",
            ['C342',true]=>"SELECT id,operator_code code,version FROM operators WHERE status='active' AND is_demo=0",
            ['C342',false]=>"SELECT id,supplier_code code,version FROM suppliers WHERE status='active' AND is_demo=0",
            ['C432',true],['C432',false]=>"SELECT id,client_code code,version FROM clients WHERE status='active' AND is_demo=0",
            ['C041',true],['C041',false]=>"SELECT id,project_code code,version FROM projects WHERE status='active' AND is_demo=0",
            ['C071',true]=>"SELECT v.id,v.vehicle_code code,v.version FROM vehicles v JOIN settings s ON s.id=1
                WHERE v.is_demo=0 AND v.is_internal=0 AND v.status='active' AND v.depot_location=s.default_depot COLLATE BINARY
                AND v.vehicle_code GLOB 'VEH-[0-9]*' AND substr(v.vehicle_code,5) NOT GLOB '*[^0-9]*'",
            ['C071',false]=>"SELECT id,external_ref_id code,version FROM vehicles WHERE is_demo=0 AND status='active'
                AND external_ref_id GLOB 'VEH-[0-9]*' AND substr(external_ref_id,5) NOT GLOB '*[^0-9]*'",
            ['C151',true]=>"SELECT m.id,m.meter_code code,m.version FROM meters m JOIN zones z ON z.id=m.zone_id
                WHERE m.status='active' AND m.is_demo=0 AND z.is_demo=0 AND z.status='active'",
            ['C151',false]=>"SELECT id,meter_code code,version FROM meters WHERE status='active' AND is_demo=0
                AND utility_type='water' AND unit='kL'",
            ['C174',true]=>"SELECT i.id,i.tag_code code,i.version FROM items i JOIN sites s ON s.id=i.site_id
                WHERE i.is_demo=0 AND i.item_kind='unique_piece' AND i.quantity_total=1 AND i.quantity_unit='each'
                AND lower(i.category)='furniture' AND i.status IN ('available','held') AND s.status='active' AND s.is_demo=0",
            ['C174',false]=>"SELECT p.id,p.product_code code,p.version FROM products p JOIN rooms r ON r.id=p.room_id
                WHERE p.status='options_open' AND p.category='furniture' AND p.is_internal=0 AND p.is_demo=0
                AND r.status IN ('specifying','in_procurement') AND r.is_demo=0",
            ['C210',true]=>"SELECT l.id,s.sample_code code,l.version FROM loans l JOIN samples s ON s.id=l.sample_id
                JOIN collections c ON c.id=s.collection_id WHERE l.status IN ('out','partially_returned') AND l.is_demo=0
                AND s.is_demo=0 AND s.status IN ('on_loan','partially_returned') AND c.is_demo=0 AND c.status='active'
                AND coalesce(l.actual_closed_date,'')=''",
            ['C210',false]=>"SELECT g.id,g.garment_code code,g.version FROM garments g JOIN clients c ON c.id=g.client_id
                WHERE g.status='active' AND g.is_demo=0 AND c.status='active' AND c.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        // Check uniqueness before applying the cursor or exact ID to prevent ambiguous rebindings.
        $query="SELECT id,code,code AS label,version FROM (
                SELECT *,COUNT(*) OVER(PARTITION BY code COLLATE NOCASE) n FROM ($sql)
            ) WHERE n=1 AND length(code) BETWEEN 1 AND 40 AND code NOT GLOB '*[^A-Z0-9_-]*'
            AND version>0 AND id".($exact?'=?':'>? ORDER BY id LIMIT 51');
        return self::read($db,$query,[$key]);
    }

    /** Called only after both hosts, grants, selections and mapping revisions were rechecked. */
    public static function project(PDO $db,string $id,array $left,array $context,callable $token): array
    {
        $source=$left['id'];
        $rows=match($id) {
            'C269'=>self::read($db,"SELECT COUNT(*) errors FROM issues i WHERE i.import_id=? AND i.status='open'
                AND i.severity='error' AND i.is_demo=0 AND i.is_internal=0 AND (i.staged_row_id IS NULL OR EXISTS (
                  SELECT 1 FROM staged_rows s WHERE s.id=i.staged_row_id AND s.import_id=i.import_id
                    AND s.status='active' AND s.is_internal=0 AND s.is_demo=0))",[$source]),
            'C035'=>self::read($db,"SELECT a.id,MAX(v.completed_date) service_date FROM arrays a
                JOIN sections s ON s.array_id=a.id AND s.site_id=a.site_id
                JOIN visits v ON v.id=s.visit_id AND v.site_id=a.site_id AND v.customer_id=a.customer_id
                JOIN sites p ON p.id=a.site_id AND p.customer_id=a.customer_id
                WHERE a.site_id=? AND a.schedule_status='active' AND s.section_status='cleaned' AND v.status='completed'
                AND v.completed_date<>'' AND a.is_demo=0 AND s.is_demo=0 AND v.is_demo=0
                GROUP BY a.id HAVING MAX(v.completed_date)=a.last_cleaned_date ORDER BY a.id LIMIT 51",[$source]),
            'C187'=>self::read($db,"SELECT a.current_stall_id stall FROM agreements a JOIN horses h ON h.id=a.horse_id
                JOIN moves m ON m.agreement_id=a.id AND m.horse_id=h.id AND m.to_stall_id=a.current_stall_id
                JOIN stalls s ON s.id=a.current_stall_id JOIN owners o ON o.id=a.owner_id AND o.id=h.owner_id
                WHERE h.id=? AND a.status='active' AND s.status='available' AND m.status='active' AND o.status='active'
                AND a.is_demo=0 AND s.is_demo=0 AND m.is_demo=0 AND o.is_demo=0 AND m.move_date>=a.start_date
                AND NOT EXISTS (SELECT 1 FROM agreements a2 WHERE a2.horse_id=h.id AND a2.status='active' AND a2.is_demo=0 AND a2.id<>a.id)
                AND NOT EXISTS (SELECT 1 FROM moves m2 WHERE m2.horse_id=h.id AND m2.status='active' AND m2.is_demo=0
                    AND m2.move_date>=m.move_date AND m2.id<>m.id) LIMIT 2",[$source]),
            'C259'=>self::read($db,'SELECT script_id,line_id,line_revision_no FROM takes WHERE id=?',[$source]),
            'C342'=>self::read($db,"SELECT id FROM listings WHERE operator_id=? AND status='active' AND is_demo=0
                AND needs_info_update=0 AND info_verified_at<>'' ORDER BY id LIMIT 51",[$source]),
            'C432'=>self::read($db,"SELECT s.id,s.provider_renewal_date FROM services s JOIN providers p ON p.id=s.provider_id
                WHERE s.client_id=? AND s.status='active' AND p.status='active' AND s.is_demo=0 AND p.is_demo=0
                ORDER BY s.id LIMIT 51",[$source]),
            'C041'=>self::read($db,"SELECT d.id drawing,r.id revision,MAX(i.issued_at) issued_at
                FROM drawings d JOIN revisions r ON r.id=d.current_revision_id AND r.drawing_id=d.id AND r.project_id=d.project_id
                JOIN issue_items it ON it.drawing_id=d.id AND it.revision_id=r.id JOIN issues i ON i.id=it.issue_id
                WHERE d.project_id=? AND d.status='active' AND d.is_demo=0 AND r.is_demo=0 AND it.is_demo=0
                AND i.project_id=d.project_id AND i.status='issued' AND i.is_demo=0 AND i.issued_at IS NOT NULL
                AND r.revision_code=d.current_revision_code COLLATE BINARY AND r.revision_code=it.revision_code_snapshot COLLATE BINARY
                GROUP BY d.id,r.id ORDER BY d.id LIMIT 51",[$source]),
            'C071'=>[['id'=>$source]],
            'C151'=>self::read($db,'SELECT zone_id FROM meters WHERE id=?',[$source]),
            'C174'=>self::read($db,"SELECT condition_grade,
                (i.status='available'
                 AND NOT EXISTS (SELECT 1 FROM holds h WHERE h.item_id=i.id AND h.status IN ('active','converted'))
                 AND NOT EXISTS (SELECT 1 FROM collections c WHERE c.item_id=i.id AND c.status IN ('requested','picked','collected'))
                ) available FROM items i WHERE id=?",[$source]),
            'C210'=>self::read($db,'SELECT sample_id,agreed_return_date FROM loans WHERE id=?',[$source]),
            default=>throw new PolicyFailure('unknown_contract',422),
        };
        $selected=$context['permitted_fields'];
        $bindings=[];
        foreach ($selected as $name) {
            $bindings[$name]=['origin'=>'source','class'=>match ($name) {
                'import_ref'=>'document','error_count'=>'count',
                'site_ref','stable_ref'=>'site','array_ref','horse_ref'=>'asset',
                'script_ref','line_ref','take_ref','operator_ref','listing_ref','client_ref','service_ref'=>'document',
                'service_date','renewal_date'=>'date',
                'drawing_ref','revision_ref','loan_ref','project_ref'=>'document','zone_ref'=>'site',
                'vehicle_ref','meter_ref'=>'asset','sample_ref','item_ref'=>'item','due_date'=>'date',
                'issued_at'=>'instant','unit'=>'unit','available_flag','condition_code'=>'status',
                default=>throw new PolicyFailure('unknown_field',422),
            }];
            if ($name==='condition_code') $bindings[$name]['values']=['excellent','good','fair','restoration'];
            if ($name==='unit') $bindings[$name]['values']=['L'];
            if ($name==='error_count') $bindings[$name]+=['min'=>0,'max'=>2147483647];
        }
        $contract=FieldContract::fromDesign(RouteCatalogue::entry($id),RouteCatalogue::types(),$bindings,$selected);
        $references=[];
        foreach (array_slice($rows,0,50) as $row) {
            $payload=match ($id) {
                'C269'=>['import_ref'=>$token('import',$source),'error_count'=>$row['errors']],
                'C035'=>['site_ref'=>$token('site',$source),'array_ref'=>$token('array',$row['id']),'service_date'=>$row['service_date']],
                'C187'=>['horse_ref'=>$token('horse',$source),'stable_ref'=>$token('stall',$row['stall'])],
                'C259'=>['script_ref'=>$token('script',$row['script_id']),'line_ref'=>$token('line',$row['line_id']),
                    'take_ref'=>$token('take',$source),'revision_ref'=>$token('revision',MiningContract::canonical([$row['line_id'],$row['line_revision_no']]))],
                'C342'=>['operator_ref'=>$token('operator',$source),'listing_ref'=>$token('listing',$row['id'])],
                'C432'=>['client_ref'=>$token('client',$source),'service_ref'=>$token('service',$row['id']),'renewal_date'=>$row['provider_renewal_date']],
                'C041'=>['drawing_ref'=>$token('drawing',$row['drawing']),'revision_ref'=>$token('revision',$row['revision']),
                    'project_ref'=>$token('project',$source),'issued_at'=>['value'=>$row['issued_at'],'zone'=>'UTC']],
                'C071'=>['vehicle_ref'=>$token('vehicle',$source)],
                'C151'=>['meter_ref'=>$token('meter',$source),'zone_ref'=>$token('zone',$row['zone_id']),'unit'=>'L'],
                'C174'=>['item_ref'=>$token('item',$source),'condition_code'=>$row['condition_grade'],'available_flag'=>$row['available']===1],
                'C210'=>['sample_ref'=>$token('sample',$row['sample_id']),'loan_ref'=>$token('loan',$source),'due_date'=>$row['agreed_return_date']],
            };
            $references[]=RoutePolicy::project($contract,'lookup',$context,$selected,$payload)['source'];
        }
        return ['partial'=>count($rows)>50,'references'=>$references];
    }
}
