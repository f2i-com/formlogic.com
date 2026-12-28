<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FormLogic\Controllers\ResponseController;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\FormService;
use FormLogic\Services\NativeTableFormBridge;
use FormLogic\Services\ResponseService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class DashboardActivityTest extends TestCase
{
    private string $dir;
    private SQLiteConnection $sqlite;
    private FormService $forms;
    private ResponseService $responses;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/fl-activity-' . bin2hex(random_bytes(8));
        $this->sqlite = new SQLiteConnection($this->dir);
        // Stand in for shared MySQL metadata only. Each form uses its own real SQLite file.
        $shared = new PDO('sqlite::memory:');
        $shared->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $shared->exec('CREATE TABLE forms (id TEXT PRIMARY KEY COLLATE NOCASE, user_id TEXT)');
        $shared->exec("INSERT INTO forms VALUES ('mine', 'alice'), ('theirs', 'bob')");
        $shared->exec('CREATE TABLE form_analytics (form_id TEXT, views INTEGER, starts INTEGER, completions INTEGER)');
        $mysql = $this->createStub(MySQLConnection::class);
        $mysql->method('getConnection')->willReturn($shared);
        $this->forms = new FormService($mysql, $this->sqlite);
        $this->responses = new ResponseService($mysql, $this->sqlite);
    }

    protected function tearDown(): void
    {
        $this->sqlite->closeAll();
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private function request(array $query, ?string $user = 'alice'): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/dashboard/activity')
            ->withQueryParams($query);
        if ($user !== null) {
            $request = $request->withAttribute('userId', $user);
        }
        $controller = new ResponseController($this->responses, $this->forms, $this->sqlite);
        return $controller->dashboardActivity($request, new Response());
    }

    public function testUnauthenticatedRequestsFailBeforeLookingUpForms(): void
    {
        $this->forms = $this->createMock(FormService::class);
        $this->forms->expects(self::never())->method('ownerOf');
        self::assertSame(401, $this->request(['ids' => ['mine']], null)->getStatusCode());
    }

    public static function invalidQueries(): iterable
    {
        yield 'missing IDs' => [[]];
        yield 'scalar' => [['ids' => 'mine']];
        yield 'empty list' => [['ids' => []]];
        yield 'non-list' => [['ids' => ['key' => 'mine']]];
        yield 'nested array' => [['ids' => ['mine', ['theirs']]]];
        yield 'empty ID' => [['ids' => ['mine', '']]];
        yield 'overlong ID' => [['ids' => [str_repeat('a', 129)]]];
        yield 'too many even before deduplication' => [['ids' => array_fill(0, 33, 'mine')]];
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidBatchesAreRejectedBeforeDoingAnyWork(array $query): void
    {
        $this->forms = $this->createMock(FormService::class);
        $this->forms->expects(self::never())->method('ownerOf');
        self::assertSame(400, $this->request($query)->getStatusCode());
    }

    public function testOnlyExactOwnedIdsAreCountedAndDuplicatesAreReadOnce(): void
    {
        $bridge = $this->createMock(NativeTableFormBridge::class);
        $binding = ['formId' => 'mine', 'appId' => 'app', 'table' => 'jobs'];
        $bridge->expects(self::once())->method('resolveBinding')->with('mine')->willReturn($binding);
        $bridge->expects(self::once())->method('countResponses')->with($binding, null)->willReturn(7);
        $this->responses->setNativeTableBridge($bridge);

        $ids = array_merge(['theirs', 'missing', 'MINE'], array_fill(0, 29, 'mine'));
        $response = $this->request(['ids' => $ids]);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['activity' => ['mine' => [
            'totalResponses' => 7, 'lastResponseAt' => null, 'lastResponseId' => null, 'responsesByDate' => [],
        ]]], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));

        $other = $this->request(['ids' => ['mine', 'missing']], 'bob');
        self::assertSame('{"activity":{}}', (string) $other->getBody());
    }

    public function testLookupAndDatabaseFailuresAreOmittedButAnEmptyOwnedFormIsIncluded(): void
    {
        $this->forms = $this->createStub(FormService::class);
        $this->forms->method('ownerOf')->willReturnCallback(static fn (string $id): string =>
            $id === 'lookup-error' ? throw new \PDOException('lookup failed') : 'alice'
        );
        $bridge = $this->createStub(NativeTableFormBridge::class);
        $bridge->method('resolveBinding')->willReturnCallback(static fn (string $id): ?array =>
            $id === 'broken' ? ['formId' => $id] : null
        );
        $bridge->method('countResponses')->willThrowException(new \PDOException('count failed'));
        $this->responses->setNativeTableBridge($bridge);
        $response = $this->request(['ids' => ['lookup-error', 'broken', 'empty']]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['activity' => ['empty' => [
            'totalResponses' => 0, 'lastResponseAt' => null, 'lastResponseId' => null, 'responsesByDate' => [],
        ]]], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
        self::assertFalse($this->sqlite->formDatabaseExists('empty'));
    }

    public static function offsets(): iterable
    {
        yield 'east of UTC' => ['330', 330];
        yield 'west of UTC' => ['-210', -210];
        yield 'maximum offset' => ['840', 840];
        yield 'out of range defaults to UTC' => ['841', 0];
        yield 'malformed defaults to UTC' => ['bad', 0];
    }

    #[DataProvider('offsets')]
    public function testActivityMatchesAnalyticsAtLocalMidnightAndOnlyReturnsAggregates(string $offset, int $minutes): void
    {
        $zone = new DateTimeZone(sprintf('%+03d:%02d', intdiv($minutes, 60), abs($minutes) % 60));
        $today = new DateTimeImmutable('today', $zone);
        $utc = static fn (DateTimeImmutable $local): string => $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $first = $today->modify('-30 days');
        $yesterday = $today->modify('-1 day');
        $last = $yesterday->setTime(0, 1, 23);
        $insert = $this->sqlite->getFormDatabase('mine')->prepare(
            'INSERT INTO responses (id, submitted_at, answers, metadata) VALUES (?, ?, ?, ?)'
        );
        foreach ([$last, $first->modify('-1 second'), $yesterday, $first, $yesterday->modify('-1 second')] as $i => $when) {
            $insert->execute(["response-$i", $utc($when), '{"note":"private answer"}', '{"completionTime":42}']);
        }

        $response = $this->request(['ids' => ['mine'], 'tzOffsetMinutes' => $offset]);
        self::assertSame(200, $response->getStatusCode());
        $expected = [
            'totalResponses' => 5,
            'lastResponseAt' => $utc($last),
            'responsesByDate' => [
                ['date' => $first->format('Y-m-d'), 'count' => 1],
                ['date' => $today->modify('-2 days')->format('Y-m-d'), 'count' => 1],
                ['date' => $yesterday->format('Y-m-d'), 'count' => 2],
            ],
        ];
        $activity = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR)['activity'];
        // The newest one's name, for Home's link to it, and nothing of what it says.
        self::assertSame('response-0', $activity['mine']['lastResponseId']);
        self::assertSame($this->responses->getFormResponses('mine', ['limit' => 1])[0]['id'], $activity['mine']['lastResponseId']);
        unset($activity['mine']['lastResponseId']);
        self::assertSame(['mine' => $expected], $activity);
        $analytics = $this->responses->getFormAnalytics('mine', ['tzOffsetMinutes' => $offset]);
        foreach ($expected as $key => $value) {
            self::assertSame($value, $analytics[$key], $key);
        }
    }
}
