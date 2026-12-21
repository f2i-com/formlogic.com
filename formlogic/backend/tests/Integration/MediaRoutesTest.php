<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\MediaReader;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SpecialistFixture.php';
require_once __DIR__.'/MediaFixture.php';
require_once __DIR__.'/RequestWizardChecks.php';

final class MediaRoutesTest extends TestCase
{
    use SpecialistFixture;
    use MediaFixture;
    use RequestWizardChecks;

    public static function routes(): iterable
    {
        yield 'C214'=>['C214',"UPDATE performances SET status='cancelled'"];
        yield 'C241'=>['C241',"UPDATE slots SET status='cancelled'"];
        yield 'C243'=>['C243',"UPDATE allocations SET status='released'"];
        yield 'C244'=>['C244',"UPDATE shows SET set_time='07:00'",'invalid_window'];
        yield 'C247'=>['C247',"UPDATE prop_allocations SET allocation_status='released'"];
        yield 'C248'=>['C248',"UPDATE equipment SET pack_stage='packed'"];
        yield 'C252'=>['C252',"UPDATE proofs SET current_revision_no=3"];
        yield 'C253'=>['C253','', 'print_licence_required'];
        yield 'C254'=>['C254',"UPDATE markers SET status='resolved'"];
        yield 'C255'=>['C255',"UPDATE segments SET duration_secs=361",'fractional_duration'];
        yield 'C256'=>['C256',"UPDATE deliverables SET status='in_review'"];
        yield 'C257'=>['C257',"UPDATE briefs SET status='cancelled'"];
        yield 'C258'=>['C258',"UPDATE works SET status='sold'"];
        yield 'C260'=>['C260','', 'edition_authority_required'];
        yield 'C261'=>['C261',"UPDATE artwork SET status='preflight_failed'"];
        yield 'C262'=>['C262',"UPDATE deliveries SET status='finalised'"];
        yield 'C344'=>['C344',"UPDATE approvals SET is_active=0"];
        yield 'C418'=>['C418','', 'artwork_release_required'];
        yield 'C419'=>['C419',"UPDATE appearances SET status='removed'"];
        yield 'C421'=>['C421',"UPDATE events SET status='cancelled'"];
        yield 'C424'=>['C424',"UPDATE selections SET approval_status='pending_approval'"];
        yield 'C428'=>['C428',"UPDATE lines SET revision_no=3"];
        yield 'C429'=>['C429',"UPDATE passes SET status='needs_review'"];
    }

    private function snapshot(string $app): string
    {
        return $this->native->withDatabase($app,static function (PDO $db): string {
            $rows=[];
            foreach ($db->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name") as $table) {
                $name=str_replace('"','""',$table['name']);
                $rows[$name]=$db->query('SELECT * FROM "'.$name.'"')->fetchAll(PDO::FETCH_ASSOC);
            }
            return hash('sha256',serialize($rows));
        },true);
    }


    #[DataProvider('routes')]
    public function testMediaProposal(string $id,string $change,string $reason='stale_record'): void
    {
        [$s,$d,$c]=$this->pair($id);
        $this->seedGuests($id,$s,$d);
        $unchanged=[$this->snapshot($s),$this->snapshot($d)];
        $c+=['record'=>'src','version'=>1,'reference_key'=>random_bytes(32),'single_site'=>true,
            'unit'=>'units','item_resolved'=>true,'unit_resolved'=>true,'duplicates_checked'=>true,'period_open'=>true];
        $target=in_array($id,['C247','C248'],true)?'1':'dst';
        $b=array_intersect_key($c,array_flip(['route','record','version','source_business','source_site','source_install',
            'destination_install','reviewer','release_actor','purpose','expires_at','zone']))
            +['target'=>$target,'target_version'=>1,'approved'=>true,'revision'=>2,'related'=>'rel','related_version'=>1,
                'approved_date'=>self::DAY,'approved_clock'=>'09:00','clock_decision'=>'approved-time','unit'=>'mm',
                'deliverable_type'=>'radio_edit'];
        $c['binding']=$b;
        $c['permitted_fields']=array_values(array_diff($c['permitted_fields'],match($id){
            'C214'=>['stage_ref'],'C344','C421'=>['quantity','unit'],'C424'=>['due_at'],'C428'=>['duration_min'],default=>[],
        }));
        $local=match($id) {
            'C243'=>['service_code'=>'POWER10'],'C247'=>['kit_ref'=>'1'],'C254'=>['line_ref'=>'dst'],
            'C256'=>['site_ref'=>'dst'],'C257','C424'=>['project_ref'=>'dst'],'C258'=>['frame_type'=>'F01'],
            'C262'=>['episode_ref'=>'dst'],'C429'=>['language_code'=>'fr'],default=>[],
        };
        foreach ($local as $key=>$value) {
            $c['local'][$key]=['value'=>$value,'authority'=>$d,'revision'=>1];
            $c['local_revisions'][$key]=1;
        }
        $aliases=match($id) {
            'C214'=>['recital_ref'=>'src','slot_ref'=>'rel'],'C241'=>['show_ref'=>'src','slot_ref'=>'rel'],
            'C255'=>['episode_ref'=>'episode','segment_ref'=>'src'],'C262'=>['mix_ref'=>'rel','version_ref'=>'rel:2'],
            'C419'=>['session_ref'=>'session','room_ref'=>'room'],'C424'=>['selection_ref'=>'selection'],
            'C429'=>['chapter_ref'=>'src','revision_ref'=>'rel'],default=>[],
        };
        foreach ($aliases as $key=>$value) $this->bind($c,$key,$value);
        $reader=new MediaReader($this->native);
        $selected=$c['permitted_fields'];
        $read=fn(array $options=[],string $op='propose')=>$reader->read($id,$op,$options+$c,$selected);
        $this->denied('operation_not_permitted',fn()=>$read([],'apply'));
        $this->denied('cross_site',fn()=>$read(['source_site'=>'B']));
        $this->denied('cross_business',fn()=>$read(['source_business'=>'other']));
        $this->denied('not_permitted',fn()=>$read(['grants_current'=>false]));
        $this->denied('not_permitted',fn()=>$read(['actor'=>'other']));
        $this->denied('instance_changed',fn()=>$read(['destination_project'=>'obsolete']));
        $this->denied('fields_required',fn()=>$reader->read($id,'propose',$c,[...$selected,'notes']));
        if (!$change) {
            $this->denied($reason,fn()=>$read());
            self::assertSame($unchanged,[$this->snapshot($s),$this->snapshot($d)]);
            return;
        }
        $proposal=$read();
        self::assertNull($proposal['command']);
        $review=['expected_digest'=>$proposal['digest'],'actor'=>'receiver','grants'=>['review',...$this->design['connections'][$id]['policies']]];
        self::assertSame($proposal,$read($review,'review'));
        $this->denied('stale_preview',fn()=>$read(['expected_digest'=>'different']+$review,'review'));
        $this->denied('stale_mapping',fn()=>$read(['binding'=>['target_version'=>2]+$b]));
        $this->denied('stale_mapping',fn()=>$read(['binding'=>['version'=>2]+$b]));
        $fields=$proposal['fields'];
        self::assertStringNotContainsString('Confidential',json_encode($proposal,JSON_THROW_ON_ERROR));
        self::assertEqualsCanonicalizing(array_values(array_diff($selected,array_keys($local))),array_keys($fields));
        if ($aliases) {
            $key=array_key_first($aliases);
            self::assertSame($c['alias_bindings'][$key]['value'],$fields[$key]);
            $this->denied('not_permitted',fn()=>$read(['release_confirmed'=>false]));
            $this->denied('not_permitted',fn()=>$read(['grants'=>['propose']]));
        }
        if ($local) $this->denied('missing_mapping',fn()=>$read(['local'=>[]]));
        foreach (['start_at','air_at','due_at'] as $clock) {
            if (isset($fields[$clock])) self::assertStringStartsWith('2026-03-19T22:00:00',$fields[$clock]['utc']);
        }
        if (isset($fields['due_at'])) {
            $this->denied('calendar_required',fn()=>$read(['binding'=>['approved_date'=>'2026-03-21']+$b]));
        }
        if ($id==='C241') self::assertSame(60,$fields['duration_min']);
        if ($id==='C252') {
            self::assertSame('120',$fields['quantity']);
            self::assertSame('units',$fields['unit']);
            $this->denied('unit_mismatch',fn()=>$read(['unit'=>'kg']));
        }
        if ($id==='C255') self::assertSame(6,$fields['duration_min']);
        if ($id==='C258') self::assertSame(['300','400','mm'],[$fields['width_qty'],$fields['height_qty'],$fields['unit']]);
        if ($id==='C262') {
            $this->denied('mix_changed',fn()=>$read(['binding'=>['deliverable_type'=>'full_master']+$b]));
            self::assertSame('2026-03-20T01:02:03.000000Z',$fields['released_at']['utc']);
        }
        if ($id==='C254' || $id==='C421') {
            [$attempt,$trigger]=$id==='C254'
                ? ['UPDATE markers SET timecode_ms=2000','timecode_immutable']
                : ['UPDATE events SET approved_proof_revision=3','outdated_proof_cannot_replace_approved'];
            try {
                $this->seed($s,$attempt);
                self::fail('Expected native integrity guard');
            } catch (\PDOException $e) {
                self::assertStringContainsString($trigger,$e->getMessage());
            }
        }
        self::assertSame($unchanged,[$this->snapshot($s),$this->snapshot($d)]);
        if ($this->design['connections'][$id]['policies']===['standard']) {
            self::assertTrue(\FormLogic\Services\Workspace\RequestCatalogue::supports($id));
            $this->wizardChecks($id,$s,$d,$fields);
            $unchanged=[$this->snapshot($s),$this->snapshot($d)];
        }
        $this->seed($s,$change);
        $this->denied($reason,fn()=>$read());
        self::assertSame($unchanged[1],$this->snapshot($d));
    }
}
