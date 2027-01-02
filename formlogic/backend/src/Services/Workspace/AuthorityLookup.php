<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Reviewed single-site lookups. Each source remains the authority for its own records. */
final class AuthorityLookup
{
    // Archive identity and settings columns are fixed by the host, never by a submitted recipe.
    public const PACKS = [
        'testing'=>['fl-216-uat-release-decisions',ReviewedApps::VERSION['FL-216'],ReviewedApps::SCHEMA['FL-216'],ReviewedApps::HASH['FL-216'],'settings.workspace_name'],
        'imports'=>['fl-217-data-import-reconciliation',ReviewedApps::VERSION['FL-217'],ReviewedApps::SCHEMA['FL-217'],ReviewedApps::HASH['FL-217'],'settings.practice_name'],
        'cleaning'=>['fl-019-solar-panel-cleaning',ReviewedApps::VERSION['FL-019'],ReviewedApps::SCHEMA['FL-019'],ReviewedApps::HASH['FL-019'], 'settings.business_name'],
        'travel'=>['fl-064-travel-agent-itinerary',ReviewedApps::VERSION['FL-064'],ReviewedApps::SCHEMA['FL-064'],ReviewedApps::HASH['FL-064'], 'settings.agency_name'],
        'referrals'=>['fl-069-visitor-centre-referrals',ReviewedApps::VERSION['FL-069'],ReviewedApps::SCHEMA['FL-069'],ReviewedApps::HASH['FL-069'], 'settings.centre_name'],
        'solar'=>['fl-127-solar-installation-enquiries',ReviewedApps::VERSION['FL-127'],ReviewedApps::SCHEMA['FL-127'],ReviewedApps::HASH['FL-127'], 'settings.company_name'],
        'riding'=>['fl-133-horse-riding-lessons',ReviewedApps::VERSION['FL-133'],ReviewedApps::SCHEMA['FL-133'],ReviewedApps::HASH['FL-133'], 'settings.school_name'],
        'boarding'=>['fl-136-equestrian-stable-boarding',ReviewedApps::VERSION['FL-136'],ReviewedApps::SCHEMA['FL-136'],ReviewedApps::HASH['FL-136'], 'settings.facility_name'],
        'voice'=>['fl-207-voiceover-script-pickups',ReviewedApps::VERSION['FL-207'],ReviewedApps::SCHEMA['FL-207'],ReviewedApps::HASH['FL-207'], 'settings.studio_name'],
        'recording'=>['fl-210-recording-studio-mixes',ReviewedApps::VERSION['FL-210'],ReviewedApps::SCHEMA['FL-210'],ReviewedApps::HASH['FL-210'], 'app_settings.studio_name'],
        'support'=>['fl-211-it-support-retainers',ReviewedApps::VERSION['FL-211'],ReviewedApps::SCHEMA['FL-211'],ReviewedApps::HASH['FL-211'], 'settings.provider_name'],
        'hosting'=>['fl-212-domain-hosting-renewals',ReviewedApps::VERSION['FL-212'],ReviewedApps::SCHEMA['FL-212'],ReviewedApps::HASH['FL-212'], 'app_settings.agency_name'],
        'builder'=>['fl-021-builder-selections',ReviewedApps::VERSION['FL-021'],ReviewedApps::SCHEMA['FL-021'],ReviewedApps::HASH['FL-021'], 'settings.business_name'],
        'drawing'=>['fl-022-architectural-drawing-register',ReviewedApps::VERSION['FL-022'],ReviewedApps::SCHEMA['FL-022'],ReviewedApps::HASH['FL-022'], 'settings.practice_name'],
        'tyre'=>['fl-042-tyre-storage-changeovers',ReviewedApps::VERSION['FL-042'],ReviewedApps::SCHEMA['FL-042'],ReviewedApps::HASH['FL-042'], 'settings.business_name'],
        'irrigation'=>['fl-109-irrigation-water-usage',ReviewedApps::VERSION['FL-109'],ReviewedApps::SCHEMA['FL-109'],ReviewedApps::HASH['FL-109'], 'app_settings.property_name'],
        'salvage'=>['fl-123-reusable-building-salvage',ReviewedApps::VERSION['FL-123'],ReviewedApps::SCHEMA['FL-123'],ReviewedApps::HASH['FL-123'], 'settings.yard_name'],
        'utility'=>['fl-128-commercial-utility-meters',ReviewedApps::VERSION['FL-128'],ReviewedApps::SCHEMA['FL-128'],ReviewedApps::HASH['FL-128'], 'settings.site_name'],
        'wardrobe'=>['fl-156-personal-styling-wardrobe',ReviewedApps::VERSION['FL-156'],ReviewedApps::SCHEMA['FL-156'],ReviewedApps::HASH['FL-156'], 'settings.studio_name'],
        'samples'=>['fl-159-fashion-sample-loans',ReviewedApps::VERSION['FL-159'],ReviewedApps::SCHEMA['FL-159'],ReviewedApps::HASH['FL-159'], 'app_settings.showroom_name'],
        'furniture'=>['fl-228-interior-furniture-procurement',ReviewedApps::VERSION['FL-228'],ReviewedApps::SCHEMA['FL-228'],ReviewedApps::HASH['FL-228'], 'settings.studio_name'],
        'pool'=>['fl-239-work-vehicle-pool',ReviewedApps::VERSION['FL-239'],ReviewedApps::SCHEMA['FL-239'],ReviewedApps::HASH['FL-239'], 'settings.default_depot'],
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
