<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Explicit suite trials. Only pinned, read-only comparisons, never stock or release commands. */
trait SupplementalLookups
{
    public const PACKS=DecisionLookups::PACKS+[
        // FL-080 and FL-192 retain the exact site column from RequestCatalogue.
        // Enabling the lookup must not move an existing cup-return membership.
        'FL-178'=>['family'=>'FL-178','slug'=>'fl-178-bowling-league-standings','manifest'=>'fl-178-bowling-league-standings',
            'version'=>ReviewedApps::VERSION['FL-178'],'schema'=>ReviewedApps::SCHEMA['FL-178'],'hash'=>ReviewedApps::HASH['FL-178'],'settings'=>'settings','site'=>'centre_name'],
        'FL-171'=>['family'=>'FL-171','slug'=>'fl-171-sports-team-fixtures','manifest'=>'fl-171-sports-team-fixtures',
            'version'=>ReviewedApps::VERSION['FL-171'],'schema'=>ReviewedApps::SCHEMA['FL-171'],'hash'=>ReviewedApps::HASH['FL-171'],'settings'=>'settings','site'=>'club_name'],
        'FL-096'=>['family'=>'FL-096','slug'=>'fl-096-packaging-label-version-control','manifest'=>'fl-096-packaging-label-version-control',
            'version'=>ReviewedApps::VERSION['FL-096'],'schema'=>ReviewedApps::SCHEMA['FL-096'],'hash'=>ReviewedApps::HASH['FL-096'],'settings'=>'settings','site'=>'company_name'],
        'FL-091'=>['family'=>'FL-091','slug'=>'fl-091-factory-work-orders-routing','manifest'=>'fl-091-factory-work-orders-routing',
            'version'=>ReviewedApps::VERSION['FL-091'],'schema'=>ReviewedApps::SCHEMA['FL-091'],'hash'=>ReviewedApps::HASH['FL-091'],'settings'=>'app_settings','site'=>'site_name'],
        'FL-098'=>['family'=>'FL-098','slug'=>'fl-098-warehouse-picking-replenishment','manifest'=>'fl-098-warehouse-picking-replenishment',
            'version'=>ReviewedApps::VERSION['FL-098'],'schema'=>ReviewedApps::SCHEMA['FL-098'],'hash'=>ReviewedApps::HASH['FL-098'],'settings'=>'settings','site'=>'location_name'],
        'FL-229'=>['family'=>'FL-229','slug'=>'fl-229-tender-response-coordination','manifest'=>'fl-229-tender-response-coordination',
            'version'=>ReviewedApps::VERSION['FL-229'],'schema'=>ReviewedApps::SCHEMA['FL-229'],'hash'=>ReviewedApps::HASH['FL-229'],'settings'=>'settings','site'=>'practice_name'],
        'FL-073'=>['family'=>'FL-073','slug'=>'fl-073-coffee-roastery-batches','manifest'=>'fl-073-coffee-roastery-batches',
            'version'=>ReviewedApps::VERSION['FL-073'],'schema'=>ReviewedApps::SCHEMA['FL-073'],'hash'=>ReviewedApps::HASH['FL-073'],'settings'=>'settings','site'=>'roastery_name'],
        'FL-101'=>['family'=>'FL-101','slug'=>'fl-101-plant-nursery-propagation','manifest'=>'fl-101-plant-nursery-propagation',
            'version'=>ReviewedApps::VERSION['FL-101'],'schema'=>ReviewedApps::SCHEMA['FL-101'],'hash'=>ReviewedApps::HASH['FL-101'],'settings'=>'settings','site'=>'nursery_name'],
        'FL-129'=>['family'=>'FL-129','slug'=>'fl-129-habitat-restoration-monitoring','manifest'=>'fl-129-habitat-restoration-monitoring',
            'version'=>ReviewedApps::VERSION['FL-129'],'schema'=>ReviewedApps::SCHEMA['FL-129'],'hash'=>ReviewedApps::HASH['FL-129'],'settings'=>'app_settings','site'=>'organisation_name'],
    ];

    private const EXTRA=DecisionLookups::ROUTES+[
        'C121'=>['FL-080','FL-192','stations','pitches','Active cup return kiosk','Pitch at the same event and zone','location_ref',
            'Compare a return kiosk with a local pitch at the same event. No opening hours or money exchanged.'],
        'C138'=>['FL-096','FL-094','releases','runs','Current label release and variant','Planned production run','run_ref',
            'Check the approved label for the same variant. Printing and production release require separate approval.'],
        'C142'=>['FL-100','FL-091','holds','operations','Active gauge hold','Manufacturing operation','operation_ref',
            'Check an active hold. The source records a date only, so no effective time is shared. This cannot release a gauge.'],
        'C180'=>['FL-129','FL-101','plantings','forecasts','Original recorded planting','Scheduled nursery maturity forecast','forecast_ref',
            'Compare recorded stems for the same species code. No forecast changes.'],
        'C229'=>['FL-178','FL-171','fixtures','fixtures','Scheduled bowling fixture','Matching team fixture and local venue','venue_ref',
            'Compare one scheduled bowling fixture with the local home or away fixture at the same time. Venue details stay local.'],
        'C315'=>['FL-022','FL-229','drawings','attachments','Current drawing issued for tender','Approved tender attachment','attachment_ref',
            'Compare the approved tender revision by checksum. The drawing and file details remain private.'],
        'C345'=>['FL-073','FL-098','bags','balances','Packed roast, bag size and grind','Warehouse item in grams','balance_ref',
            'Check remaining packed grams after reservations and dispatches. No stock movement.'],
        'C358'=>['FL-094','FL-098','lots','balances','Direct input lot and unit','Warehouse item and unit','product_ref',
            'Check remaining lot quantity in the same unit to three decimal places. No stock posting.'],
        'C363'=>['FL-101','FL-098','batches','balances','Saleable nursery batch','Warehouse item in individual plants','balance_ref',
            'Check saleable plants after recorded counts and dispatches. No allocation or transfer.'],
    ];
    private const LEDGER=['C134','C138','C142','C345','C358','C363'];
    private const ZONED=['C134','C167','C305','C413','C121','C138','C180','C229','C315','C345','C358'];

    public static function available(): bool
    {
        return SuiteFlags::extraLookups();
    }

    public static function supplementalRecipes(): array
    {
        static $recipes;
        if ($recipes===null) {
            $recipes=self::buildRecipes(self::EXTRA);
            $recipes['C305']['source']='party';
            $recipes['C305']['destination']='hall';
            $recipes['C435']['source']='testing';
            $recipes['C435']['destination']='imports';
        }
        return $recipes+PrivateLookup::recipes();
    }

    public static function supplemental(string $id): bool
    {
        return isset(self::EXTRA[$id]) || (PrivateLookup::available() && isset(PrivateLookup::ROUTES[$id]));
    }

    public static function consent(string $id,array $in): array
    {
        PolicyFailure::check(self::available() && self::supplemental($id),'unknown_contract',422);
        if (isset(PrivateLookup::ROUTES[$id])) return PrivateLookup::consent($id,$in);
        $consent=[];
        if (in_array($id,self::LEDGER,true)) {
            PolicyFailure::check(($in['checkPeriodConfirmed']??null)===true,'period_confirmation_required',422);
            $consent['checkPeriodConfirmed']=true;
        }
        if (in_array($id,self::ZONED,true)) {
            PolicyFailure::check(in_array($in['zone']??null,\DateTimeZone::listIdentifiers(),true),'invalid_zone',422);
            $consent['zone']=$in['zone'];
        }
        if (isset(DecisionLookups::ROUTES[$id])) $consent+=DecisionLookups::consent($id,$in);
        return $consent;
    }

    private static function query(string $id,bool $source): string
    {
        PolicyFailure::check(self::available() && self::supplemental($id),'unknown_contract',422);
        if (isset(PrivateLookup::ROUTES[$id])) return PrivateLookup::query($id,$source);
        if (isset(DecisionLookups::ROUTES[$id])) return DecisionLookups::query($id,$source);
        if (!$source && in_array($id,['C345','C358','C363'],true)) {
            return "SELECT b.id,b.version,k.id sku,k.version skuVersion,k.uom unit,k.sku_code||' / '||n.bin_code||' / '||k.uom code
                FROM balances b JOIN bins n ON n.id=b.bin_id JOIN skus k ON k.id=b.sku_id
                WHERE n.status='active' AND k.status='active' AND k.is_demo=0 AND n.is_demo=0 AND b.is_demo=0";
        }
        return match([$id,$source]) {
            ['C121',true]=>"SELECT s.id,s.version,s.station_code||' / '||s.zone_location code,
                e.event_name festival,e.location_name venue,e.version settingsVersion FROM stations s CROSS JOIN settings e
                WHERE s.station_type='return_kiosk' AND s.status='active' AND s.zone_location<>'' AND s.is_demo=0
                AND e.setup_completed=1 AND trim(e.event_name)<>'' AND trim(e.location_name)<>''",
            ['C121',false]=>"SELECT p.id,p.version,e.event_code||' / '||p.pitch_code||' / '||p.zone_code code,
                e.title festival,e.venue_name venue,e.version eventVersion FROM pitches p JOIN events e ON e.id=p.event_id
                WHERE p.status='active' AND e.status IN ('open','allocated') AND p.is_demo=0 AND e.is_demo=0",
            ['C138',true]=>"SELECT q.id,q.version,v.variant_sku sku,q.release_ref||' / '||v.variant_sku||' / '||r.revision_code code
                FROM releases q JOIN labels l ON l.id=q.label_id AND l.product_id=q.product_id AND l.variant_id=q.variant_id
                JOIN variants v ON v.id=l.variant_id AND v.product_id=l.product_id JOIN products p ON p.id=l.product_id
                JOIN revisions r ON r.id=q.revision_id AND r.label_id=l.id
                WHERE q.status IN ('queued','printed') AND l.current_approved_revision_id=r.id
                AND r.status='approved' AND l.status='active' AND v.status='active' AND p.status='active'
                AND q.language_code_snapshot=l.language_code AND q.size_code_snapshot=l.size_code AND v.size_code=l.size_code
                AND v.variant_sku<>'' AND q.is_demo=0 AND l.is_demo=0 AND r.is_demo=0 AND p.is_demo=0 AND v.is_demo=0",
            ['C138',false]=>"SELECT id,version,product_sku sku,run_code||' / '||product_sku code
                FROM runs WHERE status='planned' AND is_demo=0 AND product_sku<>''",
            ['C142',true]=>"SELECT h.id,h.version,g.gauge_code||' / '||h.hold_code code FROM holds h
                JOIN gauges g ON g.id=h.gauge_id AND g.active_hold_id=h.id
                WHERE h.status='active' AND g.status='on_hold' AND h.is_demo=0 AND g.is_demo=0",
            ['C142',false]=>"SELECT o.id,o.version,p.sku||' / '||w.centre_code||' / '||o.seq_no code
                FROM operations o JOIN products p ON p.id=o.product_id JOIN work_centres w ON w.id=o.work_centre_id
                WHERE o.status='active' AND p.status='active' AND w.status='active' AND o.is_demo=0 AND p.is_demo=0 AND w.is_demo=0",
            ['C180',true]=>"SELECT p.id,c.version,p.planting_code||' / '||s.species_code code FROM plantings p
                JOIN cohorts c ON c.id=p.cohort_id AND c.species_id=p.species_id JOIN species s ON s.id=p.species_id
                WHERE p.status='recorded' AND p.planting_type='original' AND c.status='active' AND s.status='active'
                AND p.is_demo=0 AND c.is_demo=0 AND s.is_demo=0",
            ['C180',false]=>"SELECT f.id,f.version,v.variety_code||' / '||b.batch_code||' / '||f.target_date code
                FROM forecasts f JOIN batches b ON b.id=f.batch_id JOIN varieties v ON v.id=b.variety_id AND v.id=f.variety_id
                WHERE f.status='scheduled' AND f.milestone_type='saleable_maturity' AND b.stage NOT IN ('cancelled','depleted') AND v.status='active'
                AND f.is_demo=0 AND b.is_demo=0 AND v.is_demo=0",
            ['C229',true]=>"SELECT f.id,f.version,f.fixture_code||' / '||h.team_code||' v '||a.team_code code,
                f.match_date day,f.start_time kickoff,h.team_code homeCode,a.team_code awayCode,h.id homeId,a.id awayId,
                h.version homeVersion,a.version awayVersion,s.version seasonVersion FROM fixtures f
                JOIN seasons s ON s.id=f.season_id JOIN teams h ON h.id=f.home_team_id AND h.season_id=s.id
                JOIN teams a ON a.id=f.away_team_id AND a.season_id=s.id
                WHERE f.status='scheduled' AND f.has_dispute=0 AND h.id<>a.id AND h.status='active' AND a.status='active'
                AND s.status='active' AND f.match_date BETWEEN s.start_date AND s.end_date
                AND f.is_demo=0 AND h.is_demo=0 AND a.is_demo=0 AND s.is_demo=0",
            ['C229',false]=>"SELECT f.id,f.version,f.fixture_code||' / '||t.team_code||CASE f.is_home WHEN 1 THEN ' / home' ELSE ' / away' END code,
                f.fixture_date day,f.kickoff_time kickoff,t.team_code teamCode,t.version teamVersion,f.is_home home
                FROM fixtures f JOIN teams t ON t.id=f.team_id WHERE f.status='scheduled' AND t.status='active'
                AND f.is_home IN (0,1) AND trim(f.venue_name)<>'' AND f.is_demo=0 AND t.is_demo=0",
            ['C315',true]=>"SELECT d.id,d.version,d.current_revision_id revision,d.sheet_number||' / '||d.current_revision_code code
                FROM drawings d JOIN projects p ON p.id=d.project_id WHERE d.status='active' AND p.status='active'
                AND d.is_demo=0 AND p.is_demo=0 AND d.current_revision_id<>'' AND EXISTS
                (SELECT 1 FROM issue_items j JOIN issues i ON i.id=j.issue_id WHERE j.revision_id=d.current_revision_id
                AND j.drawing_id=d.id AND i.project_id=p.id AND i.status='issued' AND i.purpose='for_tender'
                AND i.is_demo=0 AND j.is_demo=0 AND i.issued_at<>'')",
            ['C315',false]=>"SELECT a.id,a.version,a.attachment_code||' / '||a.revision_no code FROM attachments a
                JOIN requirements r ON r.id=a.requirement_id AND r.tender_id=a.tender_id JOIN tenders t ON t.id=r.tender_id
                WHERE a.approval_status='approved' AND r.approved_attachment_id=a.id AND r.status='approved'
                AND t.status IN ('in_progress','in_review','ready_to_submit') AND a.is_internal=0 AND r.is_internal=0
                AND a.is_demo=0 AND r.is_demo=0 AND t.is_demo=0 AND COALESCE(a.superseded_at,'')=''",
            ['C345',true]=>"SELECT p.id,l.id lot,l.version,p.version bagVersion,r.version roastVersion,
                p.pack_code||' / '||p.bag_weight_grams||' g / '||p.grind_type code
                FROM bags p JOIN roasts r ON p.roast_id=r.id JOIN lots l ON l.id=r.lot_id JOIN blends m ON m.id=r.blend_id
                WHERE p.status='packed' AND r.status IN ('packing','closed') AND m.status='active'
                AND p.is_demo=0 AND l.is_demo=0 AND r.is_demo=0 AND m.is_demo=0",
            ['C358',true]=>"SELECT id,version,unit,lot_code||' / '||unit code FROM lots WHERE status='active' AND is_demo=0",
            ['C363',true]=>"SELECT b.id,b.version,b.batch_code||' / '||v.variety_code code FROM batches b
                JOIN varieties v ON v.id=b.variety_id WHERE b.stage='saleable' AND v.status='active'
                AND b.is_demo=0 AND v.is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function fixture(NativeAppService $native,array $p,array $c): array
    {
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $side=$to['home']===1?'home':'away';
        PolicyFailure::check($from[$side.'Code']===$to['teamCode'] && $from['day']===$to['day']
            && $from['day']>=$c['as_of'] && $from['kickoff']===$to['kickoff'],'unmapped_record',409);
        $c['team']=$from[$side.'Id'];
        $c['mapped_record']=$from['id'];
        // The local fixture owns its venue. No lane, address or team contact is transferred.
        $c['local']['venue_ref']=['value'=>$to['id'],'authority'=>$c['destination_install'],'revision'=>$to['version']];
        $c['local_revisions']['venue_ref']=$to['version'];
        [$facts]=(new SpecialistReader($native))->read('C229','lookup',$c,$p['selection']['fields']);
        $scope=['C229',$c['source_install'],$c['destination_install'],$p['revision'],$from['id'],$to['id']];
        $token=static fn(string $key,string $value)=>hash_hmac('sha256',MiningContract::canonical([$scope,$key,$value]),$c['reference_key']);
        foreach (['fixture_ref','team_ref'] as $key) $facts[$key]=$token($key,$facts[$key]);
        $digest=$token('fixture',MiningContract::canonical([$p['map'],$facts]));
        if (isset($c['expected_digest'])) PolicyFailure::check($digest===$c['expected_digest'],'stale_preview',409);
        return ['source'=>$facts,'digest'=>$digest,'sourceVersion'=>$c['version']];
    }

    private static function comparison(NativeAppService $native,array $p,array $c): array
    {
        $id=$p['recipe'];
        $consent=self::consent($id,$p);
        $from=$p['map']['source'];
        $to=$p['map']['destination'];
        $c['zone']=$consent['zone']??'UTC';
        $c['as_of']=(new \DateTimeImmutable('now',new \DateTimeZone($c['zone'])))->format('Y-m-d');
        if (isset(PrivateLookup::ROUTES[$id])) return PrivateLookup::read($native,$p,$c);
        if ($id==='C435') return ValidationApproval::read($native,$p,$c,$consent);
        if ($id==='C229') return self::fixture($native,$p,$c);
        if ($id==='C121') {
            PolicyFailure::check($from['festivalKey']===$to['festivalKey'],'missing_mapping',409);
            $c['local']['location_ref']=['value'=>$to['id'],'authority'=>$c['destination_install'],'revision'=>$to['version']];
            $c['local_revisions']['location_ref']=$to['version'];
        }
        if (in_array($id,['C134','C138'],true)) PolicyFailure::check($from['sku']===$to['sku'],'missing_mapping',409);
        if (isset($consent['checkPeriodConfirmed'])) {
            // Each pair is selected explicitly. The host serialises competing authority
            // for the same target and verifies the approved mapping before each lookup.
            $c['grants'][]='ledger';
            $c['item_resolved']=$p['factoryMatch'] && $from['id']!=='' && $to['id']!=='';
            $c['duplicates_checked']=$c['mapping_verified'];
            $c['period_open']=$consent['checkPeriodConfirmed'];
            $c['unit']=match ($id) {
                'C345'=>'g','C134','C358'=>$from['unit'],'C363'=>'each',default=>'reference',
            };
            $c['unit_resolved']=in_array($id,['C138','C142'],true) || ($c['unit']!=='' && $c['unit']===$to['unit']);
            PolicyFailure::check($c['unit_resolved'],'unit_mismatch',409);
        }
        $fields=$p['selection']['fields'];
        if ($id==='C134') {
            $c['effective_on_release']=$consent['effectiveOnRelease'];
            return (new FactoryReader($native))->read($id,'lookup',$c,$fields);
        }
        if (in_array($id,['C138','C142'],true)) {
            $c['suite_comparison']=true;
            return (new FactoryReader($native))->read($id,'lookup',$c,$fields);
        }
        if ($id==='C345') $c['record']=$from['lot'];
        $binding=array_intersect_key($c,array_flip(['route','source_install','destination_install','source_business','source_site','record','version']));
        $binding+=['approved'=>$p['factoryMatch'],'target'=>$to['id'],'target_version'=>$to['version'],'revision'=>$p['revision']];
        if ($id==='C180') $binding['unit']='stems';
        if ($id==='C315') $binding['approved_revision']=$from['revision'];
        if ($id==='C345') $binding+=['related'=>$from['id'],'related_version'=>$from['bagVersion'],'roast_version'=>$from['roastVersion']];
        if (isset($to['sku'])) $binding['sku']=$to['sku'];
        if ($id==='C358') {
            $c['local']['product_ref']=['value'=>$to['sku'],'authority'=>$c['destination_install'],'revision'=>$to['skuVersion']];
            $c['local_revisions']['product_ref']=$to['skuVersion'];
        }
        if (isset($consent['approveCalendar'])) {
            $c['approved_calendar']=DecisionLookups::calendar($binding,$consent,$p);
            if ($id==='C305') {
                $c['local']['space_ref']=['value'=>$to['space'],'authority'=>$c['destination_install'],'revision'=>$to['spaceVersion']];
                $c['local_revisions']['space_ref']=$to['spaceVersion'];
            }
        }
        $c['binding']=$binding;
        $c['requesting_install']=$c['destination_install'];
        $c['single_site']=$p['confirmedSite']===$c['source_site'] && $p['confirmedSite']===$c['destination_site'];
        $view=(new ScopedLookupReader($native))->read($id,'lookup',$c,$fields);
        return ['source'=>$view['fields'],'digest'=>$view['digest'],'sourceVersion'=>$c['version']];
    }
}
