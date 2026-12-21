<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Database\WorkspaceSchema;
use FormLogic\Services\Workspace\{FieldContract, PolicyFailure, ReviewJournal};
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/RouteInventoryTest.php';

/** Two independent stores. The receiver's fake action is deliberately not a guest command. */
final class ReviewJournalTest extends TestCase
{
    public static function routes(): iterable
    {
        yield from RouteInventoryTest::routes();
    }

    private function denied(callable $callback, string $why): void
    {
        try { $callback(); self::fail('Operation unexpectedly succeeded'); }
        catch (PolicyFailure $e) { self::assertSame($why, $e->getMessage()); }
    }

    #[DataProvider('routes')]
    public function testProtocol(array $entry,array $types,string $sourceRule,string $destinationRule): void
    {
        $id = $entry['id'];
        [$bindings,$input] = RouteInventoryTest::fixture($entry,$types);
        $route = FieldContract::fromDesign($entry,$types,$bindings,array_keys($bindings));
        $db = new PDO('sqlite::memory:');
        WorkspaceSchema::ensure($db);
        $destination = new PDO('sqlite::memory:');
        $destination->exec('CREATE TABLE inbox(effect TEXT PRIMARY KEY, receipt TEXT NOT NULL)');
        $timestamp = time();
        $run = static function (string $op, array $changes=[], ?string $digest=null, ?\Closure $action=null)
            use ($db,$timestamp,$route,$input,$id) {
            $context = $changes + RouteInventoryTest::context($route,$input,$op) + [
                'record'=>'private-test-key','link'=>'demo','version'=>1,'grant_revision'=>1,
                'effect'=>'review-test','committed_at'=>$timestamp,'replicated'=>false,'reason'=>'declined'];
            if (!isset($changes['expires_at'])) $context['expires_at'] = $timestamp+300;
            return (new ReviewJournal($db))->run($id,$op,
                static fn() => [$route,$context,static fn() => [$input,[]]],$digest,$action);
        };
        $lookup = $entry['mode']==='Lookup';
        $first = $lookup ? 'lookup' : 'propose';
        foreach (['mapping_verified','versions_current','grants_current','active','read','source_current'] as $flag) {
            $this->denied(fn()=>$run($first,[$flag=>false]),'not_permitted');
        }
        $this->denied(fn()=>$run($first,['replicated'=>true]),'uncommitted_or_replicated');
        $this->denied(fn()=>$run($first,['destination_site'=>'B']),'cross_site');
        $this->denied(fn()=>$run($first,['destination_business'=>'elsewhere']),'cross_business');
        $this->denied(fn()=>$run($first,['expires_at'=>1]),'expired');
        $count = static fn()=>(int)$db->query('SELECT COUNT(*) FROM workspace_events')->fetchColumn();
        self::assertSame(0,$count(),$sourceRule);
        try { $event=$run($first); }
        catch (PolicyFailure $e) {
            self::assertContains('workforce',$entry['policies']);
            self::assertSame('workforce_scope_required',$e->getMessage());
            self::assertSame(0,$count());
            return;
        }
        if ($lookup) {
            self::assertSame($event['fields'],$run('lookup')['fields']);
            $this->denied(fn()=>$run('propose'),'operation_not_permitted');
            self::assertSame(0,(int)$db->query('SELECT total_changes()')->fetchColumn(),$destinationRule);
            return;
        }
        self::assertSame('pending',$event['status']);
        self::assertSame($event,$run('propose'));
        self::assertSame(1,$count());
        $this->denied(fn()=>$run('propose',['link'=>'reconnected']),'existing_effect');
        $this->denied(fn()=>$run('review',['version'=>2]),'existing_effect');
        $this->denied(fn()=>$run('accept',[],'changed'),'preview_changed');
        self::assertSame($event,$run('export'));
        $encoded = json_encode($db->query('SELECT * FROM workspace_events')->fetchAll(PDO::FETCH_ASSOC));
        self::assertStringNotContainsString('private-test-key',$encoded);
        self::assertStringNotContainsString('test_alias_',$encoded);
        $digest=$run('review')['digest'];
        self::assertSame('accepted',$run('accept',[],$digest)['status']);
        $this->denied(fn()=>$run('accept',[],$digest),'already_reviewed');
        $this->denied(fn()=>$run('apply',[],$digest),'not_permitted');
        $commit = static function (string $key,array $projection) use ($destination): string {
            self::assertNotEmpty($projection['source']);
            $receipt = hash('sha256','receipt/'.$key);
            $destination->prepare('INSERT OR IGNORE INTO inbox VALUES(?,?)')->execute([$key,$receipt]);
            return $receipt;
        };
        try {
            $run('apply',[],$digest,static function (...$args) use ($commit) {
                $commit(...$args);
                throw new RuntimeException('lost_ack');
            });
            self::fail('Expected loss of acknowledgement');
        } catch (RuntimeException $e) {
            self::assertSame('lost_ack',$e->getMessage());
        }
        self::assertSame('accepted',$run('export')['status']);
        $this->denied(fn()=>$run('apply',['grants_current'=>false],$digest,$commit),'not_permitted');
        $applied=$run('apply',[],$digest,$commit);
        self::assertSame('applied',$applied['status']);
        self::assertSame($applied,$run('apply',[],$digest,$commit));
        self::assertSame(1,(int)$destination->query('SELECT COUNT(*) FROM inbox')->fetchColumn(),$destinationRule);
        $older=$run('propose',['record'=>'revised']);
        $newer=$run('propose',['record'=>'revised','version'=>2]);
        self::assertNotSame($older['id'],$newer['id']);
        self::assertSame($newer,$run('propose',['record'=>'revised','version'=>2]));
        self::assertSame($older['id'],$db->query("SELECT causation_id FROM workspace_events WHERE status='pending'")->fetchColumn());
        self::assertSame(1,(int)$db->query("SELECT COUNT(*) FROM workspace_events WHERE status='superseded'")->fetchColumn());
        $this->denied(fn()=>$run('propose',['record'=>'revised']),'existing_effect');
        $fresh=['record'=>'second'];
        $run('propose',$fresh);
        $declined=$run('reject',$fresh,$run('review',$fresh)['digest']);
        self::assertSame('rejected',$declined['status']);
        self::assertSame($declined,$run('propose',$fresh));
        $this->denied(fn()=>$run('review',$fresh),'review_unavailable');
        $prior=$run('propose',['record'=>'stale']);
        self::assertSame('superseded',$run('review',['record'=>'stale','committed_at'=>$timestamp-1])['status']);
        $this->denied(fn()=>$run('propose',['record'=>'stale']),'review_unavailable');
        $fresh=$run('propose',['record'=>'stale','version'=>2]);
        self::assertSame('pending',$fresh['status']);
        $q=$db->prepare("SELECT causation_id FROM workspace_events WHERE id=?");
        $q->execute([$fresh['id']]);
        self::assertSame($prior['id'],$q->fetchColumn());
        $this->denied(fn()=>$run('export',['active'=>false]),'not_permitted');
    }
}
