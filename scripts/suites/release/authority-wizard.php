<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\AcceptedAuthority;
use FormLogic\Services\Workspace\WorkspaceService;
use FormLogic\Services\AppUserService;
use FormLogic\Services\SuiteSetup\AuthorityForms;
use FormLogic\Tests\Suites\AuthorityFixtures;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once getcwd().'/tests/Integration/SuitePeerFixture.php';
require_once getenv('FORMLOGIC_RELEASE_ROOT').'/authority-fixtures.php';
require_once dirname(getenv('FORMLOGIC_RELEASE_ROOT'),3).'/formlogic/backend/src/Services/SuiteSetup/AuthorityForms.php';

/** Candidate only. Run inside the disposable CLI tree built by build.py. */
final class AuthorityWizardTest extends TestCase
{
    use SuitePeerFixture;

    public static function cases(): iterable
    {
        foreach (AcceptedAuthority::PLANS as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    /** Exercise journal drift only after a real native issue, suite activation and reviewer decision. */
    private function deadline(string $id,string $a,string $b,string $source): void
    {
        $q=$this->db->prepare('SELECT l.id,l.revision,l.policy_json,r.suite_id FROM workspace_links l
            JOIN suite_route_refs r ON r.link_id=l.id WHERE l.recipe=? AND l.source_id=? AND l.destination_id=?');
        $q->execute([$id,$a,$b]);
        $links=$q->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1,$links);
        $link=$links[0];
        $p=json_decode($link['policy_json'],true,32,JSON_THROW_ON_ERROR);
        $record=$p['map']['source'];
        $workspace=new WorkspaceService($this->mysql,$this->native,new AppUserService($this->mysql));
        $inspect=fn()=>$workspace->run($a,$this->user,['operation'=>'inspect','link'=>$link['id'],'revision'=>(int)$link['revision']]);
        // The entire path above was a native issue without a setup request.
        self::assertSame($p['expiresAt'],$inspect()['expiresAt']);
        $key=bin2hex(random_bytes(16));
        $now=time();
        $this->db->prepare("INSERT INTO suite_setup_requests
            (id,suite_id,route_id,owner_id,source_id,destination_id,source_key,evidence_ref,consent,kind,state,created_at,expires_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,'authority','preparing',?,?,?)")->execute([
                $key,$link['suite_id'],$id,$this->user,$a,$b,$source,'TEST-SIGN-02',hash('sha256',$key),$now-120,$p['expiresAt'],$now]);
        $this->denied('outside_release',$inspect);
        $this->db->prepare("UPDATE suite_setup_requests SET state='granted',release_key=?,release_version=? WHERE id=?")
            ->execute([$record['id'],$record['version'],$key]);
        self::assertSame($p['expiresAt'],$inspect()['expiresAt']);
        $update=$this->db->prepare('UPDATE suite_setup_requests SET state=?,expires_at=?,release_version=?,destination_id=? WHERE id=?');
        foreach ([
            ['granted',$p['expiresAt']-1,$record['version'],$b],
            ['granted',$now-1,$record['version'],$b],
            ['granted',$p['expiresAt'],$record['version']+1,$b],
            ['granted',$p['expiresAt'],$record['version'],$a],
            ['released',$p['expiresAt'],$record['version'],$b],
            ['withdrawing',$p['expiresAt'],$record['version'],$b],
            ['revoked',$p['expiresAt'],$record['version'],$b],
        ] as $invalid) {
            $update->execute([...$invalid,$key]);
            $this->denied('outside_release',$inspect);
        }
        $update->execute(['granted',$p['expiresAt'],$record['version'],$b,$key]);
        self::assertSame($p['expiresAt'],$inspect()['expiresAt']);
    }

    #[DataProvider('cases')]
    public function testCurrentRelease(string $id,string $op): void
    {
        $this->db->exec(file_get_contents(getenv('FORMLOGIC_RELEASE_ROOT').'/002_setup.sql'));
        $consent=['confirmedRelease'=>true];
        $permission='review';
        if ($id==='C075') {
            $consent['checkPeriodConfirmed']=true;
            $permission='ledger';
        }
        if (in_array($id,['C176','C253','C260'],true)) {
            $consent['confirmedPrivate']=true;
            $permission='private';
        }
        $this->peerCase($id,$op,'SUITES_RELEASE_REVIEW',$permission,$consent,
            function(string $a,string $b) use ($id): callable {
                $input=$this->native->withDatabase($a,fn(PDO $db)=>AuthorityFixtures::seed($id,$db,$this->user,$a),true);
                $form=$this->native->withDatabase($a,fn(PDO $db)=>AuthorityForms::describe($id,$db,$input['source']),true);
                $body=AuthorityForms::body($id,$form,$input['answers'],$input['expires'],$input['evidence']);
                $guest=$this->api($a,$form['path'],$body);
                self::assertNotEmpty(AuthorityForms::result($id,$guest));
                $this->native->withDatabase($b,fn(PDO $db)=>AuthorityFixtures::destination($id,$db,$input),true);
                $table=match($id){'C075'=>'lines','C176'=>'observations','C253','C260'=>'jobs','C281'=>'milestones'};
                return function(string $key) use ($a,$b,$table,$input,$id): void {
                    if (in_array($id,['C075','C281'],true)) $this->deadline($id,$a,$b,$input['source']);
                    $this->seed($b,"UPDATE $table SET version=version+1 WHERE id=?",[$key]);
                };
            },static function(array $facts) use ($id): void {
                foreach ($facts as $key=>$value) {
                    if (str_ends_with($key,'_ref')) self::assertMatchesRegularExpression('/^[0-9a-f]{40,64}$/D',$value);
                }
                if ($id==='C075') self::assertSame(['2','pane'],[$facts['quantity'],$facts['unit']]);
                if ($id==='C253') self::assertSame(['3','prints','A4'],[$facts['quantity'],$facts['unit'],$facts['print_size']]);
                if ($id==='C260') self::assertSame(['5','copies'],[$facts['quantity'],$facts['unit']]);
                if ($id==='C176') {
                    self::assertSame(['plot_ref','sample_ref','receipt_ref','received_at'],array_keys($facts));
                    self::assertStringContainsString('2026-01-01T14:00:00',json_encode($facts['received_at']));
                }
                if ($id==='C281') self::assertGreaterThanOrEqual(gmdate('Y-m-d'),$facts['due_date']);
            });
        fwrite(STDERR,"Authority wizard proof $id $op".PHP_EOL);
    }
}
