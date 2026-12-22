<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\FormSqliteDatabaseService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\NativeTableFormBridge;
use FormLogic\Services\ReportService;
use PDO;

/**
 * A report says the same whether a form keeps its records in its own database or in a table of its
 * app's: each is run here before the form moves and again after. Also what a report makes of
 * calculated fields, of records with no answer, and of days to come.
 */
final class ReportOverTablesTest extends E2eeTestCase
{
    private static NativeAppService $native;
    private static FormSqliteDatabaseService $databases;

    private string $clients = '';
    private string $jobs = '';
    /** @var array<string, string> id by name */
    private array $ids = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$native = new NativeAppService(self::$tmpRoot . '/native');
        self::$responses->setNativeTableBridge(new NativeTableFormBridge(self::$pdo, self::$native));
        self::$databases = new FormSqliteDatabaseService(self::$mysql, self::$sqlite, self::$apps, self::$forms, self::$native);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clients = $this->form('Clients', [['id' => 'name', 'type' => 'short_text', 'label' => 'Name']]);
        $this->jobs = $this->form('Jobs', [
            ['id' => 'title', 'type' => 'short_text', 'label' => 'Title'],
            ['id' => 'state', 'type' => 'dropdown', 'label' => 'State', 'properties' => ['options' => [
                ['value' => 'open', 'label' => 'Open'], ['value' => 'cancelled', 'label' => 'Cancelled'],
            ]]],
            ['id' => 'tags', 'type' => 'checkboxes', 'label' => 'Tags', 'properties' => ['options' => [
                ['value' => 'urgent', 'label' => 'Urgent'], ['value' => 'site', 'label' => 'On site'],
            ]]],
            ['id' => 'cost', 'type' => 'number', 'label' => 'Cost'],
            ['id' => 'due', 'type' => 'date', 'label' => 'Due'],
            ['id' => 'total', 'type' => 'calculated', 'label' => 'Total'],
            ['id' => 'grade', 'type' => 'calculated', 'label' => 'Grade'],
            ['id' => 'client', 'type' => 'linked_record', 'label' => 'Client', 'properties' => ['targetFormId' => $this->clients, 'displayFieldIds' => ['name']]],
        ]);
        $this->ids['ann'] = $this->record($this->clients, ['name' => 'Ann']);
        $this->ids['bo'] = $this->record($this->clients, ['name' => 'Bo']);
        $day = static fn (string $when): string => gmdate('Y-m-d', strtotime($when));
        $this->ids['a'] = $this->record($this->jobs, ['title' => 'a', 'state' => 'open', 'tags' => ['urgent', 'site'], 'cost' => 10, 'due' => $day('-3 days'), 'total' => 110.5, 'grade' => 'A', 'client' => $this->ids['ann']]);
        $this->ids['b'] = $this->record($this->jobs, ['title' => 'b', 'state' => 'cancelled', 'tags' => ['site'], 'cost' => 20, 'due' => $day('+20 days'), 'total' => 220, 'grade' => 'B', 'client' => $this->ids['bo']]);
        $this->ids['c'] = $this->record($this->jobs, ['title' => 'c', 'total' => 9, 'grade' => 'A', 'client' => $this->ids['ann']]);
        $this->ids['gone'] = $this->record($this->jobs, ['title' => 'gone', 'state' => 'open', 'tags' => ['urgent'], 'cost' => 1000, 'total' => 1000, 'grade' => 'A']);
        self::$responses->updateResponse($this->jobs, $this->ids['gone'], ['status' => 'archived']);
    }

    /** @param list<array<string, mixed>> $fields */
    private function form(string $title, array $fields): string
    {
        return (string) self::$forms->createForm(['title' => $title, 'userId' => $this->userId, 'status' => 'published', 'fields' => array_map(static fn (array $f): array => $f + ['required' => false], $fields)])['id'];
    }

    /** @param array<string, mixed> $answers */
    private function record(string $formId, array $answers): string
    {
        return (string) self::$responses->createResponse($formId, ['answers' => $answers])['id'];
    }

    private function moveToATable(): string
    {
        $appId = (string) self::$apps->createApp(['name' => 'Works'], $this->userId)['id'];
        self::$apps->addFormToApp($appId, $this->clients, 'Clients');
        self::$apps->addFormToApp($appId, $this->jobs, 'Jobs');
        self::$databases->enableForApp($appId, $this->userId);
        $this->assertNotNull(self::$forms->getForm($this->jobs)['settings']['nativeTableBinding'] ?? null);
        // Not read from here again.
        self::$sqlite->getFormDatabase($this->jobs)->exec('DELETE FROM responses');
        self::$sqlite->getFormDatabase($this->clients)->exec('DELETE FROM responses');
        return $appId;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function report(array $spec, string $scope = 'all', ?string $userId = null, bool $joined = false, ?string $formId = null): array
    {
        $formId ??= $this->jobs;
        $joins = $joined ? [['formId' => $this->clients, 'via' => 'client', 'type' => 'left', 'scope' => 'all', 'fields' => self::$forms->getForm($this->clients)['fields'], 'path' => self::$sqlite->getFormDbPath($this->clients)]] : [];
        return (new ReportService(self::$sqlite, self::$forms, self::$mysql, self::$native))
            ->runReport($spec, self::$forms->getForm($formId)['fields'], $formId, $scope, $userId, $joins, 'Australia/Sydney', null);
    }

    /** @return list<string> the titles a filter leaves */
    private function titles(array ...$filters): array
    {
        $titles = array_column($this->report(['viz' => 'table', 'columns' => ['title'], 'filters' => $filters])['rows'], 'c0');
        sort($titles);
        return $titles;
    }

    /** @return array<string, float> */
    private static function bars(array $result): array
    {
        $bars = array_column($result['series'], 'value', 'label');
        ksort($bars);
        return $bars;
    }

    public function testEveryReportSaysTheSameOnceTheRecordsAreInATable(): void
    {
        $sort = ['by' => 'title', 'dir' => 'asc'];
        $specs = [
            'all columns' => [['viz' => 'table', 'columns' => ['title', 'state', 'tags', 'cost', 'due', 'total', 'grade', 'client', '__status'], 'sort' => $sort]],
            'its own columns' => [['viz' => 'table', 'sort' => $sort]],
            'has' => [['viz' => 'table', 'columns' => ['title'], 'sort' => $sort, 'filters' => [['field' => 'tags', 'op' => 'has', 'value' => 'site']]]],
            'has not' => [['viz' => 'table', 'columns' => ['title'], 'sort' => $sort, 'filters' => [['field' => 'tags', 'op' => 'not_has', 'value' => 'urgent']]]],
            'either' => [['viz' => 'table', 'columns' => ['title'], 'sort' => $sort, 'filterMode' => 'any', 'filters' => [['field' => 'cost', 'op' => 'gt', 'value' => '15'], ['field' => 'grade', 'op' => 'eq', 'value' => 'A']]]],
            'by option' => [['viz' => 'bar', 'groupBy' => ['field' => 'tags', 'bucket' => 'none'], 'measure' => ['fn' => 'count'], 'seriesSort' => 'label']],
            'by client' => [['viz' => 'pie', 'groupBy' => ['field' => 'client', 'bucket' => 'none'], 'measure' => ['fn' => 'sum', 'field' => 'total']]],
            'only the big ones' => [['viz' => 'bar', 'groupBy' => ['field' => 'grade', 'bucket' => 'none'], 'measure' => ['fn' => 'sum', 'field' => 'total'], 'having' => ['op' => 'gt', 'value' => 200]]],
            'by month' => [['viz' => 'line', 'groupBy' => ['field' => '__submitted_at', 'bucket' => 'month'], 'measure' => ['fn' => 'count']]],
            'by day due' => [['viz' => 'line', 'groupBy' => ['field' => 'due', 'bucket' => 'day'], 'measure' => ['fn' => 'count']]],
            'split' => [['viz' => 'bar', 'groupBy' => ['field' => 'grade', 'bucket' => 'none'], 'seriesBy' => ['field' => 'tags'], 'measure' => ['fn' => 'count'], 'seriesSort' => 'label']],
            'average' => [['viz' => 'kpi', 'measure' => ['fn' => 'avg', 'field' => 'cost']]],
            'the last week' => [['viz' => 'kpi', 'measure' => ['fn' => 'count'], 'dateRange' => ['preset' => '7d']]],
            'joined' => [['viz' => 'bar', 'groupBy' => ['field' => "{$this->clients}::name", 'bucket' => 'none'], 'measure' => ['fn' => 'count'], 'seriesSort' => 'label'], 'all', null, true],
            'joined rows' => [['viz' => 'table', 'columns' => ['title', "{$this->clients}::name"], 'sort' => $sort], 'all', null, true],
            'nobody\'s own' => [['viz' => 'kpi', 'measure' => ['fn' => 'count']], 'own', $this->userId],
        ];
        $before = array_map(fn (array $args): array => $this->report(...$args), $specs);
        $this->assertSame(['a', 'b'], array_column($before['has']['rows'], 'c0'));
        $this->assertSame(['Ann' => 2.0, 'Bo' => 1.0], self::bars($before['joined']));
        $this->assertSame(3.0, $before['the last week']['value']);

        $this->moveToATable();

        foreach ($specs as $name => $args) {
            $this->assertEquals($before[$name], $this->report(...$args), $name);
        }
    }

    public function testACalculatedFieldIsANumberWhereItIsOneAndTextWhereItIsNot(): void
    {
        $check = function (): void {
            $kpi = fn (string $fn, string $field): float => $this->report(['viz' => 'kpi', 'measure' => ['fn' => $fn, 'field' => $field]])['value'];
            $this->assertEqualsWithDelta(339.5, $kpi('sum', 'total'), 0.001);
            $this->assertEqualsWithDelta(339.5 / 3, $kpi('avg', 'total'), 0.001);
            $this->assertSame(9.0, $kpi('min', 'total'));
            $this->assertSame(0.0, $kpi('sum', 'grade'), 'there is no number in it');

            // 9 is less than 110.5, which as text it is not.
            $this->assertSame(['a', 'b'], $this->titles(['field' => 'total', 'op' => 'gt', 'value' => '100']));
            $this->assertSame(['b'], $this->titles(['field' => 'total', 'op' => 'eq', 'value' => '220.0']));
            $this->assertSame(['a', 'c'], $this->titles(['field' => 'grade', 'op' => 'eq', 'value' => 'A']));
            $this->assertSame(['b'], $this->titles(['field' => 'grade', 'op' => 'ne', 'value' => 'A']));
            $this->assertSame([], $this->titles(['field' => 'grade', 'op' => 'lt', 'value' => '5']));
            $this->assertSame(['A' => 2.0, 'B' => 1.0], self::bars($this->report(['viz' => 'bar', 'groupBy' => ['field' => 'grade', 'bucket' => 'none'], 'measure' => ['fn' => 'count']])));
        };
        $check();
        $this->moveToATable();
        $check();
    }

    public function testARecordWithNoAnswerIsNotTheOneNamed(): void
    {
        $this->ids['d'] = $this->record($this->jobs, ['title' => 'd', 'state' => '', 'cost' => '', 'due' => '', 'total' => null, 'tags' => []]);
        $due = gmdate('Y-m-d', strtotime('+20 days'));
        $check = function () use ($due): void {
            $this->assertSame(['a', 'c', 'd'], $this->titles(['field' => 'state', 'op' => 'ne', 'value' => 'cancelled']));
            $this->assertSame(['a', 'c', 'd'], $this->titles(['field' => 'cost', 'op' => 'ne', 'value' => '20']));
            $this->assertSame(['a', 'b', 'c', 'd'], $this->titles(['field' => 'cost', 'op' => 'ne', 'value' => '0']), 'nothing is not nought');
            $this->assertSame([], $this->titles(['field' => 'cost', 'op' => 'eq', 'value' => '0']));
            $this->assertSame(['a', 'c', 'd'], $this->titles(['field' => 'due', 'op' => 'ne', 'value' => $due]));
            $this->assertSame(['a', 'c', 'd'], $this->titles(['field' => 'total', 'op' => 'ne', 'value' => '220']));
            $this->assertSame(['b', 'c', 'd'], $this->titles(['field' => 'tags', 'op' => 'not_has', 'value' => 'urgent']));
            // "is not" what has not been typed yet.
            $this->assertSame(['a', 'b'], $this->titles(['field' => 'state', 'op' => 'ne', 'value' => '']));
            $revenue = $this->report(['viz' => 'kpi', 'measure' => ['fn' => 'sum', 'field' => 'total'], 'filters' => [['field' => 'state', 'op' => 'ne', 'value' => 'cancelled']]]);
            $this->assertEqualsWithDelta(119.5, $revenue['value'], 0.001);
        };
        $check();
        $this->moveToATable();
        $check();
    }

    public function testTheLastDaysEndToday(): void
    {
        $check = function (): void {
            $this->assertSame(['a'], $this->titles(['field' => 'due', 'op' => 'last_n_days', 'value' => 30]));
            foreach (['30d', '90d'] as $preset) {
                $this->assertSame(1.0, $this->report(['viz' => 'kpi', 'measure' => ['fn' => 'count'], 'dateRange' => ['preset' => $preset, 'field' => 'due']])['value'], $preset);
            }
        };
        $check();
        $this->moveToATable();
        $check();
    }

    public function testATableOfTheAppsOwnIsReadAsTheAppKeepsIt(): void
    {
        $appId = $this->moveToATable();
        self::$native->withDatabase($appId, static function (PDO $db): array {
            $db->exec("CREATE TABLE visits (id INTEGER PRIMARY KEY, guest TEXT, status TEXT, password_hash TEXT, created_at INTEGER)");
            $db->exec("INSERT INTO visits (guest, status, password_hash, created_at) VALUES ('Kim', 'archived', 'secret', " . (time() - 86400) . "), ('Lee', 'here', 'secret', " . (time() - 86400 * 40) . ')');
            return [];
        });
        $formId = $this->form('Visits', [
            ['id' => 'guest', 'type' => 'short_text', 'label' => 'Guest'],
            ['id' => 'status', 'type' => 'short_text', 'label' => 'Status'],
            ['id' => 'password_hash', 'type' => 'short_text', 'label' => 'Password'],
        ]);
        self::$apps->addFormToApp($appId, $formId, 'Visits');
        self::$databases->linkExistingFormToTable($formId, $appId, 'visits', $this->userId);

        $all = $this->report(['viz' => 'table', 'columns' => ['guest', 'password_hash'], 'sort' => ['by' => 'guest', 'dir' => 'asc']], formId: $formId);
        $this->assertSame(['Kim', 'Lee'], array_column($all['rows'], 'c0'), 'archived is a word of the app\'s here');
        $this->assertStringNotContainsString('secret', (string) json_encode($all));
        $recent = $this->report(['viz' => 'kpi', 'measure' => ['fn' => 'count'], 'dateRange' => ['preset' => '7d']], formId: $formId);
        $this->assertSame(1.0, $recent['value'], 'made at, in seconds');
    }
}
