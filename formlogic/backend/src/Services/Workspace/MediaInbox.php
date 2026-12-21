<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use FormLogic\Services\Suites\SuiteFlags;
use PDO;

/** Independent media releases. No file contents, staff details, addresses or guest writes. */
final class MediaInbox extends ReviewedReader
{
    use MediaQueries;

    public const PLANS=[
        'C214'=>['FL-163','FL-194','Locked opening performance','Draft production','production'],
        'C241'=>['FL-190','FL-204','Scheduled broadcast','Matching show','show'],
        'C252'=>['FL-201','FL-091','Approved print revision','Product in matching units','product'],
        'C255'=>['FL-204','FL-210','Pre-production segment','Active recording room','room'],
        'C262'=>['FL-210','FL-204','Dispatched approved mix','Episode in editing','episode_ref'],
        'C419'=>['FL-195','FL-194','Confirmed speaker session','Draft production','production'],
        'C424'=>['FL-202','FL-203','Approved gallery selection','Active video project','project_ref'],
        'C429'=>['FL-208','FL-223','Delivered proofread chapter','Translation pair','language_code'],
    ];
    private const PACKS=[
        'FL-163'=>['fl-163-music-recital-planner','settings','studio_name','b57bf68a4c6251ae14bc73162f4cc702cd8c1382843ba68c3573dc355657474f'],
        'FL-190'=>['fl-190-community-radio-roster','settings','station_name','681b8e8bad830203c963db4792bf14d9b63a2a1e7731d17b7b4b6d5b554c7dd5'],
        'FL-202'=>['fl-202-photography-selections','settings','studio_name','d5f942607e0f718d2d08c1bc48253da6eb8c9686c05a8bff9559aa99f6ee0af7'],
        'FL-204'=>['fl-204-podcast-production','app_settings','studio_name','9bcab371386bff002359bead550ec864c22c3db58b9dc49081ab786d492ded5d'],
        'FL-208'=>['fl-208-book-editing-manuscript','settings','studio_name','e05a92a0522ef867cb20f7cbabe70791f8b6765934c00d5dbf6a1df2ba467b69'],
        'FL-223'=>['fl-223-translation-bilingual-delivery','settings','agency_name','b1c8afc199d8bd151cc4d6b9ca9f7fc47743e1c586df7e8ea62182517960f141'],
    ];

    public static function supports(string $id): bool
    {
        return isset(self::PLANS[$id]) && SuiteFlags::mediaReview();
    }

    public static function recipe(string $id): array
    {
        PolicyFailure::check(self::supports($id));
        [$a,$b,$label,$target,$key]=self::PLANS[$id];
        $entry=RouteCatalogue::entry($id);
        PolicyFailure::check([$entry['source'],$entry['destination'],$entry['policies']]===[$a,$b,[$id==='C252'?'ledger':'private']]);
        return ['source'=>RequestCatalogue::pack($a)['family'],'destination'=>RequestCatalogue::pack($b)['family'],
            'provides'=>$entry['source_hint'],'consumes'=>$entry['destination_hint'],'key'=>'id','targetKey'=>$key,
            'title'=>$entry['purpose'],'sourceLabel'=>$label,'destinationLabel'=>$target,
            'fields'=>array_values(array_diff($entry['fields'],MediaReader::OMIT[$id]??[])),
            'targetFields'=>[$key],'ownerOnly'=>true,'confirmSite'=>true,'desk'=>true,'media'=>true,'requiresReviewer'=>true,
            'effect'=>'A named member reviews the release. No file transfer, calendar entry, publishing or production order.',
            'actions'=>['propose','accept','reject'],'events'=>['request.review']];
    }

    public static function packs(): array
    {
        $out=[];
        foreach (self::PACKS as $family=>[$slug,$settings,$site,$hash]) {
            $out[$family]=compact('family','slug','settings','site','hash')+['manifest'=>$slug,'version'=>'1.0.0','schema'=>2];
        }
        return $out;
    }

    public static function consent(string $id,array $in): array
    {
        $keys=['confirmedMedia',$id==='C252'?'checkPeriodConfirmed':'confirmedPrivate'];
        foreach ($keys as $flag) PolicyFailure::check(($in[$flag]??false)===true,'consent_required',422);
        PolicyFailure::check(is_string($in['evidenceRef']??null)
            && preg_match('~^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$~D',$in['evidenceRef']),'evidence_required',422);
        PolicyFailure::check(is_string($in['reviewerId']??null) && $in['reviewerId']!=='','reviewer_required',422);
        if ($id==='C255') {
            PolicyFailure::check(is_string($in['scheduledFor']??null)
                && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d$/D',$in['scheduledFor']),'schedule_required',422);
            $keys[]='scheduledFor';
        }
        return array_intersect_key($in,array_flip([...$keys,'evidenceRef','reviewerId']));
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(self::supports($id) && ($source || $from!==null),'missing_mapping',409);
        $rows=MediaReader::choices($db,$id,$source,$key,$exact);
        if (!$exact) return $rows;
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$key,'mapping_changed',409);
        return $rows[0];
    }

    public function project(array $p,array $c,string $op,string $read,?string &$receipt): array
    {
        $id=$p['recipe'];
        self::consent($id,$p);
        $a=$p['map']['source'];
        $b=$p['map']['destination'];
        $c['single_site']=$p['confirmedSite']===$c['source_site'];
        $c['reference_key']=MiningContract::epoch();
        $c['actor']=$read==='propose'?$p['actor']:$p['reviewerId'];
        $c['reviewer']=$p['reviewerId'];
        $c['release_actor']=$p['actor'];
        $c['grant_purpose']=$c['purpose'];
        $c['purpose_justified']=$c['fields_previewed']=$c['restricted_audit']=$p['confirmedPrivate']??false;
        $fields=$p['selection']['fields'];
        $binding=array_intersect_key($c,array_flip(['route','record','version','source_business','source_site','source_install',
            'destination_install','reviewer','release_actor','purpose','expires_at','zone']))
            +['target'=>$b['id'],'target_version'=>$b['version'],'approved'=>$p['confirmedMedia'],
                'revision'=>$p['revision'],'related'=>$a['related']??null];
        $from=$this->snapshot($c['source_install'],static fn(PDO $db)=>self::source($db,$id,$binding));
        $to=$this->snapshot($c['destination_install'],static fn(PDO $db)=>self::receiver($db,$id,$binding));
        if (isset($from['related_version'])) $binding['related_version']=$from['related_version'];
        if ($id==='C252') {
            $c['item_resolved']=$c['unit_resolved']=$c['period_open']=$p['checkPeriodConfirmed'];
            $c['unit']=$from['unit'];
        }
        if ($id==='C255') {
            [$binding['approved_date'],$binding['approved_clock']]=explode('T',$p['scheduledFor']);
            $binding['clock_decision']=$p['evidenceRef'];
        }
        if ($id==='C262') $binding['deliverable_type']=$from['deliverable_type'];
        $c['binding']=$binding;
        foreach (array_intersect_key($to,array_flip($fields)) as $key=>$value) {
            $c['local'][$key]=['authority'=>$c['destination_install'],'revision'=>$to['version'],'value'=>$value];
            $c['local_revisions'][$key]=$to['version'];
        }
        $c=(new RequestBindings())->bind($c,$from);
        foreach ($c['alias_bindings']??[] as $field=>$binding) {
            $c['alias_bindings'][$field]['value']=substr($binding['value'],0,40);
            $c['alias_bindings'][$field]['subject']=$from[$field];
        }
        RoutePolicy::authorizeRead(RouteCatalogue::entry($id),$op,$c,$fields);
        if (isset($p['reviewProof'])) $c['expected_digest']=$p['reviewProof'];
        $result=(new MediaReader($this->native))->read($id,$read,$c,$fields);
        $receipt=$result['digest'];
        return $result['fields'];
    }
}
