<?php
declare(strict_types=1);

namespace FormLogic\Services\SuiteSetup;

use FormLogic\Services\Workspace\PolicyFailure;
use PDO;

/**
 * Translate an owner's explicit decisions into the five native source actions.
 * Callers must verify owner, package pins, suite gates and installation identity
 * before opening a source. The browser never supplies paths or fixed values.
 */
final class AuthorityForms
{
    public const VERSION=1;
    private const CODE='^[A-Za-z0-9][A-Za-z0-9_./-]{0,63}$';
    private const IDENT='^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$';
    private const ENDPOINT=[
        'C075'=>'/api/van-loads/{load}/route',
        'C176'=>'/api/suite/plot-receipts',
        'C253'=>'/api/suite/print-releases',
        'C260'=>'/api/suite-authorities/C260',
        'C281'=>'/api/suite-authorities/C281',
    ];

    private static function check(bool $ok): void
    {
        PolicyFailure::check($ok,'invalid_authority_fields',422);
    }

    private static function code(mixed $value,string $pattern=self::CODE): string
    {
        self::check(is_string($value) && preg_match('~'.$pattern.'~D',$value)===1);
        return $value;
    }

    private static function day(mixed $value,bool $time=false): string
    {
        $suffix=$time?'T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\dZ':'';
        self::check(is_string($value) && preg_match('~^(\d{4})-(\d\d)-(\d\d)'.$suffix.'$~D',$value,$m)===1
            && checkdate((int)$m[2],(int)$m[3],(int)$m[1]));
        return $value;
    }

    private static function sourceQuery(string $id): string
    {
        return match ($id) {
            'C075'=>"SELECT v.load_id source_key,l.load_code,v.*,coalesce((SELECT version FROM van_route_receipts r
                    WHERE r.load_id=v.load_id ORDER BY r.version DESC LIMIT 1),0) decision_version
                FROM suite_reserved_loads v JOIN van_loads l ON l.id=v.load_id
                WHERE coalesce((SELECT action FROM van_route_receipts r
                    WHERE r.load_id=v.load_id ORDER BY r.version DESC LIMIT 1),'')<>'assign'",
            'C176'=>"SELECT x.sample_id source_key,x.* FROM suite_eligible_receipts x
                WHERE NOT EXISTS (SELECT 1 FROM suite_plot_receipts r WHERE r.sample_id=x.sample_id AND r.status='active')",
            'C253'=>"SELECT x.selection_id source_key,x.*,g.gallery_code,p.preview_code
                FROM suite_eligible_selections x JOIN galleries g ON g.id=x.gallery_id JOIN previews p ON p.id=x.preview_id
                WHERE NOT EXISTS (SELECT 1 FROM suite_print_releases r WHERE r.selection_id=x.selection_id AND r.status='active')",
            'C260'=>"SELECT b.id source_key,b.book_code,b.version book_version,b.final_manifest_sha256 manifest_sha256,
                    b.final_manifest_json,b.delivered_at
                FROM books b WHERE b.status='delivered' AND b.is_demo=0 AND b.delivered_at<=strftime('%Y-%m-%dT%H:%M:%SZ','now')
                    AND b.delivered_at=strftime('%Y-%m-%dT%H:%M:%SZ',b.delivered_at,'+0 seconds')
                    AND NOT EXISTS (SELECT 1 FROM queries q WHERE q.book_id=b.id AND q.status IN ('open','answered'))
                    AND NOT EXISTS (SELECT 1 FROM passes p JOIN chapters c ON c.id=p.chapter_id
                        WHERE p.book_id=b.id AND c.status<>'archived' AND p.status NOT IN ('approved','archived'))",
            'C281'=>"SELECT r.id source_key,r.id requirement_id,r.version requirement_version,r.requirement_code,
                    p.id pack_id,p.version pack_version,p.pack_code,t.id tender_id,t.version tender_version,
                    t.tender_code,t.submitted_at,p.manifest_json,p.document_count,r.clause_number,r.submission_order,
                    r.schedule_code,r.section_name,r.title,r.approved_at,r.approved_by,r.approved_attachment_id attachment_id,
                    f.revision_no,f.attachment_code
                FROM requirements r JOIN tenders t ON r.tender_id=t.id JOIN submission_packs p ON p.tender_id=t.id
                LEFT JOIN attachments f ON f.id=r.approved_attachment_id AND f.requirement_id=r.id AND f.tender_id=t.id
                WHERE r.status='approved' AND r.is_demo=0 AND r.is_internal=0 AND trim(r.approved_by)<>''
                    AND t.is_demo=0 AND t.status='submitted' AND trim(t.submitted_by)<>''
                    AND p.is_demo=0 AND p.status='submitted' AND p.superseded_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM submission_packs q WHERE q.tender_id=t.id AND q.id<>p.id
                        AND (q.pack_revision>=p.pack_revision OR q.status='submitted'))
                    AND EXISTS (SELECT 1 FROM reviews v WHERE v.requirement_id=r.id AND v.tender_id=t.id
                        AND v.decision='approved' AND v.is_demo=0 AND v.is_internal=0 AND v.reviewer_name=r.approved_by
                        AND v.reviewed_at=r.approved_at AND v.attachment_id IS r.approved_attachment_id)
                    AND ((r.requires_attachment=0 AND r.approved_attachment_id IS NULL)
                        OR (f.approval_status='approved' AND f.is_internal=0 AND f.is_demo=0 AND f.approved_at=r.approved_at
                            AND f.superseded_at IS NULL AND (f.expiry_date IS NULL OR f.expiry_date>=date('now'))))
                    AND r.approved_at<=p.issued_at AND p.issued_at<=t.submitted_at
                    AND t.submitted_at<=strftime('%Y-%m-%dT%H:%M:%SZ','now')
                    AND r.approved_at=strftime('%Y-%m-%dT%H:%M:%SZ',r.approved_at,'+0 seconds')
                    AND p.issued_at=strftime('%Y-%m-%dT%H:%M:%SZ',p.issued_at,'+0 seconds')
                    AND t.submitted_at=strftime('%Y-%m-%dT%H:%M:%SZ',t.submitted_at,'+0 seconds')
                    AND NOT EXISTS (SELECT 1 FROM suite_authorities a WHERE a.requirement_id=r.id AND a.status='active')",
            default=>throw new PolicyFailure('unsupported_authority',409),
        };
    }

    /** Rebuild only the ordered manuscript metadata. Never expose titles or filenames. */
    private static function proofread(PDO $db,array $book): bool
    {
        if (!hash_equals(hash('sha256',$book['final_manifest_json']),$book['manifest_sha256'])) return false;
        $q=$db->prepare("SELECT c.id,c.chapter_number,c.chapter_code,c.title,c.current_version_no version_no,
            c.word_count,d.file_name,d.file_sha256,d.supplied_date,d.change_summary,d.id delivery,
            p.id proofread FROM chapters c
            LEFT JOIN deliveries d ON d.id=c.current_delivery_id AND d.chapter_id=c.id AND d.book_id=c.book_id
                AND d.status='current' AND d.is_demo=0 AND d.word_count=c.word_count AND d.version_no=c.current_version_no
                AND c.status='locked' AND c.is_demo=0 AND NOT EXISTS (SELECT 1 FROM deliveries o
                    WHERE o.chapter_id=c.id AND o.id<>d.id AND (o.status='current' OR o.version_no>d.version_no))
            LEFT JOIN passes p ON p.chapter_id=c.id AND p.book_id=c.book_id AND p.pass_type='proofread'
                AND p.status='approved' AND p.is_demo=0 AND p.reviewed_delivery_id=d.id AND p.reviewed_version_no=d.version_no
                AND p.approved_at=strftime('%Y-%m-%dT%H:%M:%SZ',p.approved_at,'+0 seconds') AND p.approved_at<=?
            WHERE c.book_id=? AND c.status<>'archived' ORDER BY c.chapter_number");
        $q->execute([$book['delivered_at'],$book['source_key']]);
        $manifest=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
            if (!$row['delivery'] || !$row['proofread'] || isset($manifest[$row['id']])) return false;
            $base=$row['id'].'|v'.$row['version_no'].'|'.$row['file_name'].'|'.$row['word_count'].'|'.$row['supplied_date'];
            if (!preg_match('/^[a-f0-9]{64}$/D',$row['file_sha256']) || $row['file_sha256']===hash('sha256',$base)
                || $row['file_sha256']===hash('sha256',$base.'|'.$row['change_summary'])) return false;
            $manifest[$row['id']]=['chapter_number'=>$row['chapter_number'],'chapter_code'=>$row['chapter_code'],
                'title'=>$row['title'],'version_no'=>$row['version_no'],'file_name'=>$row['file_name'],
                'file_sha256'=>$row['file_sha256'],'word_count'=>$row['word_count'],'supplied_date'=>$row['supplied_date']];
        }
        return $manifest!==[] && json_encode(array_values($manifest),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)
            ===$book['final_manifest_json'];
    }

    private static function submitted(array $row): bool
    {
        $items=json_decode($row['manifest_json'],true,32);
        if (!is_array($items) || !array_is_list($items) || count($items)!==$row['document_count']) return false;
        $hits=0;
        foreach ($items as $item) {
            if (($item['requirement_id']??null)!==$row['requirement_id']) continue;
            ++$hits;
            foreach (['requirement_code','clause_number','submission_order','schedule_code','section_name','title','approved_at',
                'approved_by','attachment_id','revision_no','attachment_code'] as $key) {
                if (($item[$key]??null)!==$row[$key]) return false;
            }
        }
        return $hits===1;
    }

    private static function eligible(string $id,PDO $db,?string $key=null): iterable
    {
        $sql=self::sourceQuery($id);
        if (!$db->query("SELECT 1 FROM sqlite_master WHERE type='view' AND name='suite_active_authorities'")->fetchColumn()
            || !$db->query("SELECT 1 FROM settings WHERE setup_completed=1")->fetchColumn()) return;
        $q=$db->prepare("SELECT * FROM ($sql) WHERE ".($key===null?'1':'source_key=?').' ORDER BY source_key');
        $q->execute($key===null?[]:[self::code($key,self::IDENT)]);
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($id==='C260' && !self::proofread($db,$row)) continue;
            if ($id==='C281' && !self::submitted($row)) continue;
            yield $row;
        }
    }

    private static function label(string $id,array $r): string
    {
        return match ($id) {
            'C075'=>"{$r['load_code']} · {$r['sku']} · {$r['quantity']} ".($r['quantity']===1?'pane':'panes')." · {$r['service_date']}",
            'C176'=>"{$r['sample_code']} · {$r['site_code']} · {$r['received_date']}",
            'C253'=>"{$r['gallery_code']} · {$r['selection_code']} · {$r['preview_code']}",
            'C260'=>"{$r['book_code']} · Delivered ".substr($r['delivered_at'],0,10),
            'C281'=>"{$r['tender_code']} · {$r['requirement_code']} · {$r['pack_code']}",
        };
    }

    public static function choices(string $id,PDO $a): array
    {
        $rows=[];
        foreach (self::eligible($id,$a) as $r) {
            $rows[]=['id'=>$r['source_key'],'label'=>self::label($id,$r)];
            if (count($rows)===100) break;
        }
        return $rows;
    }

    private static function paths(string $id,string $source): array
    {
        self::check(isset(self::ENDPOINT[$id]));
        $path=self::ENDPOINT[$id];
        if ($id==='C075') {
            $path=str_replace('{load}',self::code($source,self::IDENT),$path);
            return ['path'=>$path.'/assign','withdraw'=>$path.'/withdraw'];
        }
        return ['path'=>$path,'withdraw'=>$path.'/{id}/revoke'];
    }

    private static function fields(string $id): array
    {
        $ref=static fn($key,$label,$help,$pattern=self::CODE,$max=64)=>[
            'key'=>$key,'type'=>'text','label'=>$label,'help'=>$help,'pattern'=>$pattern,'max'=>$max];
        $int=static fn($key,$label,$min,$max,$help)=>compact('key','label','min','max','help')+['type'=>'integer'];
        $check=static fn($key,$label)=>compact('key','label')+['type'=>'check'];
        $instant=static fn($key,$label,$help)=>compact('key','label','help')+['type'=>'instant'];
        return match ($id) {
            'C075'=>[
                $ref('route_ref','Dispatch route reference','Use the dispatch instruction. Enter letters, numbers, underscores or hyphens.',
                    '^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$'),
                $check('confirmed','I checked the route, reserved panes, item and service day against the dispatch instruction.'),
            ],
            'C176'=>[
                $ref('plot_code','Restoration plot code','Match the active plot exactly. Use capital letters, digits, underscores or hyphens.',
                    '^[A-Z0-9][A-Z0-9_-]{0,31}$',32),
                $instant('received_at','Actual receipt time in UTC','Use the measured instant from the receipt, including seconds.'),
                $int('utc_offset_minutes','Local UTC offset at receipt',-720,840,'Enter signed minutes. For example, UTC+10 hours is 600.'),
                $check('confirm_measurement','I checked the plot, all received containers, receipt time and local offset against the original evidence.'),
            ],
            'C253'=>[
                $int('quantity','Licensed A4 prints',1,10000,'Enter the exact quantity covered by the licence.'),
                $check('confirm_authority','I verified permission for this selected image, A4 size, quantity and licence period.'),
            ],
            'C260'=>[
                $ref('edition_ref','Edition reference','Use the approved edition code.'),
                $ref('proof_ref','Signed proof reference','Use a distinct reference for this proof.'),
                $int('quantity','Approved copies',1,1000000,'Enter the exact number authorised for this run.'),
                $instant('approved_at','Approval time in UTC','Use the time of approval after final manuscript delivery.'),
                $check('confirmed_manifest','I checked the final manifest and original chapter file checksums.'),
                $check('confirmed_edition','The signed approval covers this edition.'),
                $check('confirmed_proof','I checked the proof and permission to print it.'),
                $check('confirmed_quantity','The approval covers this exact number of copies.'),
                $check('confirmed_private','I authorise a private review of the references and quantity.'),
            ],
            'C281'=>[
                $ref('award_ref','Award reference','Use the issuing authority’s award code. Keep the signed contract reference separate.'),
                $instant('awarded_at','Award time in UTC','Use the decision time from the award notice.'),
                $instant('signed_at','Signature time in UTC','Use the time the contract was signed.'),
                ['key'=>'delivery_date','label'=>'Contractual delivery date','type'=>'date',
                    'help'=>'Use the future date in the signed contract for this exact requirement.'],
                $check('confirmed_award','I verified the award against the submitted tender and pack.'),
                $check('confirmed_signed','I verified the signature and current agreement.'),
                $check('confirmed_delivery','I checked the contractual date for this approved requirement.'),
            ],
            default=>throw new PolicyFailure('unsupported_authority',409),
        };
    }

    public static function describe(string $id,PDO $a,string $source): array
    {
        $rows=iterator_to_array(self::eligible($id,$a,$source));
        PolicyFailure::check(count($rows)===1,'authority_source_unavailable',409);
        $r=$rows[0];
        $bound=[];
        $summary=[self::label($id,$r)];
        $versions=static function(array $entities) use ($r): array {
            $fixed=[];
            foreach ($entities as $name) {
                $fixed[$name.'_id']=self::code($r[$name.'_id'],self::IDENT);
                $fixed[$name.'_version']=$r[$name.'_version'];
            }
            return $fixed;
        };
        switch ($id) {
            case 'C075':
                $fixed=['version'=>$r['decision_version'],'unit'=>'pane','source'=>$versions(['load','job','part','van'])+
                    ['vehicle_version'=>$r['vehicle_version'],'service_date'=>$r['service_date'],'quantity'=>$r['quantity'],'sku'=>$r['sku']]];
                ksort($fixed['source']);
                $summary[]='Reserved load awaiting dispatch approval. Match an open warehouse order with the same route, SKU, due day and outstanding pane count.';
                break;
            case 'C176':
                $manifest=json_decode($r['manifest_json'],true,8,JSON_THROW_ON_ERROR);
                $fixed=$versions(['site','trip','sample','receipt'])+['manifest'=>$manifest];
                $bound['day']=$r['received_date'];
                $summary[]='Complete receipt with '.count($manifest).' containers. Match a recorded observation from a completed visit on this plot and local day.';
                $summary[]='Laboratory results and personal details stay in the source app.';
                break;
            case 'C253':
                $fixed=$versions(['selection','gallery','preview','session'])+['unit'=>'prints','print_size'=>'A4'];
                $summary[]='Approved extra selection for A4 prints, 210 × 297 mm. The print job must be a draft with no proof and the exact quantity.';
                $summary[]='The licence must cover the whole delivery day.';
                break;
            case 'C260':
                $fixed=['book_id'=>$source,'book_version'=>$r['book_version'],'manifest_sha256'=>$r['manifest_sha256'],'unit'=>'copies'];
                $bound=['earliest'=>$r['delivered_at'],'bookCode'=>$r['book_code']];
                $summary[]='Every current chapter has a proofread approval. Match a draft job with the exact copy count and no proof.';
                $summary[]='Authorisation must cover the whole delivery day.';
                $summary[]='Final manifest SHA-256 · '.$r['manifest_sha256'];
                break;
            case 'C281':
                $fixed=$versions(['tender','pack','requirement']);
                $bound=['earliest'=>$r['submitted_at'],'codes'=>[$r['tender_code'],$r['pack_code'],$r['requirement_code']]];
                $summary[]='Approved requirement in the latest submitted pack. Match an external planned milestone on the signed delivery date within the active project.';
                break;
            default:
                throw new PolicyFailure('unsupported_authority',409);
        }
        return self::paths($id,$source)+['version'=>self::VERSION,'source'=>$source,'fields'=>self::fields($id),
            'fixed'=>$fixed,'summary'=>$summary,'bounds'=>$bound];
    }

    /** Only accept a fresh server-side description, never a browser echo. */
    public static function body(string $id,array $description,array $answers,int $expires,string $evidence): array
    {
        $fields=self::fields($id);
        self::check(($description['version']??null)===self::VERSION && ($description['fields']??null)===$fields
            && is_array($description['fixed']??null) && !array_intersect_key($description['fixed'],$answers)
            && count($answers)===count($fields) && $expires>time() && $expires<=time()+7*86400);
        self::code($evidence);
        $data=$description['fixed'];
        foreach ($fields as $field) {
            $key=$field['key'];
            $value=$answers[$key]??null;
            switch ($field['type']) {
                case 'check': self::check($value===true); break;
                case 'integer': self::check(is_int($value) && $value>=$field['min'] && $value<=$field['max']); break;
                case 'instant': self::check(self::day($value,true)<=gmdate('Y-m-d\TH:i:s\Z')); break;
                case 'date': self::check(self::day($value)>gmdate('Y-m-d')); break;
                case 'text': self::code($value,$field['pattern']); break;
                default: throw new PolicyFailure('invalid_authority_fields',422);
            }
            $data[$key]=$value;
        }
        $bounds=$description['bounds'];
        if ($id!=='C075') $data['evidence_ref']=$evidence;
        if (in_array($id,['C176','C253','C260'],true)) $data['expires_at']=gmdate('Y-m-d\TH:i:s\Z',$expires);
        if ($id==='C176') {
            $instant=new \DateTimeImmutable($data['received_at']);
            self::check($instant->modify($data['utc_offset_minutes'].' minutes')->format('Y-m-d')===$bounds['day']);
        }
        if ($id==='C260') {
            $refs=[$data['edition_ref'],$data['proof_ref'],$data['evidence_ref'],$bounds['bookCode']];
            self::check(count(array_unique(array_map('strtolower',$refs)))===4 && $data['approved_at']>=$bounds['earliest']);
        }
        if ($id==='C281') {
            self::check($data['awarded_at']>=$bounds['earliest'] && $data['awarded_at']<=$data['signed_at']
                && strcasecmp($data['award_ref'],$evidence)!==0);
            foreach ($bounds['codes'] as $code) self::check(strcasecmp($data['award_ref'],$code)!==0 && strcasecmp($evidence,$code)!==0);
        }
        return $data;
    }

    private static function releaseId(string $id,mixed $value): string
    {
        $pattern=match ($id) {
            'C075'=>'^[1-9][0-9]{0,18}$',
            'C176','C253'=>'^[0-9a-f]{64}$',
            'C260'=>'^proof-[0-9a-f]{32}$',
            'C281'=>'^award-[0-9a-f]{32}$',
            default=>throw new PolicyFailure('unsupported_authority',409),
        };
        return self::code($value,$pattern);
    }

    /** A returned identifier is only an acknowledgement. Recheck the active view before linking. */
    public static function result(string $id,array $payload): string
    {
        if ($id==='C075') {
            $row=$payload['receipt']??[];
            self::check(($row['action']??null)==='assign' && is_int($row['id']??null) && is_int($row['version']??null)
                && $row['version']>0);
            return self::releaseId($id,(string)$row['id']);
        }
        $row=$payload[in_array($id,['C253','C176'],true)?'release':'authority']??[];
        self::check(($row['status']??null)==='active' && ($row['version']??null)===1);
        return self::releaseId($id,$row['id']??null);
    }

    /** Use the persisted source key and exact version, even if the source is no longer eligible. */
    public static function withdrawal(string $id,array $description,string $releaseId,int $version,string $evidence): array
    {
        $release=self::releaseId($id,$releaseId);
        self::check($version>0);
        $body=['version'=>$version];
        if ($id==='C075') $body['confirmed']=true;
        if ($id==='C176' || $id==='C253') $body['revocation_ref']=self::code($evidence);
        $template=self::paths($id,$description['source']??'')['withdraw'];
        return ['path'=>str_replace('{id}',$release,$template),'body'=>$body];
    }
}
