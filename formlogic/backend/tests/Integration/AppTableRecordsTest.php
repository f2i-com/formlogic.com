<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\AccountBackupService;
use FormLogic\Services\AppDataExportService;
use FormLogic\Services\AppStorageEraser;
use FormLogic\Services\FileStorageService;
use FormLogic\Services\FormSqliteDatabaseService;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\NativeTableFormBridge;
use FormLogic\Services\ResponseService;
use FormLogic\Services\TrashService;
use PDO;

/**
 * A form can keep its records in a table of an app's database (Unified SQLite, or a link to a
 * table of the app's own). Everything that takes the form's records as a whole, or takes the app
 * away, has to know: a copy of the form's own database has none of them.
 *
 *  - deleting the app copies them back to the form first, or is refused;
 *  - restoring the app puts them back in its database, with what was done meanwhile;
 *  - backups, the recycle bin and data exports hold the records as they are;
 *  - a form deleted for good takes its table with it, unless something else uses it;
 *  - an uploaded file one of them names is not swept away.
 */
final class AppTableRecordsTest extends E2eeTestCase
{
    private static NativeAppService $native;
    private static FormSqliteDatabaseService $databases;
    private static AccountBackupService $backup;
    private static TrashService $trash;
    private static AppDataExportService $exports;

    private string $appId = '';
    private string $formId = '';
    /** @var array<string, string> id by name */
    private array $ids = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$native = new NativeAppService(self::$tmpRoot . '/native');
        self::$responses->setNativeTableBridge(new NativeTableFormBridge(self::$pdo, self::$native));
        self::$apps->useTableRecords(self::$forms->tableRecords(self::$native));
        self::$databases = new FormSqliteDatabaseService(self::$mysql, self::$sqlite, self::$apps, self::$forms, self::$native);
        self::$backup = new AccountBackupService(self::$mysql, self::$sqlite, self::$forms, self::$apps, self::$appUsers, self::$flows, self::$responses, [], self::$tmpRoot . '/sqlite', self::$uploadsPath, null, null, null, self::$native, self::$tmpRoot . '/hosted');
        mkdir(self::$tmpRoot . '/trash', 0777, true);
        self::$trash = new TrashService(self::$mysql, self::$sqlite, self::$backup, self::$forms, self::$apps, self::$flows, ['dir' => self::$tmpRoot . '/trash'], null, null, new AppStorageEraser(self::$native, self::$tmpRoot . '/hosted', self::$tmpRoot . '/native-uploads'));
        self::$exports = new AppDataExportService(self::$mysql, self::$sqlite, self::$forms, self::$apps, self::$uploadsPath);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->formId = $this->makeForm('Clients');
        // From before the app had a database, and stale from the moment it has.
        $this->ids['early'] = $this->submit('early');
        $this->appId = (string) self::$apps->createApp(['name' => 'Clinic'], $this->userId)['id'];
        self::$apps->addFormToApp($this->appId, $this->formId, 'Clients');
        self::$databases->enableForApp($this->appId, $this->userId);
        $this->ids['late'] = $this->submit('late');
        self::$responses->updateResponse($this->formId, $this->ids['early'], ['answers' => ['name' => 'early, changed']]);
    }

    protected function tearDown(): void
    {
        if (self::$pdo !== null && $this->userId !== '') {
            self::$pdo->prepare('DELETE FROM trash_items WHERE user_id = ?')->execute([$this->userId]);
        }
        parent::tearDown();
    }

    private function makeForm(string $title, array $more = []): string
    {
        return (string) self::$forms->createForm(['title' => $title, 'userId' => $this->userId, 'status' => 'published', 'fields' => [
            ['id' => 'name', 'type' => 'short_text', 'label' => 'Name', 'required' => false],
            ['id' => 'visits', 'type' => 'number', 'label' => 'Visits', 'required' => false],
            ['id' => 'likes', 'type' => 'checkboxes', 'label' => 'Likes', 'required' => false, 'properties' => ['options' => ['tea', 'cake']]],
            ...$more,
        ]])['id'];
    }

    private function submit(string $name, ?string $formId = null, array $answers = []): string
    {
        return (string) self::$responses->createResponse($formId ?? $this->formId, ['answers' => ['name' => $name, 'visits' => 3, 'likes' => ['tea']] + $answers])['id'];
    }

    /** @return array<string, mixed>|null */
    private function boundTo(?string $formId = null): ?array
    {
        return self::$forms->getForm($formId ?? $this->formId)['settings']['nativeTableBinding'] ?? null;
    }

    /** @return array<string, string> name by id, as the form's records are listed */
    private function names(?string $formId = null): array
    {
        $names = [];
        foreach (self::$responses->getFormResponses($formId ?? $this->formId, ['limit' => 100, 'includeArchived' => true]) as $response) {
            $names[(string) $response['id']] = $response['answers']['name'] ?? null;
        }
        ksort($names);
        return $names;
    }

    /** @return array<string, string> name by id, in a copy of a form's database */
    private static function namesIn(string $path): array
    {
        $names = [];
        foreach ((new PDO('sqlite:' . $path))->query('SELECT id, answers FROM responses')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $names[(string) $row['id']] = json_decode((string) $row['answers'], true)['name'] ?? null;
        }
        ksort($names);
        return $names;
    }

    /** @return array<string, string> */
    private function expected(array $more = []): array
    {
        $names = [$this->ids['early'] => 'early, changed', $this->ids['late'] => 'late'] + $more;
        ksort($names);
        return $names;
    }

    private function table(string $sql): array
    {
        return self::$native->withDatabase($this->appId, static fn (PDO $db): array => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC));
    }

    private function binItem(string $originalId): string
    {
        $stmt = self::$pdo->prepare('SELECT id FROM trash_items WHERE original_id = ?');
        $stmt->execute([$originalId]);
        return (string) $stmt->fetchColumn();
    }

    /** The app's database made unreadable for as long as $while runs. */
    private function withoutDatabase(callable $while): void
    {
        $path = self::$tmpRoot . '/native/' . hash('sha256', $this->appId) . '/private/data/application.sqlite';
        rename($path, $path . '.aside');
        file_put_contents($path, str_repeat('not a database ', 100));
        try {
            $while();
        } finally {
            unlink($path);
            rename($path . '.aside', $path);
        }
    }

    // ── deleting the app ─────────────────────────────────────────────────────

    public function testDeletingTheAppLeavesTheFormItsRecords(): void
    {
        self::assertNotNull($this->boundTo());
        self::$responses->updateResponse($this->formId, $this->ids['late'], ['status' => 'archived']);
        $before = self::$responses->getResponse($this->formId, $this->ids['late']);

        self::assertTrue(self::$apps->deleteApp($this->appId));

        self::assertNull($this->boundTo());
        self::assertSame($this->expected(), $this->names());
        $after = self::$responses->getResponse($this->formId, $this->ids['late']);
        self::assertSame('archived', $after['status']);
        self::assertSame($before['submittedAt'], $after['submittedAt']);
        self::assertSame(['tea'], $after['answers']['likes']);
        self::assertEquals(3, $after['answers']['visits']);
        self::assertSame(2, (int) self::$pdo->query("SELECT response_count FROM forms WHERE id = '{$this->formId}'")->fetchColumn());
        self::assertSame(2, (int) self::$pdo->query("SELECT COUNT(*) FROM response_metadata WHERE form_id = '{$this->formId}'")->fetchColumn());
        // The form is an ordinary one again.
        self::assertCount(3, $this->names() + [$this->submit('after') => 'after']);
    }

    public function testARecordDeletedInTheAppDoesNotComeBackWithTheForm(): void
    {
        self::$responses->deleteResponse($this->formId, $this->ids['early']);

        self::$apps->deleteApp($this->appId);

        self::assertSame([$this->ids['late'] => 'late'], $this->names());
    }

    public function testTheDeleteIsRefusedWhenTheRecordsCannotBeCopiedBack(): void
    {
        $this->withoutDatabase(function (): void {
            try {
                self::$apps->deleteApp($this->appId);
                self::fail('the app went, and its forms\' records with it');
            } catch (\RuntimeException $e) {
                self::assertSame(409, $e->getCode(), $e->getMessage());
                self::assertStringContainsString('"Clients"', $e->getMessage());
            }
            self::assertNotNull(self::$apps->getApp($this->appId));
            self::assertNotNull($this->boundTo());
        });
        self::assertSame($this->expected(), $this->names());
    }

    public function testAnAppOthersKeepTheirRecordsInIsNotDeleted(): void
    {
        $other = (string) self::$apps->createApp(['name' => 'Front desk'], $this->userId)['id'];
        self::$databases->setAppSharedDatabase($other, $this->appId, $this->userId);
        foreach ([fn () => self::$apps->deleteApp($this->appId), fn () => self::$trash->trashApp($this->appId, $this->userId)] as $delete) {
            try {
                $delete();
                self::fail('the database went from under the other app');
            } catch (\RuntimeException $e) {
                self::assertSame(409, $e->getCode(), $e->getMessage());
                self::assertStringContainsString('"Front desk"', $e->getMessage());
            }
        }
        self::assertSame('', $this->binItem($this->appId));

        // An account being erased takes the storage first: there is nothing left to keep.
        self::$native->remove($this->appId);
        self::assertTrue(self::$apps->deleteApp($this->appId));

        // What the other app says about it then, which was "App not found" about itself.
        $described = self::$databases->describeAppDatabase($other, $this->userId);
        self::assertTrue($described['databaseOwnerMissing']);
        self::assertNull($described['databaseOwner']);
        $this->expectExceptionCode(409);
        self::$databases->syncAppForms($other, $this->userId);
    }

    // ── and restoring it ─────────────────────────────────────────────────────

    public function testARestoredAppHasItsFormsRecordsWithWhatWasDoneMeanwhile(): void
    {
        $table = $this->boundTo()['table'];
        self::assertTrue(self::$trash->trashApp($this->appId, $this->userId));
        self::assertSame($this->expected(), $this->names());
        $meanwhile = $this->submit('meanwhile');
        self::$responses->updateResponse($this->formId, $this->ids['late'], ['answers' => ['name' => 'late, changed']]);
        self::$responses->deleteResponse($this->formId, $this->ids['early']);

        $restored = self::$trash->restore($this->binItem($this->appId), $this->userId);

        self::assertSame([], $restored['restored']['warnings'] ?? []);
        self::assertSame($table, $this->boundTo()['table'] ?? null, 'the form was left out of the app\'s database');
        $expected = [$this->ids['late'] => 'late, changed', $meanwhile => 'meanwhile'];
        ksort($expected);
        self::assertSame($expected, $this->names());
        self::assertCount(2, $this->table("SELECT id FROM \"{$table}\""));

        // And again, now that the form's own database has rows from three times.
        self::$responses->deleteResponse($this->formId, $meanwhile);
        self::$apps->deleteApp($this->appId);
        self::assertSame([$this->ids['late'] => 'late, changed'], $this->names());
    }

    public function testAFormInATableOfTheAppsOwnGoesBackToItOnlyUnchanged(): void
    {
        $this->table('CREATE TABLE jobs (id INTEGER PRIMARY KEY, title TEXT)');
        $this->table("INSERT INTO jobs VALUES (5, 'Paint'), (6, 'Sand')");
        $jobs = $this->makeForm('Jobs');
        self::$databases->linkExistingFormToTable($jobs, $this->appId, 'jobs', $this->userId, ['name' => 'title']);
        $bound = $this->boundTo($jobs);
        self::assertFalse($bound['managedByForm'] ?? false);
        self::assertSame(['5' => 'Paint', '6' => 'Sand'], array_map('strval', $this->names($jobs)));

        self::$trash->trashApp($this->appId, $this->userId);
        self::assertNull($this->boundTo($jobs));
        self::assertSame(['Paint', 'Sand'], array_values($this->names($jobs)));
        self::$trash->restore($this->binItem($this->appId), $this->userId);
        self::assertSame($bound, $this->boundTo($jobs));

        self::$trash->trashApp($this->appId, $this->userId);
        $this->submit('Varnish', $jobs);
        $restored = self::$trash->restore($this->binItem($this->appId), $this->userId);
        self::assertNull($this->boundTo($jobs), 'the app\'s own table was written to');
        self::assertContains('Varnish', $this->names($jobs));
        self::assertCount(3, $this->names($jobs));
        self::assertStringContainsString('"Jobs"', implode(' ', $restored['restored']['warnings']));
        self::assertCount(2, $this->table('SELECT id FROM jobs'));
    }

    // ── copies ───────────────────────────────────────────────────────────────

    public function testAFormInTheBinHasItsRecords(): void
    {
        self::assertTrue(self::$trash->trashForm($this->formId, $this->userId)['trashed']);
        self::$trash->restore($this->binItem($this->formId), $this->userId);
        self::assertSame($this->expected(), $this->names());
        self::assertNotNull($this->boundTo());

        // The app and its database gone for good, the bin's copy is all there is.
        self::$trash->trashForm($this->formId, $this->userId);
        self::$trash->trashApp($this->appId, $this->userId);
        self::assertTrue(self::$trash->purgeItem($this->binItem($this->appId), $this->userId));
        self::$trash->restore($this->binItem($this->formId), $this->userId);
        self::assertNull($this->boundTo());
        self::assertSame($this->expected(), $this->names());
    }

    public function testAnAccountBackupHoldsTheRecordsAsTheyAre(): void
    {
        $zip = self::$backup->exportAccount($this->userId);
        $other = $this->makeUser();
        try {
            $result = self::$backup->importAccount($zip, $other);
            $forms = self::$pdo->prepare("SELECT id FROM forms WHERE user_id = ? AND title = 'Clients'");
            $forms->execute([$other]);
            $names = array_values($this->names((string) $forms->fetchColumn()));
            sort($names);
            self::assertSame(['early, changed', 'late'], $names, json_encode($result['warnings'] ?? []));
        } finally {
            unlink($zip);
            foreach (['DELETE FROM app_users WHERE app_id IN (SELECT id FROM apps WHERE owner_id = ?)', 'DELETE FROM apps WHERE owner_id = ?', 'DELETE FROM forms WHERE user_id = ?', 'DELETE FROM users WHERE id = ?'] as $sql) {
                self::$pdo->prepare($sql)->execute([$other]);
            }
        }
    }

    public function testABackupThatCannotReadTheTableSaysSo(): void
    {
        $this->withoutDatabase(function (): void {
            $zip = self::$backup->exportAccount($this->userId);
            $archive = new \ZipArchive();
            $archive->open($zip);
            $manifest = (string) $archive->getFromName('manifest.json');
            $archive->close();
            unlink($zip);
            self::assertStringContainsString("Form 'Clients' keeps its records in an app's database, which could not be read", stripslashes($manifest));

            // One thing's copy without its records is no copy: nothing is deleted.
            $this->expectException(\RuntimeException::class);
            self::$trash->trashForm($this->formId, $this->userId);
        });
    }

    public function testADataExportHoldsTheRecordsAsTheyAre(): void
    {
        $app = self::$apps->getApp($this->appId);
        $zip = self::$exports->exportSqliteBundle($app);
        $archive = new \ZipArchive();
        $archive->open($zip);
        $schema = json_decode((string) $archive->getFromName('schema.json'), true);
        file_put_contents(self::$tmpRoot . '/copy.sqlite', $archive->getFromName($schema['forms'][0]['sqliteFile']));
        $archive->close();
        unlink($zip);
        self::assertSame(2, $schema['forms'][0]['responseCount']);
        self::assertSame([], $schema['warnings']);
        self::assertSame($this->expected(), self::namesIn(self::$tmpRoot . '/copy.sqlite'));

        $sql = self::$exports->exportSqlDump($app, 'mysql');
        $dump = (string) file_get_contents($sql);
        unlink($sql);
        self::assertStringContainsString("'early, changed'", $dump);
        self::assertStringContainsString("'late'", $dump);

        $this->withoutDatabase(function () use ($app): void {
            $sql = self::$exports->exportSqlDump($app, 'mysql');
            $dump = (string) file_get_contents($sql);
            unlink($sql);
            self::assertStringContainsString('-- WARNING: "Clients" keeps its records in an app\'s database, which could not be read', $dump);
        });
    }

    // ── deleting the form for good ───────────────────────────────────────────

    public function testAFormDeletedForGoodTakesItsTableWithIt(): void
    {
        $table = $this->boundTo()['table'];
        self::$trash->trashForm($this->formId, $this->userId);
        self::assertCount(2, $this->table("SELECT id FROM \"{$table}\""), 'its records go only when it is deleted for good');

        $stays = null;
        self::assertTrue(self::$trash->purgeItem($this->binItem($this->formId), $this->userId, $stays));

        self::assertNull($stays);
        self::assertArrayNotHasKey($table, self::$native->tableSchemas($this->appId));
    }

    public function testATableAnotherFormUsesStaysAndThatIsSaid(): void
    {
        $table = $this->boundTo()['table'];
        $second = $this->makeForm('Clients too');
        self::$databases->linkExistingFormToTable($second, $this->appId, $table, $this->userId, ['name' => 'name']);
        self::$trash->trashForm($this->formId, $this->userId);

        $stays = null;
        self::$trash->purgeItem($this->binItem($this->formId), $this->userId, $stays);

        self::assertStringContainsString('another form still uses', (string) $stays);
        self::assertCount(2, $this->table("SELECT id FROM \"{$table}\""));
    }

    // ── its table ────────────────────────────────────────────────────────────

    public function testTwoFieldsWhoseIdsComeToOneNameHaveAColumnEach(): void
    {
        $form = self::$forms->getForm($this->formId);
        self::$forms->updateForm($this->formId, ['fields' => [...$form['fields'],
            ['id' => 'E_mail', 'type' => 'short_text', 'label' => 'Email', 'required' => false],
            ['id' => 'e__mail', 'type' => 'short_text', 'label' => 'Second email', 'required' => false],
            ['id' => 'Name', 'type' => 'short_text', 'label' => 'Full name', 'required' => false],
        ]]);
        self::$databases->syncAppForms($this->appId, $this->userId);

        $columns = array_map('strtolower', $this->boundTo()['columns']);
        self::assertSame($columns, array_unique($columns));
        $id = $this->submit('x', null, ['E_mail' => 'one', 'e__mail' => 'two', 'Name' => 'three']);
        $answers = self::$responses->getResponse($this->formId, $id)['answers'];
        self::assertSame(['x', 'one', 'two', 'three'], [$answers['name'], $answers['E_mail'], $answers['e__mail'], $answers['Name']]);
    }

    public function testATableOfTheAppsOwnStaysTheAppsWhenItsFormIsBroughtUpToDate(): void
    {
        $this->table('CREATE TABLE jobs (id TEXT PRIMARY KEY, title TEXT)');
        $jobs = $this->makeForm('Jobs');
        self::$apps->addFormToApp($this->appId, $jobs, 'Jobs');
        self::$databases->linkExistingFormToTable($jobs, $this->appId, 'jobs', $this->userId, ['name' => 'title']);

        self::$databases->syncAppForms($this->appId, $this->userId);

        self::assertFalse($this->boundTo($jobs)['managedByForm'] ?? false, 'the form\'s retention period would delete the app\'s rows');
    }

    // ── uploaded files ───────────────────────────────────────────────────────

    public function testAFileARecordInTheTableNamesIsKept(): void
    {
        $form = self::$forms->getForm($this->formId);
        self::$forms->updateForm($this->formId, ['fields' => [...$form['fields'], ['id' => 'photo', 'type' => 'file_upload', 'label' => 'Photo', 'required' => false]]]);
        self::$databases->syncAppForms($this->appId, $this->userId);
        $responses = new ResponseService(self::$mysql, self::$sqlite, null, null, null, new FileStorageService(['storagePath' => self::$uploadsPath]));
        $responses->setNativeTableBridge(new NativeTableFormBridge(self::$pdo, self::$native));
        [$first, $second] = [$this->upload(), $this->upload()];

        $id = (string) $responses->createResponse($this->formId, ['answers' => ['name' => 'with a photo', 'photo' => [self::file($first)]]])['id'];

        self::assertFileDoesNotExist($this->marker('pending', $first), 'the sweep would delete it as never submitted');
        self::assertTrue($responses->fileIsReferenced($this->formId, $first));
        $this->withoutDatabase(fn () => self::assertTrue($responses->fileIsReferenced($this->formId, $first), 'a file nobody can check is kept'));

        $responses->updateResponse($this->formId, $id, ['answers' => ['photo' => [self::file($second)]]]);

        self::assertFileDoesNotExist($this->marker('pending', $second));
        self::assertTrue($responses->fileIsReferenced($this->formId, $second));
        self::assertFalse($responses->fileIsReferenced($this->formId, $first));
        self::assertFileExists($this->marker('orphaned', $first), 'a replaced file has to be swept some time');
    }

    /** @return string the file's id */
    private function upload(): string
    {
        $id = bin2hex(random_bytes(16));
        $dir = self::$uploadsPath . '/' . $this->formId;
        @mkdir($dir . '/.pending', 0777, true);
        file_put_contents($dir . '/' . $id . '.txt', 'hello');
        file_put_contents($this->marker('pending', $id), '{}');
        return $id;
    }

    /** @return array<string, mixed> */
    private static function file(string $id): array
    {
        return ['id' => $id, 'storedFilename' => $id . '.txt', 'originalFilename' => 'a.txt', 'size' => 5, 'mimeType' => 'text/plain'];
    }

    private function marker(string $kind, string $id): string
    {
        return self::$uploadsPath . '/' . $this->formId . '/.' . $kind . '/' . $id . '.txt';
    }
}
