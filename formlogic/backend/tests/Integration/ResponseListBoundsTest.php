<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Controllers\AppPublicController;
use FormLogic\Controllers\ExternalApiController;
use FormLogic\Controllers\ResponseController;
use FormLogic\Controllers\WebhookController;
use FormLogic\Services\AppDomainService;
use FormLogic\Services\AppResponseService;
use FormLogic\Services\AppUserService;
use FormLogic\Services\FormSqliteDatabaseService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\NativeTableFormBridge;
use FormLogic\Services\ResponseService;
use PDO;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

/**
 * Which records a list, a count and a form's analytics take when they are asked for some of them:
 * those of a range of answers or of dates, from the whole form and not from the page that was read,
 * wherever the form keeps its records. And what those routes say to a request that is no such thing.
 */
final class ResponseListBoundsTest extends E2eeTestCase
{
    private static NativeAppService $native;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$native = new NativeAppService(self::$tmpRoot . '/native');
        self::$responses = new ResponseService(self::$mysql, self::$sqlite, webhookService: self::$webhooks);
        self::$responses->setNativeTableBridge(new NativeTableFormBridge(self::$pdo, self::$native));
    }

    /** @param list<array<string, mixed>> $fields */
    private function form(array $fields, string $title = 'Sales'): string
    {
        return (string) self::$forms->createForm(['title' => $title, 'userId' => $this->userId, 'status' => 'published', 'fields' => array_map(static fn (array $f): array => $f + ['label' => ucfirst($f['id']), 'required' => false], $fields)])['id'];
    }

    /** Ten sales a day apart, each made at 15:30 UTC: 1000 on the first of June, 0 on the tenth. */
    private function sales(): string
    {
        $formId = $this->form([['id' => 'name', 'type' => 'short_text'], ['id' => 'price', 'type' => 'number']]);
        $at = self::$sqlite->getFormDatabase($formId)->prepare('UPDATE responses SET submitted_at = ?, updated_at = ? WHERE id = ?');
        foreach (range(1, 10) as $day) {
            $id = self::$responses->createResponse($formId, ['answers' => ['name' => "s$day", 'price' => $day === 1 ? 1000 : 10 - $day]])['id'];
            $made = sprintf('2026-06-%02d 15:30:00', $day);
            $at->execute([$made, $made, $id]);
        }
        return $formId;
    }

    private function moveToATable(string ...$formIds): array
    {
        $app = self::$apps->createApp(['name' => 'Shop', 'status' => 'published', 'formIds' => $formIds], $this->userId);
        (new FormSqliteDatabaseService(self::$mysql, self::$sqlite, self::$apps, self::$forms, self::$native))->enableForApp($app['id'], $this->userId);
        foreach ($formIds as $formId) {
            self::$sqlite->getFormDatabase($formId)->exec('DELETE FROM responses');
        }
        return $app;
    }

    /** @return list<string> */
    private static function names(array $responses): array
    {
        $names = array_map(static fn (array $r): string => $r['answers']['name'], $responses);
        sort($names, SORT_NATURAL);
        return $names;
    }

    private function request(array $query = [], array $body = []): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest($body === [] ? 'GET' : 'POST', '/x')
            ->withAttribute('userId', $this->userId)
            ->withAttribute('apiKeyScopes', ['responses:read', 'responses:manage', 'webhooks:manage'])
            ->withQueryParams($query)->withParsedBody($body);
    }

    private function api(): ExternalApiController
    {
        return new ExternalApiController(self::$forms, self::$responses, self::$webhooks, mysql: self::$mysql);
    }

    private function owners(): ResponseController
    {
        return new ResponseController(self::$responses, self::$forms, self::$sqlite, null, null, null, self::$apps, self::$mysql);
    }

    private function inApp(): AppPublicController
    {
        return new AppPublicController(self::$apps, new AppUserService(self::$mysql), new AppResponseService(self::$mysql, self::$sqlite, self::$responses, null, self::$forms), self::$forms, self::$responses, self::$mysql, self::$sqlite, new AppDomainService(self::$mysql));
    }

    private static function body(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    public function testARangeOfAnswersIsLookedForInTheWholeForm(): void
    {
        $formId = $this->sales();
        $check = function () use ($formId): void {
            // The newest nine are all under 100, and the one that is not was past the page.
            $dear = ['answersGte' => ['price' => '100'], 'limit' => 3];
            $this->assertSame(['s1'], self::names(self::$responses->getFormResponses($formId, $dear)));
            $counted = self::$responses->getFormResponsesSearchable($formId, '', [], $dear);
            $this->assertSame([['s1'], 1], [self::names($counted['responses']), $counted['total']]);
            // Whole pages, one after the other, and nine as text is not under ten.
            $cheap = ['answersLte' => ['price' => '10'], 'limit' => 4, 'sort' => 'submittedAt', 'sortDir' => 'asc'];
            $this->assertSame(['s2', 's3', 's4', 's5'], self::names(self::$responses->getFormResponses($formId, $cheap)));
            $second = self::$responses->getFormResponsesSearchable($formId, '', [], $cheap + ['offset' => 4]);
            $this->assertSame([['s6', 's7', 's8', 's9'], 9], [self::names($second['responses']), $second['total']]);
        };
        $check();
        $this->moveToATable($formId);
        $check();
    }

    public function testFromAndToAreDaysOrTimesHoweverTheyAreWritten(): void
    {
        $formId = $this->sales();
        $cases = [
            [['s3', 's4'], ['from' => '2026-06-03', 'to' => '2026-06-04']],
            [['s4'], ['from' => '2026-06-04', 'to' => '2026-06-04']],
            [['s9', 's10'], ['from' => '2026-06-09T00:00:00Z']],
            [['s1', 's2'], ['to' => '2026-06-02T15:30:00.000Z']],
            [['s1'], ['to' => '2026-06-02T15:29:59Z']],
            // 15:30 on the ninth in UTC is half past one on the tenth in Sydney.
            [['s9', 's10'], ['from' => '2026-06-10T01:30:00+10:00']],
        ];
        $check = function () use ($formId, $cases): void {
            foreach ($cases as [$expected, $bounds]) {
                $said = json_encode($bounds);
                $this->assertSame($expected, self::names(self::$responses->getFormResponses($formId, $bounds)), $said);
                $this->assertSame(count($expected), self::$responses->getFormResponsesSearchable($formId, '', [], $bounds)['total'], $said);
            }
            foreach (['yesterday', '2026-02-31', '2026-06-10T01:30:00 10:00', ['2026-06-01']] as $nonsense) {
                foreach (['listResponses', 'analytics'] as $route) {
                    $answer = $this->api()->$route($this->request(['from' => $nonsense]), new SlimResponse(), ['formId' => $formId]);
                    $this->assertSame(400, $answer->getStatusCode(), $route . ' ' . json_encode($nonsense));
                }
            }
        };
        $check();
        $this->moveToATable($formId);
        $check();
    }

    public function testATableOfTheAppsOwnIsReadByDatesHoweverItWritesThem(): void
    {
        $app = $this->moveToATable($this->form([['id' => 'name', 'type' => 'short_text']]));
        self::$native->withDatabase($app['id'], static fn (PDO $db) => $db->exec("CREATE TABLE visits (id INTEGER PRIMARY KEY, name TEXT, created_at TEXT);
            INSERT INTO visits (name, created_at) VALUES ('iso', '2026-06-02T15:30:00Z'), ('day', '2026-06-02'), ('zoned', '2026-06-02T15:30:00.000Z'), ('next', '2026-06-03T00:00:00Z')"));
        $formId = $this->form([['id' => 'name', 'type' => 'short_text']]);
        self::$apps->addFormToApp($app['id'], $formId, 'Visits');
        (new FormSqliteDatabaseService(self::$mysql, self::$sqlite, self::$apps, self::$forms, self::$native))->linkExistingFormToTable($formId, $app['id'], 'visits', $this->userId);

        $this->assertSame(['day', 'iso', 'zoned'], self::names(self::$responses->getFormResponses($formId, ['from' => '2026-06-02', 'to' => '2026-06-02'])));
        $this->assertSame(['iso', 'next', 'zoned'], self::names(self::$responses->getFormResponses($formId, ['from' => '2026-06-02T12:00:00Z'])));
        $this->assertSame(['day'], self::names(self::$responses->getFormResponses($formId, ['to' => '2026-06-02T12:00:00Z'])));
        $this->assertSame([['date' => '2026-06-02', 'count' => 3], ['date' => '2026-06-03', 'count' => 1]], self::$responses->getFormAnalytics($formId, ['from' => '2026-06-01'])['responsesByDate']);
    }

    public function testAnalyticsAreOfTheDaysAskedForWhereverTheRecordsAre(): void
    {
        $formId = $this->sales();
        $now = (string) self::$responses->createResponse($formId, ['answers' => ['name' => 'now', 'price' => 1]])['id'];
        $views = self::$pdo->prepare('INSERT INTO form_analytics (id, form_id, date, views, starts, completions) VALUES (UUID(), ?, ?, ?, 0, 0)
            ON DUPLICATE KEY UPDATE views = VALUES(views)');
        $views->execute([$formId, '2026-06-03', 4]);
        $views->execute([$formId, '2026-07-01', 90]);
        $check = function () use ($formId, $now): void {
            $all = self::$responses->getFormAnalytics($formId);
            $this->assertSame([11, 94], [$all['totalResponses'], $all['totalViews']]);
            $this->assertSame([['date' => gmdate('Y-m-d', strtotime(self::$responses->getResponse($formId, $now)['submittedAt'] . ' UTC')), 'count' => 1]], $all['responsesByDate']);
            $this->assertSame(self::$responses->getResponse($formId, $now)['submittedAt'], $all['lastResponseAt']);

            $answer = self::body($this->api()->analytics($this->request(['from' => '2026-06-03', 'to' => '2026-06-04']), new SlimResponse(), ['formId' => $formId]))['analytics'];
            $this->assertSame([2, 4, '2026-06-04 15:30:00'], [$answer['totalResponses'], $answer['totalViews'], $answer['lastResponseAt']]);
            $this->assertSame([['date' => '2026-06-03', 'count' => 1], ['date' => '2026-06-04', 'count' => 1]], $answer['responsesByDate']);
            // The caller's days: 15:30 UTC is the next day in Sydney.
            $sydney = self::$responses->getFormAnalytics($formId, ['from' => '2026-06-04', 'to' => '2026-06-04', 'tzOffsetMinutes' => 600]);
            $this->assertSame([['date' => '2026-06-04', 'count' => 1]], $sydney['responsesByDate']);
            $this->assertSame('2026-06-03 15:30:00', $sydney['lastResponseAt']);

            $home = self::$responses->getFormActivity($formId, 0);
            $this->assertSame([11, $all['lastResponseAt'], $all['responsesByDate']], [$home['totalResponses'], $home['lastResponseAt'], $home['responsesByDate']]);
        };
        $check();
        $this->moveToATable($formId);
        $check();
    }

    public function testTwoLinksToOneFormEachNameItsRecordsTheirOwnWay(): void
    {
        $people = $this->form([['id' => 'name', 'type' => 'short_text'], ['id' => 'mail', 'type' => 'email']], 'People');
        $link = static fn (string $id, string $shows): array => ['id' => $id, 'type' => 'linked_record', 'properties' => ['targetFormId' => $people, 'displayFieldIds' => [$shows]]];
        $formId = $this->form([$link('buyer', 'name'), $link('contact', 'mail')]);
        $ann = (string) self::$responses->createResponse($people, ['answers' => ['name' => 'Ann', 'mail' => 'ann@example.com']])['id'];
        self::$responses->createResponse($formId, ['answers' => ['buyer' => $ann, 'contact' => $ann]]);

        $shown = static fn (array $r): array => [$r['_resolved']['buyer']['display'], $r['_resolved']['contact']['display']];
        $list = self::body($this->owners()->index($this->request(), new SlimResponse(), ['formId' => $formId]));
        $this->assertSame(['Ann', 'ann@example.com'], $shown($list['responses'][0]));

        $file = fopen('php://memory', 'w+');
        self::$responses->exportResponsesStreaming($formId, self::$forms->getForm($formId)['fields'], $file);
        rewind($file);
        $this->assertStringContainsString('Ann,ann@example.com', (string) stream_get_contents($file));

        $app = self::$apps->createApp(['name' => 'Shop', 'status' => 'published', 'formIds' => [$people, $formId]], $this->userId);
        $list = self::body($this->inApp()->listResponses($this->request(['resolve' => 'linked']), new SlimResponse(), ['slug' => $app['slug'], 'formId' => $formId]));
        $this->assertSame(['Ann', 'ann@example.com'], $shown($list['responses'][0]), (string) json_encode($list));
    }

    public function testAFieldsValuesInATableAreCountedAndNotSaidToBeErased(): void
    {
        $formId = $this->form([['id' => 'name', 'type' => 'short_text'], ['id' => 'likes', 'type' => 'checkboxes'], ['id' => 'price', 'type' => 'number']]);
        $app = $this->moveToATable($formId);
        foreach ([['name' => 'a', 'likes' => ['x'], 'price' => 0], ['name' => 'b', 'likes' => []], ['name' => 'c', 'price' => 2]] as $answers) {
            self::$responses->createResponse($formId, ['answers' => $answers]);
        }
        $counted = array_map(static fn (string $field): int => self::$responses->countResponsesWithFieldValue($formId, $field), ['name', 'likes', 'price', 'nothing']);
        $this->assertSame([3, 1, 2, 0], $counted);

        $fields = array_values(array_filter(self::$forms->getForm($formId)['fields'], static fn (array $f): bool => $f['id'] !== 'price'));
        self::$forms->updateForm($formId, ['fields' => $fields]);
        $answer = $this->owners()->purgeFieldData($this->request([], ['x' => 1]), new SlimResponse(), ['formId' => $formId, 'fieldId' => 'price']);
        $this->assertSame([409, 'field_data_in_app_table'], [$answer->getStatusCode(), self::body($answer)['code'] ?? null], (string) $answer->getBody());
        $table = (string) self::$forms->getForm($formId)['settings']['nativeTableBinding']['table'];
        $kept = self::$native->withDatabase($app['id'], static fn (PDO $db): int => (int) $db->query("SELECT COUNT(price) FROM \"$table\"")->fetchColumn());
        $this->assertSame(2, $kept);
    }

    public function testALookupTakesOneValueForEachThing(): void
    {
        $people = $this->form([['id' => 'name', 'type' => 'short_text']], 'People');
        $formId = $this->form([['id' => 'buyer', 'type' => 'linked_record', 'properties' => ['targetFormId' => $people]]]);
        $routes = [fn (array $q): ResponseInterface => $this->owners()->lookupOwnedRecords($this->request($q), new SlimResponse(), ['formId' => $formId])];
        $app = self::$apps->createApp(['name' => 'Shop', 'status' => 'published', 'formIds' => [$people, $formId]], $this->userId);
        $routes[] = fn (array $q): ResponseInterface => $this->inApp()->lookupRecords($this->request($q), new SlimResponse(), ['slug' => $app['slug'], 'formId' => $formId]);
        foreach ($routes as $lookup) {
            $this->assertSame(200, $lookup(['targetFormId' => $people])->getStatusCode());
            $this->assertSame(400, $lookup(['targetFormId' => [$people]])->getStatusCode());
            foreach (['displayFieldIds', 'searchFieldIds', 'q', 'ids'] as $name) {
                $this->assertSame(400, $lookup(['targetFormId' => $people, $name => ['x']])->getStatusCode(), $name);
            }
        }
    }

    public function testAWebhookIsRefusedForWhatItCannotHold(): void
    {
        $formId = $this->form([['id' => 'name', 'type' => 'short_text']]);
        $good = ['url' => 'https://93.184.216.34/hook', 'events' => ['response.created'], 'description' => 'Ours'];
        $own = new WebhookController(self::$webhooks, self::$forms);
        $create = [
            fn (array $body): ResponseInterface => $own->createWebhook($this->request([], $body), new SlimResponse(), ['id' => $formId]),
            fn (array $body): ResponseInterface => $this->api()->createWebhook($this->request([], $body), new SlimResponse(), ['formId' => $formId]),
        ];
        $id = self::body($create[0]($good))['webhook']['id'];
        $update = [
            fn (array $body): ResponseInterface => $own->updateWebhook($this->request([], $body), new SlimResponse(), ['id' => $formId, 'webhookId' => $id]),
            fn (array $body): ResponseInterface => $this->api()->updateWebhook($this->request([], $body), new SlimResponse(), ['formId' => $formId, 'webhookId' => $id]),
        ];
        foreach ([['description' => ['a']], ['description' => str_repeat('x', 256)], ['events' => [['response.created']]], ['events' => ['no.such']], ['url' => 'https://93.184.216.34/' . str_repeat('x', 2000)]] as $wrong) {
            foreach ([...$create, ...$update] as $route) {
                $answer = $route($wrong + $good);
                $this->assertSame(400, $answer->getStatusCode(), json_encode($wrong) . $answer->getBody());
                $this->assertStringNotContainsString('.php', (string) $answer->getBody());
            }
        }
        $this->assertSame(200, $update[0](['description' => str_repeat('é', 255)])->getStatusCode());
    }

    public function testARecordOfATableTellsTheFormsWebhooks(): void
    {
        $formId = $this->form([['id' => 'name', 'type' => 'short_text']]);
        $this->moveToATable($formId);
        // An address nothing is ever sent to: each event leaves a delivery that was refused.
        self::$pdo->prepare('INSERT INTO webhooks (id, form_id, user_id, url, secret, events) VALUES (UUID(), ?, ?, ?, ?, ?)')
            ->execute([$formId, $this->userId, 'https://127.0.0.1/hook', 'x', '["response.created","response.updated","response.deleted"]']);
        $id = (string) self::$responses->createResponse($formId, ['answers' => ['name' => 'Ada']])['id'];
        self::$responses->updateResponse($formId, $id, ['answers' => ['name' => 'Bea']]);
        self::$responses->deleteResponse($formId, $id);

        $told = self::$pdo->prepare('SELECT d.event FROM webhook_deliveries d JOIN webhooks w ON w.id = d.webhook_id WHERE w.form_id = ? ORDER BY d.event');
        $told->execute([$formId]);
        $this->assertSame(['response.created', 'response.deleted', 'response.updated'], $told->fetchAll(PDO::FETCH_COLUMN));
    }
}
