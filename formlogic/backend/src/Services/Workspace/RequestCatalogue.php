<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Only explicitly registered requests can use the host review inbox. */
final class RequestCatalogue
{
    private const TARGETS=[
        'sailing_ref'=>"SELECT s.id,s.version,s.sailing_code code FROM sailings s JOIN vessels v ON v.id=s.vessel_id
            WHERE s.status='open' AND s.weather_status='clear' AND s.booking_mode='shared_seats'
            AND v.status='active' AND s.is_demo=0 AND v.is_demo=0",
        'room_ref'=>"SELECT id,version,room_code code FROM rooms WHERE status='operational' AND is_demo=0",
        'furnishing'=>"SELECT p.id,p.version,r.room_code||' / '||p.product_code code,r.id room,r.version roomVersion
            FROM products p JOIN rooms r ON r.id=p.room_id
            WHERE p.unit_label='each' AND p.status='options_open' AND r.status='specifying'
            AND p.is_demo=0 AND r.is_demo=0 AND p.is_internal=0",
        'room'=>"SELECT id,version,room_code code FROM rooms WHERE status='operational' AND is_demo=0",
        'release'=>"SELECT r.id,r.version,r.release_code code FROM releases r JOIN sites s ON s.id=r.site_id
            WHERE r.status='draft' AND s.status='active' AND r.is_demo=0 AND s.is_demo=0",
        'checklist_ref'=>"SELECT t.id,t.version,t.template_code||' · '||v.version_code code,v.id publication,v.version publicationVersion
            FROM templates t JOIN branches b ON b.id=t.branch_id JOIN versions v ON v.id=t.active_version_id AND v.template_id=t.id
            WHERE v.version_no=t.current_version_no AND t.status='active' AND b.status='active' AND v.status='published'
            AND v.is_locked=1 AND v.item_count>0 AND t.is_demo=0 AND b.is_demo=0 AND v.is_demo=0
            AND t.is_internal=0 AND b.is_internal=0 AND v.is_internal=0",
        'departure_ref'=>"SELECT id,version,departure_code code FROM departures WHERE status='scheduled' AND is_demo=0",
        'station_ref'=>"SELECT id,version,space_code code FROM spaces WHERE status='active' AND space_type='nail_station' AND is_demo=0",
        'space_ref'=>"SELECT id,version,space_code code FROM spaces WHERE status='active' AND is_demo=0",
        'role_ref'=>"SELECT id,version,skill_code code FROM skills WHERE status='active' AND category='role' AND is_demo=0",
    ];

    private static function pickers(): array
    {
        static $data;
        return $data??=ServiceReminder::catalogue(json_decode((string)file_get_contents(dirname(__DIR__,3).'/resources/workspace/request-pickers.v1.json'),
            true,16,JSON_THROW_ON_ERROR));
    }

    public static function pack(string $code): array
    {
        if (SuiteFlags::reviewInbox() && isset(DutyReview::packs()[$code])) return DutyReview::packs()[$code];
        if ($code==='FL-097' && HireInbox::supports('C002')) return HireInbox::MACHINE;
        if (isset(PickupReview::PACKS[$code]) && PickupReview::available()) return PickupReview::PACKS[$code];
        if (FactoryLookup::available() && isset(FactoryLookup::PACKS[$code])) return FactoryLookup::PACKS[$code];
        return self::packs()[$code]??[];
    }

    /** Cache declarations only. Grants, installed versions and selected records are always read live. */
    private static function gates(): array
    {
        return [SuiteFlags::reviewInbox(),SuiteFlags::extraLookups(),SuiteFlags::privateLookups(),PickupReview::available(),
            SuiteFlags::financeReview(),SuiteFlags::assetReview(),SuiteFlags::serviceReview(),SuiteFlags::mediaReview(),SuiteFlags::sourcingReview(),SuiteFlags::supplementalReview(),SuiteFlags::releaseReview(),SuiteFlags::rosterReview()];
    }

    private static function packs(): array
    {
        static $cache,$profile;
        $current=self::gates();
        if ($profile===$current) return $cache;
        // Always prefer an established pack's identity and site key across gates.
        $packs=self::pickers()['apps'];
        if (HireInbox::supports('C002')) $packs['FL-097']=HireInbox::MACHINE;
        if (PickupReview::available()) $packs+=PickupReview::PACKS;
        if (FactoryLookup::available()) $packs+=FactoryLookup::PACKS;
        if (SuiteFlags::reviewInbox()) $packs+=DutyReview::packs()+SupplyInbox::packs()+SlotInbox::packs();
        if (PrivateLookup::available()) $packs+=PrivateLookup::PACKS;
        if (MembershipInbox::available()) $packs+=MembershipInbox::packs()+PrivateSupportInbox::packs();
        if (VacancyInbox::available()) $packs+=VacancyInbox::packs();
        if (HandoffInbox::available()) $packs+=HandoffInbox::packs();
        if (SuiteFlags::financeReview()) $packs+=FinanceInbox::packs();
        if (SuiteFlags::assetReview()) $packs+=AssetInbox::packs();
        if (SuiteFlags::rosterReview()) $packs+=RosterInbox::packs();
        if (SuiteFlags::serviceReview()) $packs+=ServiceInbox::packs();
        if (SuiteFlags::mediaReview()) $packs+=MediaInbox::packs();
        if (SuiteFlags::sourcingReview()) $packs+=SourcingInbox::packs();
        if (SuiteFlags::supplementalReview()) $packs+=SupplementalInbox::packs();
        if (SuiteFlags::releaseReview()) $packs+=ReleaseInbox::packs();
        $profile=$current;
        return $cache=$packs;
    }

    public static function identity(array $manifest,?string $app): ?string
    {
        if (($manifest['backend']['runtime']??null)!=='php' || array_key_exists('workspace',$manifest)) return null;
        $packs=self::packs();
        foreach ($packs as $code=>$pack) {
            if ($pack['family']!==$code) continue; // Older families retain their existing version gates.
            $declared=$manifest['id']??null;
            $matches=$pack['manifest']!==null ? $declared===$pack['manifest']
                : ($manifest['slug']??null)===$pack['slug'] && ($app===null
                    ? !array_key_exists('id',$manifest) : $app!=='' && $declared==='formlogic.app.'.$app);
            // The lot-directory UI update kept the existing v2 schema and reviewed backend.
            $version = $code==='FL-052' && ($manifest['version']??null)==='1.0.1' ? '1.0.1' : $pack['version'];
            if ($matches && ($manifest['version']??null)===$version
                && ($manifest['databases'][0]['schemaVersion']??null)===$pack['schema']) return $code;
        }
        return null;
    }

    public static function siteSql(string $code): string
    {
        $pack=self::pack($code);
        PolicyFailure::check($pack!==[] && $pack['family']===$code,'incompatible_package',409);
        return "SELECT {$pack['site']} AS site,setup_completed FROM {$pack['settings']}";
    }

    public static function supports(string $id): bool
    {
        if (MatchedInbox::supports($id)) return true;
        if ($id==='X002') return PickupReview::available();
        return isset(self::pickers()['routes'][$id]);
    }

    public static function plan(string $id): array
    {
        PolicyFailure::check(self::supports($id),'unknown_contract',422);
        if (RosterInbox::supports($id)) return ['source'=>RosterInbox::PLANS[$id][0],'destination'=>RosterInbox::PLANS[$id][1],
            'reader'=>'RosterInbox','local'=>null];
        if (ServiceInbox::supports($id)) return ['source'=>ServiceInbox::PLANS[$id][0],'destination'=>ServiceInbox::PLANS[$id][1],
            'reader'=>'ServiceInbox','local'=>null];
        if (MediaInbox::supports($id)) return ['source'=>MediaInbox::PLANS[$id][0],'destination'=>MediaInbox::PLANS[$id][1],
            'reader'=>'MediaInbox','local'=>null];
        if (SourcingInbox::supports($id)) return ['source'=>SourcingInbox::PLANS[$id][0],'destination'=>SourcingInbox::PLANS[$id][1],
            'reader'=>'SourcingInbox','local'=>null];
        if (SupplementalInbox::supports($id)) return ['source'=>SupplementalInbox::PLANS[$id][0],'destination'=>SupplementalInbox::PLANS[$id][1],
            'reader'=>'SupplementalInbox','local'=>null];
        if (ReleaseInbox::supports($id)) return ['source'=>ReleaseInbox::PLANS[$id][0],'destination'=>ReleaseInbox::PLANS[$id][1],
            'reader'=>'ReleaseInbox','local'=>null];
        if (FinanceInbox::supports($id)) return ['source'=>FinanceInbox::PLANS[$id][0],'destination'=>FinanceInbox::PLANS[$id][1],
            'reader'=>'FinanceInbox','local'=>null];
        if (AssetInbox::supports($id)) return ['source'=>AssetInbox::PLANS[$id][0],'destination'=>AssetInbox::PLANS[$id][1],
            'reader'=>'AssetInbox','local'=>null];
        if (HandoffInbox::supports($id)) return ['source'=>HandoffInbox::PLANS[$id][0],'destination'=>HandoffInbox::PLANS[$id][1],
            'reader'=>'HandoffInbox','local'=>null];
        if (VacancyInbox::supports($id)) return ['source'=>VacancyInbox::PLANS[$id][0],'destination'=>'FL-245',
            'reader'=>'VacancyInbox','local'=>null];
        if (isset(SupplyInbox::PLANS[$id])) return ['source'=>SupplyInbox::PLANS[$id][0],'destination'=>SupplyInbox::PLANS[$id][1],'reader'=>'SupplyInbox','local'=>null];
        if (isset(PrivateSupportInbox::PLANS[$id])) return ['source'=>PrivateSupportInbox::PLANS[$id][0],
            'destination'=>PrivateSupportInbox::PLANS[$id][1],'reader'=>'SupportReader','local'=>null];
        if (isset(MembershipInbox::PLANS[$id])) return ['source'=>'FL-181','destination'=>MembershipInbox::PLANS[$id][0],
            'reader'=>'MembershipInbox','local'=>null];
        if (isset(SlotInbox::PLANS[$id])) return ['source'=>SlotInbox::PLANS[$id][0],'destination'=>SlotInbox::PLANS[$id][1],
            'reader'=>'SlotInbox','local'=>null];
        if (isset(DutyReview::PLANS[$id])) return ['source'=>DutyReview::PLANS[$id][0],'destination'=>'FL-182',
            'reader'=>'DutyReview','local'=>null];
        if (HireInbox::supports($id)) return ['source'=>'FL-001','destination'=>$id==='C002'?'FL-097':'FL-033',
            'reader'=>'DispatchReader','local'=>null];
        if ($id==='X002') return PickupReview::PLAN;
        return self::pickers()['routes'][$id];
    }

    public static function recipes(): array
    {
        static $cache,$profile;
        $current=self::gates();
        if ($profile===$current) return $cache;
        $base=self::standardRecipes();
        if (SuiteFlags::rosterReview()) {
            foreach (RosterInbox::PLANS as $id=>$_) if (RosterInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::serviceReview()) {
            foreach (ServiceInbox::PLANS as $id=>$_) if (ServiceInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::mediaReview()) {
            foreach (MediaInbox::PLANS as $id=>$_) if (MediaInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::sourcingReview()) {
            foreach (SourcingInbox::PLANS as $id=>$_) if (SourcingInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::supplementalReview()) {
            foreach (SupplementalInbox::PLANS as $id=>$_) if (SupplementalInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::releaseReview()) {
            foreach (ReleaseInbox::PLANS as $id=>$_) if (ReleaseInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::financeReview()) {
            foreach (FinanceInbox::PLANS as $id=>$_) if (FinanceInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::assetReview()) {
            foreach (AssetInbox::PLANS as $id=>$_) if (AssetInbox::supports($id)) $base[$id]=MatchedInbox::recipe($id);
        }
        if (HandoffInbox::available()) {
            foreach (HandoffInbox::PLANS as $id=>$_) $base[$id]=MatchedInbox::recipe($id);
        }
        if (MembershipInbox::available()) {
            foreach (MembershipInbox::PLANS+PrivateSupportInbox::PLANS as $id=>$_) $base[$id]=MatchedInbox::recipe($id);
        }
        if (VacancyInbox::available()) {
            foreach (VacancyInbox::PLANS as $id=>$_) $base[$id]=MatchedInbox::recipe($id);
        }
        if (SuiteFlags::reviewInbox()) {
            foreach (HireInbox::CONSENT+DutyReview::PLANS+SupplyInbox::PLANS+SlotInbox::PLANS as $id=>$_) $base[$id]=MatchedInbox::recipe($id);
        }
        if (PickupReview::available()) $base['X002']=PickupReview::RECIPE;
        $profile=$current;
        return $cache=$base;
    }

    private static function standardRecipes(): array
    {
        static $cache;
        if ($cache!==null) return $cache;
        $out=[];
        foreach (self::pickers()['routes'] as $id=>$plan) {
            $row=RouteCatalogue::entry($id);
            PolicyFailure::check($row['source']===$plan['source'] && $row['destination']===$plan['destination']
                && $row['mode']==='Propose' && $row['policies']===['standard']);
            $fields=array_values(array_diff($row['fields'],$id==='C148'?['ready_at']:[]));
            if ($plan['reader']==='MediaReader') $fields=array_values(array_diff($fields,MediaReader::OMIT[$id]??[]));
            $local=$plan['local'];
            $out[$id]=[
                'source'=>self::pack($row['source'])['family'],'destination'=>self::pack($row['destination'])['family'],
                'provides'=>$row['source_hint'],'consumes'=>$row['destination_hint'],'key'=>'id','targetKey'=>$local??'review',
                'fields'=>$fields,'targetFields'=>match ($id) {
                    'C314'=>['room_ref','local_product'],'C337'=>['checklist_ref','priority_code'],'C175'=>['plot_ref','garden_member'],
                    'C117','C346'=>['standing_order','bakery_product'],default=>[$local??'review_status'],
                },'confirmSite'=>true,'ownerOnly'=>true,
                'desk'=>true,'title'=>$row['purpose'],'sourceLabel'=>'Source record · '.str_replace('_',' ',$row['source_hint']),
                'destinationLabel'=>$local?'Local '.str_replace('_ref','',$local):'Receiving inbox',
                'effect'=>'Send a request for review. Accepting records a decision only. Complete any booking or other work separately in the receiving app.',
                'actions'=>['propose','accept','reject'],'events'=>['request.review']];
            if (isset(ServiceReminder::PLANS[$id])) {
                $out[$id]['sourceLabel']=$id==='C312'?'Latest completed service and unit':'Completed visit and tank reading';
                $out[$id]['destinationLabel']='Active local agreement';
                $out[$id]['effect']='Review the next service date in the renewals app. Acceptance keeps a reminder in this connection only. No notice, renewal or payment is created.';
            }
        }
        return $cache=$out;
    }

    /** The query fragments come only from the reviewed host resource. Bind all user input. */
    public static function choices(PDO $db,string $id,bool $source,string $key,bool $exact=false): array
    {
        if (MatchedInbox::supports($id)) return MatchedInbox::rows($db,$id,$source,$key,$exact);
        if (isset(ServiceReminder::PLANS[$id])) return ServiceReminder::choices($db,$id,$source,$key,$exact);
        $p=self::plan($id);
        if ($p['reader']==='OperationsReview') return OperationsReview::choices($db,$id,$source,$key,$exact);
        if ($p['reader']==='MediaReader') return MediaReader::choices($db,$id,$source,$key,$exact);
        if (!$source && !$p['local']) {
            return $key===($exact?'review':'') ? [['id'=>'review','code'=>'Review inbox','label'=>'Review inbox','version'=>1]] : [];
        }
        $extra=$subject='';
        if ($exact && $source && isset($p['subject'])) {
            $subject=",CAST({$p['subject']} AS TEXT) subject";
            $extra=',subject';
            if ($id==='C314') {
                $subject.=',ch.product_id product';
                $extra.=',product';
            }
        } elseif ($exact && !$source) {
            $extra=match($p['local']) {
                'checklist_ref'=>',publication,publicationVersion',
                'furnishing'=>',room,roomVersion',
                default=>'',
            };
        }
        $query=$source?"SELECT {$p['record']} id,{$p['version']} version,{$p['code']} code$subject {$p['eligible']}"
            :(self::TARGETS[$p['local']]??MaterialMapping::TARGETS[$p['local']]);
        $op=$exact?'=':'>';
        $limit=$exact?2:51;
        $stmt=$db->prepare("SELECT CAST(id AS TEXT) id,version,COALESCE(NULLIF(TRIM(code),''),CAST(id AS TEXT)) code$extra
            FROM ($query) q WHERE CAST(id AS TEXT)$op? ORDER BY CAST(id AS TEXT) LIMIT $limit");
        $stmt->execute([$key]);
        $rows=[];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            PolicyFailure::check(is_int($r['version']) && $r['version']>0 && $r['id']!==''
                && strlen($r['id'])<=100 && strlen($r['code'])<=120,'invalid_record',409);
            if (!$exact) $r['label']=$r['code'];
            $rows[]=$r;
        }
        return $rows;
    }

    public static function bind(PDO $db,string $id,bool $source,string $key): array
    {
        $rows=self::choices($db,$id,$source,$key,true);
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'stale_record',409);
        if (in_array($id,['C175','C346'],true)) {
            $rows[0]['proof']=MaterialMapping::proof($id,$source,$key,MaterialMapping::related($db,$id,$source,$key));
        }
        return $rows[0];
    }
}
