<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Controllers\AppPublicController;
use FormLogic\Controllers\ExternalApiController;
use FormLogic\Controllers\ResponseController;
use FormLogic\Database\MySQLConnection;
use FormLogic\Database\SQLiteConnection;
use FormLogic\Services\AppDomainService;
use FormLogic\Services\AppResponseService;
use FormLogic\Services\AppUserService;
use FormLogic\Services\FormSqliteDatabaseService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\NativeTableFormBridge;
use FormLogic\Services\ResponseService;
use FormLogic\Services\ScriptRejection;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

/**
 * What saving a record accepts and what it writes, by every way there is to save one: the form's
 * page, an app, an app's queue, the API and an import; with the records in the form's own database
 * and in a table of the app's.
 */
final class ResponseSaveRulesTest extends E2eeTestCase
{
    private static NativeAppService $native;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$native = new NativeAppService(self::$tmpRoot . '/native');
        self::$responses->setNativeTableBridge(new NativeTableFormBridge(self::$pdo, self::$native));
    }

    /** @param list<array<string, mixed>> $fields */
    private function form(array $fields): string
    {
        return (string) self::$forms->createForm(['title' => 'Rules', 'userId' => $this->userId, 'status' => 'published', 'fields' => array_map(static fn (array $f): array => $f + ['label' => ucfirst($f['id']), 'required' => false], $fields)])['id'];
    }

    /** @return array<string, mixed> */
    private function app(string ...$formIds): array
    {
        return self::$apps->createApp(['name' => 'Rules', 'status' => 'published', 'formIds' => $formIds], $this->userId);
    }

    private function moveToATable(string $appId): void
    {
        (new FormSqliteDatabaseService(self::$mysql, self::$sqlite, self::$apps, self::$forms, self::$native))->enableForApp($appId, $this->userId);
    }

    private function request(array $body, string $method = 'POST'): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($method, '/x')
            ->withAttribute('userId', $this->userId)
            ->withAttribute('apiKeyScopes', ['responses:read', 'responses:manage'])
            ->withParsedBody($body);
    }

    private function page(?ResponseService $responses = null): ResponseController
    {
        return new ResponseController($responses ?? self::$responses, self::$forms, self::$sqlite, null, null, null, self::$apps, self::$mysql);
    }

    private function inApp(?ResponseService $responses = null): AppPublicController
    {
        $responses ??= self::$responses;
        return new AppPublicController(self::$apps, new AppUserService(self::$mysql), new AppResponseService(self::$mysql, self::$sqlite, $responses, null, self::$forms), self::$forms, $responses, self::$mysql, self::$sqlite, new AppDomainService(self::$mysql));
    }

    private function api(?ResponseService $responses = null): ExternalApiController
    {
        return new ExternalApiController(self::$forms, $responses ?? self::$responses, self::$webhooks, mysql: self::$mysql);
    }

    /** @return array<string, mixed> */
    private static function read(ResponseInterface $response): array
    {
        return ['code' => $response->getStatusCode()] + (json_decode((string) $response->getBody(), true) ?? []);
    }

    /** @var array<string, string> */
    private array $onAPage = [];

    /** The same form outside any app: one in an app has no page of its own. */
    private function onAPage(string $formId): string
    {
        return $this->onAPage[$formId] ??= $this->form(self::$forms->getForm($formId)['fields']);
    }

    /** @return array<string, array<string, mixed>> the same answers sent by the page, an app and the API */
    private function sendEverywhere(array $app, string $formId, array $answers, array $more = []): array
    {
        $body = ['answers' => $answers] + $more;
        return [
            'page' => self::read($this->page()->create($this->request($body), new SlimResponse(), ['formId' => $this->onAPage($formId)])),
            'app' => self::read($this->inApp()->createResponse($this->request($body), new SlimResponse(), ['slug' => $app['slug'], 'formId' => $formId])),
            'api' => self::read($this->api()->submitResponse($this->request($body), new SlimResponse(), ['formId' => $formId])),
        ];
    }

    private function patch(array $app, string $formId, string $id, array $body): array
    {
        return self::read($this->inApp()->updateResponseById($this->request($body, 'PATCH'), new SlimResponse(), ['slug' => $app['slug'], 'formId' => $formId, 'id' => $id]));
    }

    /** @return array<string, mixed> */
    private function answers(string $formId, string $id): array
    {
        return self::$responses->getResponse($formId, $id)['answers'];
    }

    /** A ResponseService in which the answers named "bad" meet a fault in the code. */
    private function faulty(): ResponseService
    {
        return new class (self::$mysql, self::$sqlite) extends ResponseService {
            public bool $isFixed = false;

            public function __construct(MySQLConnection $mysql, SQLiteConnection $sqlite)
            {
                parent::__construct($mysql, $sqlite);
            }

            public function createResponse(string $formId, array $data, ?string $script = null, ?string $sourceRunId = null, ?int $quotaLimit = null): array|ScriptRejection
            {
                if (!$this->isFixed && ($data['answers']['name'] ?? '') === 'bad') {
                    throw new \TypeError('secret_function(): Argument #1 must be of type string');
                }
                return parent::createResponse($formId, $data, $script, $sourceRunId, $quotaLimit);
            }
        };
    }

    public function testAPhoneNumberSentAsANumberIsRefusedByNameAndItsKeyIsFree(): void
    {
        $formId = $this->form([['id' => 'name', 'type' => 'short_text'], ['id' => 'phone', 'type' => 'phone']]);
        $app = $this->app($formId);

        foreach ($this->sendEverywhere($app, $formId, ['phone' => 61400000001], ['idempotencyKey' => 'one-try']) as $route => $answer) {
            $this->assertSame(400, $answer['code'], $route . ': ' . json_encode($answer));
            $this->assertArrayHasKey('phone', $answer['errors'], $route);
        }
        $again = $this->sendEverywhere($app, $formId, ['phone' => '+61400000001'], ['idempotencyKey' => 'one-try']);
        $this->assertSame([201, 201, 201], array_column($again, 'code'), json_encode($again));
    }

    public function testAFaultGivesTheKeyBackAndStopsNothingElseInABatch(): void
    {
        $formId = $this->form([['id' => 'name', 'type' => 'short_text']]);
        $app = $this->app($formId);

        $faulty = $this->faulty();
        $send = fn (): array => self::read($this->inApp($faulty)->createResponse($this->request(['answers' => ['name' => 'bad'], 'idempotencyKey' => 'app-try']), new SlimResponse(), ['slug' => $app['slug'], 'formId' => $formId]));
        $first = $send();
        $this->assertSame(500, $first['code']);
        $this->assertStringNotContainsString('secret_function', (string) json_encode($first));
        $faulty->isFixed = true;
        $this->assertSame(201, $send()['code'], 'the same key');

        $faulty = $this->faulty();
        $routes = $this->page($faulty);
        $page = $this->onAPage($formId);
        $send = fn (): ResponseInterface => $routes->create($this->request(['answers' => ['name' => 'bad'], 'idempotencyKey' => 'page-try']), new SlimResponse(), ['formId' => $page]);
        try {
            $this->assertSame(500, $send()->getStatusCode());
        } catch (\TypeError) {
            // Slim's handler answers for it.
        }
        $faulty->isFixed = true;
        $this->assertSame(201, $send()->getStatusCode(), 'the same key');

        $items = array_map(static fn (string $name): array => ['formId' => $formId, 'answers' => ['name' => $name], 'idempotencyKey' => "queue-$name"], ['x', 'bad', 'z']);
        $queue = self::read($this->inApp($this->faulty())->syncBatch($this->request(['items' => $items]), new SlimResponse(), ['slug' => $app['slug']]));
        $this->assertSame([true, false, true], array_column($queue['results'], 'success'));

        $batch = self::read($this->api($this->faulty())->batchSubmitResponses($this->request(['responses' => array_map(static fn (array $i): array => ['answers' => $i['answers']], $items)]), new SlimResponse(), ['formId' => $formId]));
        $this->assertSame([true, false, true], array_column($batch['results'], 'success'));
        $this->assertStringNotContainsString('secret_function', (string) json_encode($batch));
    }

    public function testAnEditOfOneFieldLeavesAListOrAPlaceInATableAsItWas(): void
    {
        $formId = $this->form([
            ['id' => 'name', 'type' => 'short_text'],
            ['id' => 'likes', 'type' => 'checkboxes', 'properties' => ['options' => [['value' => 'tea', 'label' => 'Tea'], ['value' => 'cake', 'label' => 'Cake']]]],
            ['id' => 'place', 'type' => 'location'],
        ]);
        $app = $this->app($formId);
        $this->moveToATable($app['id']);
        $id = (string) self::$responses->createResponse($formId, ['answers' => ['name' => 'Ada', 'likes' => ['tea', 'cake'], 'place' => ['latitude' => -33.5, 'longitude' => 151.25]]])['id'];

        $answer = $this->patch($app, $formId, $id, ['answers' => ['name' => 'Bea']]);

        $this->assertSame(200, $answer['code'], json_encode($answer));
        $this->assertEquals(['name' => 'Bea', 'likes' => ['tea', 'cake'], 'place' => ['latitude' => -33.5, 'longitude' => 151.25]], $this->answers($formId, $id));
    }

    public function testASubmitterDoesNotChooseTheStatus(): void
    {
        $formId = $this->form([['id' => 'name', 'type' => 'short_text']]);
        $app = $this->app($formId);
        $this->moveToATable($app['id']);

        foreach ($this->sendEverywhere($app, $formId, ['name' => 'Ada'], ['status' => 'approved']) as $route => $answer) {
            $this->assertSame(201, $answer['code'], $route . ': ' . json_encode($answer));
        }
        $this->assertSame(['submitted'], array_values(array_unique(array_column(self::$responses->getFormResponses($formId, ['limit' => 10]), 'status'))));
    }

    public function testAnEditIsNotRefusedForWhatWasWrongAlready(): void
    {
        $field = ['id' => 'name', 'type' => 'short_text', 'label' => 'Name', 'required' => false];
        $late = ['id' => 'reason', 'type' => 'short_text', 'label' => 'Reason'];
        $formId = $this->form([$field, $late]);
        $app = $this->app($formId);
        $id = (string) self::$responses->createResponse($formId, ['answers' => ['name' => 'Ada']])['id'];
        self::$forms->updateForm($formId, ['fields' => [$field, $late + ['required' => true]]]);

        $this->assertSame(200, $this->patch($app, $formId, $id, ['answers' => ['name' => 'Bea']])['code']);
        $viaApi = self::read($this->api()->updateResponse($this->request(['answers' => ['name' => 'Cy']], 'PATCH'), new SlimResponse(), ['formId' => $formId, 'responseId' => $id, 'id' => $id]));
        $this->assertSame(200, $viaApi['code'], json_encode($viaApi));
        $this->assertSame('Cy', $this->answers($formId, $id)['name']);

        $blanked = $this->patch($app, $formId, $id, ['answers' => ['reason' => '']]);
        $this->assertSame(400, $blanked['code'], 'what it sends is still checked');
        $this->assertArrayHasKey('reason', $blanked['errors']);
    }

    public function testAnEditKeepsWhatAHiddenFieldHadAndFillsOneThatHadNothing(): void
    {
        $name = ['id' => 'name', 'type' => 'short_text', 'label' => 'Name', 'required' => false];
        $hidden = static fn (string $default): array => ['id' => 'source', 'type' => 'hidden', 'label' => 'Source', 'required' => false, 'properties' => ['defaultValue' => $default]];
        $formId = $this->form([$name, $hidden('spring')]);
        $app = $this->app($formId);
        $id = (string) $this->sendEverywhere($app, $formId, ['name' => 'Ada'])['app']['response']['id'];
        $this->assertSame('spring', $this->answers($formId, $id)['source']);
        $bare = (string) self::$responses->createResponse($formId, ['answers' => ['name' => 'Old']])['id'];
        self::$forms->updateForm($formId, ['fields' => [$name, $hidden('autumn')]]);

        $edits = [
            'app' => fn (string $rid, string $to): array => $this->patch($app, $formId, $rid, ['answers' => ['name' => $to]]),
            'api' => fn (string $rid, string $to): array => self::read($this->api()->updateResponse($this->request(['answers' => ['name' => $to]], 'PATCH'), new SlimResponse(), ['formId' => $formId, 'responseId' => $rid, 'id' => $rid])),
            // The owner's screen sends every answer it shows, and a hidden one is not shown.
            'page' => fn (string $rid, string $to): array => self::read($this->page()->update($this->request(['answers' => ['name' => $to]], 'PUT'), new SlimResponse(), ['formId' => $formId, 'id' => $rid])),
        ];
        foreach ($edits as $route => $edit) {
            $this->assertSame(200, $edit($id, "by $route")['code'], $route);
            $this->assertEquals(['name' => "by $route", 'source' => 'spring'], $this->answers($formId, $id), $route);
        }
        $edits['app']($bare, 'Old, changed');
        $this->assertSame('autumn', $this->answers($formId, $bare)['source']);
    }

    public function testAnImportWorksOutItsCalculatedFields(): void
    {
        $fields = [
            ['id' => 'price', 'type' => 'number'],
            ['id' => 'total', 'type' => 'calculated', 'properties' => ['calculationExpression' => 'price * 2']],
            ['id' => 'grand', 'type' => 'calculated', 'properties' => ['calculationExpression' => 'total + 1']],
        ];
        $formId = $this->form($fields);
        $form = self::$forms->getForm($formId);

        $csv = self::$responses->importResponses($formId, [['5'], ['7']], [0 => 'price'], $form['fields']);
        $this->assertSame(2, $csv['created'], json_encode($csv));
        $batch = self::$responses->batchImportResponses($formId, [['clientKey' => 'k', 'answers' => ['price' => 9]]], $form['fields'], $this->userId);
        $this->assertSame(1, $batch['created'], json_encode($batch));

        $got = array_map(static fn (array $r): array => [$r['answers']['price'], $r['answers']['total'] ?? null, $r['answers']['grand'] ?? null], self::$responses->getFormResponses($formId, ['limit' => 10]));
        sort($got);
        $this->assertEquals([[5, 10, 11], [7, 14, 15], [9, 18, 19]], $got);
    }

    public function testACsvImportLinksItsRecords(): void
    {
        $clients = $this->form([['id' => 'name', 'type' => 'short_text']]);
        $formId = $this->form([['id' => 'client', 'type' => 'linked_record', 'properties' => ['targetFormId' => $clients]]]);
        $ann = (string) self::$responses->createResponse($clients, ['answers' => ['name' => 'Ann']])['id'];

        $this->assertSame(1, self::$responses->importResponses($formId, [[$ann]], [0 => 'client'], self::$forms->getForm($formId)['fields'])['created']);

        $links = self::$pdo->prepare('SELECT target_response_id FROM response_links WHERE source_form_id = ?');
        $links->execute([$formId]);
        $this->assertSame([$ann], $links->fetchAll(PDO::FETCH_COLUMN));
    }

    public function testASliderEndsWhereItSaysByEitherName(): void
    {
        $formId = $this->form([
            ['id' => 'years', 'type' => 'scale', 'properties' => ['min' => 1, 'max' => 30]],
            ['id' => 'nps', 'type' => 'scale', 'properties' => ['min' => 0, 'max' => 10]],
            ['id' => 'stars', 'type' => 'scale', 'properties' => ['min' => 1, 'max' => 5]],
            ['id' => 'both', 'type' => 'scale', 'properties' => ['scaleStart' => 2, 'scaleEnd' => 4, 'min' => 0, 'max' => 9]],
            ['id' => 'plain', 'type' => 'scale'],
        ]);
        $app = $this->app($formId);
        foreach ($this->sendEverywhere($app, $formId, ['years' => 30, 'nps' => 0, 'stars' => 5, 'both' => 4, 'plain' => 10]) as $route => $answer) {
            $this->assertSame(201, $answer['code'], $route . ': ' . json_encode($answer));
        }
        foreach ($this->sendEverywhere($app, $formId, ['years' => 31, 'nps' => 11, 'stars' => 7, 'both' => 5, 'plain' => 0]) as $route => $answer) {
            $this->assertSame(400, $answer['code'], $route);
            $this->assertCount(5, $answer['errors'], $route . ': ' . json_encode($answer));
        }
    }

    public function testALinkedRecordOfATableKeyedByNumbersOpensAndSaves(): void
    {
        $clients = $this->form([['id' => 'name', 'type' => 'short_text']]);
        $jobs = $this->form([
            ['id' => 'title', 'type' => 'short_text'],
            ['id' => 'client_id', 'type' => 'linked_record', 'properties' => ['targetFormId' => $clients, 'displayFieldIds' => ['name']]],
            ['id' => 'others', 'type' => 'linked_record', 'properties' => ['targetFormId' => $clients, 'allowMultiple' => true]],
        ]);
        $app = $this->app($this->form([['id' => 'note', 'type' => 'short_text']]));
        $this->moveToATable($app['id']);
        foreach ([$clients, $jobs] as $formId) {
            self::$apps->addFormToApp($app['id'], $formId, 'Of a table');
        }
        self::$native->withDatabase($app['id'], static fn (PDO $db) => $db->exec("CREATE TABLE clients (id INTEGER PRIMARY KEY, name TEXT); INSERT INTO clients (name) VALUES ('Ann'), ('Bo');
            CREATE TABLE jobs (id INTEGER PRIMARY KEY, title TEXT, client_id INTEGER, others TEXT); INSERT INTO jobs (title, client_id, others) VALUES ('Roof', 1, '[1,2]')"));
        $databases = new FormSqliteDatabaseService(self::$mysql, self::$sqlite, self::$apps, self::$forms, self::$native);
        $databases->linkExistingFormToTable($clients, $app['id'], 'clients', $this->userId);
        $databases->linkExistingFormToTable($jobs, $app['id'], 'jobs', $this->userId);

        $read = $this->answers($jobs, '1');
        $this->assertSame('1', $read['client_id']);
        $this->assertSame(['1', '2'], $read['others']);

        // As it was read, and as a client that knows the table sends it.
        foreach (['2', 1] as $sent) {
            $saved = $this->patch($app, $jobs, '1', ['answers' => ['client_id' => $sent, 'others' => [$sent]]]);
            $this->assertSame(200, $saved['code'], json_encode($saved));
            $this->assertSame((string) $sent, $this->answers($jobs, '1')['client_id']);
            // What a client's page lists its jobs by.
            $links = self::$pdo->prepare("SELECT target_response_id FROM response_links WHERE source_form_id = ? AND source_response_id = '1' AND field_id = 'client_id'");
            $links->execute([$jobs]);
            $this->assertSame([(string) $sent], array_map('strval', $links->fetchAll(PDO::FETCH_COLUMN)));
        }
        $new = $this->sendEverywhere($app, $jobs, ['title' => 'New', 'client_id' => 2]);
        $this->assertSame('2', $this->answers($this->onAPage($jobs), (string) $new['page']['response']['id'])['client_id']);
        unset($new['page']);
        foreach ($new as $route => $answer) {
            $this->assertSame(201, $answer['code'], $route . ': ' . json_encode($answer));
            $this->assertSame('2', $this->answers($jobs, (string) $answer['response']['id'])['client_id'], $route);
        }
    }
}
