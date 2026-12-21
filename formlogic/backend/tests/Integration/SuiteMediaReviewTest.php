<?php
declare(strict_types=1);
namespace FormLogic\Tests\Integration;

use FormLogic\Services\Workspace\MediaInbox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SuitePeerFixture.php';
require_once __DIR__.'/MediaFixture.php';

final class SuiteMediaReviewTest extends TestCase
{
    use SuitePeerFixture, MediaFixture;

    public static function cases(): iterable
    {
        foreach (MediaInbox::PLANS as $id=>$_) {
            foreach (['acknowledge','decline'] as $op) yield "$id-$op"=>[$id,$op];
        }
    }

    #[DataProvider('cases')]
    public function testPublishedMedia(string $id,string $op): void
    {
        $consent=['confirmedMedia'=>true,$id==='C252'?'checkPeriodConfirmed':'confirmedPrivate'=>true];
        if ($id==='C255') $consent['scheduledFor']=self::DAY.'T09:00';
        $this->peerCase($id,$op,'SUITES_MEDIA_REVIEW',$id==='C252'?'ledger':'private',$consent,
            function(string $a,string $b) use ($id): callable {
                $this->seedGuests($id,$a,$b);
                $table=match($id) {
                    'C214','C419'=>'productions','C241'=>'shows','C252'=>'products','C255'=>'rooms',
                    'C262'=>'episodes','C424'=>'projects','C429'=>'languages',
                };
                return fn(string $target)=>$this->seed($b,"UPDATE $table SET version=version+1 WHERE id=?",[$target]);
            },static function(array $facts) use ($id): void {
                self::assertNotEmpty($facts);
                foreach ($facts as $name=>$value) {
                    if (str_ends_with($name,'_ref')) self::assertMatchesRegularExpression('/^[a-f0-9]{40,64}$/D',$value);
                }
                if ($id==='C252') self::assertSame('120',$facts['quantity']);
                if ($id==='C255') self::assertSame(6,$facts['duration_min']);
                if ($id==='C241') self::assertSame(60,$facts['duration_min']);
                if ($id==='C424') self::assertArrayNotHasKey('due_at',$facts);
                if ($id==='C214') self::assertArrayNotHasKey('stage_ref',$facts);
            });
    }
}
