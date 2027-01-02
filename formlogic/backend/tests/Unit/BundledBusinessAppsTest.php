<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\SoftnPackCatalog;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use SoftN\Kit\Context;
use SoftN\Kit\Database;
use SoftN\Kit\HttpException;
use ZipArchive;

/** The access rules inside the 29 business apps, and the choices on the forms generated from them. */
final class BundledBusinessAppsTest extends TestCase
{
    private const SHARED = ['HttpException', 'Database', 'Validator', 'Context'];

    /** @return array<string, array<string, mixed>> */
    private static function packs(): array
    {
        return (new SoftnPackCatalog(dirname(__DIR__, 2) . '/resources/softn-packs'))->loadMeta();
    }

    private static function read(array $meta, string $path): string
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open(dirname((string) $meta['_installPath']) . '/' . $meta['softnArchive']), (string) $meta['slug']);
        $text = $zip->getFromName($path);
        $zip->close();
        self::assertIsString($text, $meta['slug'] . ' has no ' . $path);
        return $text;
    }

    public static function setUpBeforeClass(): void
    {
        if (class_exists(Context::class, false)) {
            return;
        }
        $packs = self::packs();
        $first = reset($packs);
        foreach (self::SHARED as $class) {
            $file = tempnam(sys_get_temp_dir(), 'fl-kit');
            file_put_contents($file, self::read($first, "server/src/{$class}.php"));
            require $file;
            unlink($file);
        }
    }

    public function testEveryAppShipsTheSameAccessRulesAndItsOwnVersion(): void
    {
        $seen = [];
        foreach (self::packs() as $slug => $meta) {
            foreach (self::SHARED as $class) {
                $seen[$class][sha1(self::read($meta, "server/src/{$class}.php"))][] = $slug;
            }
            $manifest = json_decode(self::read($meta, 'manifest.json'), true, 64, JSON_THROW_ON_ERROR);
            $install = json_decode((string) file_get_contents((string) $meta['_installPath']), true, 128, JSON_THROW_ON_ERROR);
            self::assertSame($manifest['version'], $meta['version'], $slug);
            self::assertSame($manifest['version'], $install['packMeta']['version'], $slug);
        }
        foreach ($seen as $class => $versions) {
            self::assertCount(1, $versions, "{$class}.php differs between apps");
        }
    }

    /** @return array<string, array{array<string, string>, string, bool, bool}> */
    public static function callers(): array
    {
        $host = ['X-FormLogic-Context' => '{}'];
        return [
            'owner' => [$host + ['X-FormLogic-User-Id' => 'u1', 'X-FormLogic-Role-Id' => 'owner'], 'u1', true, true],
            'member with a role' => [$host + ['X-FormLogic-User-Id' => 'u2', 'X-FormLogic-Role-Id' => 'a-role'], 'u2', false, true],
            'member without a role' => [$host + ['X-FormLogic-User-Id' => 'u2', 'X-FormLogic-Role-Id' => ''], 'u2', false, true],
            'role in other letters' => [$host + ['X-FormLogic-User-Id' => 'u2', 'X-FormLogic-Role-Id' => 'Owner'], 'u2', false, true],
            'nobody signed in' => [$host, 'visitor', false, false],
            'visitor as the host names them' => [$host + ['X-FormLogic-User-Id' => 'visitor', 'X-FormLogic-Role-Id' => 'visitor'], 'visitor', false, false],
            'other host names are not believed' => [$host + ['X-SoftN-User-Id' => 'u1', 'X-SoftN-Role-Id' => 'owner'], 'visitor', false, false],
            'marketplace sandbox' => [$host + ['X-FormLogic-User-Id' => 'marketplace-sandbox-owner', 'X-FormLogic-Role-Id' => 'owner'], 'marketplace-sandbox-owner', true, true],
            'another host' => [['X-SoftN-User-Id' => 'u3', 'X-SoftN-Role-Id' => 'owner'], 'u3', true, true],
            'another host, visitor' => [['X-SoftN-User-Id' => 'visitor', 'X-SoftN-Role-Id' => 'visitor'], 'visitor', false, false],
            'no host at all' => [[], 'sandbox-owner', true, true],
        ];
    }

    #[DataProvider('callers')]
    public function testOnlyTheHostSaysWhoIsCalling(array $headers, string $userId, bool $isOwner, bool $signedIn): void
    {
        $me = Context::caller(self::request($headers));
        self::assertSame([$userId, $isOwner, $signedIn], [$me['userId'], $me['isOwner'], $me['signedIn']]);
    }

    public function testAFormLogicRunnerWithoutAContextIsStillAHost(): void
    {
        putenv('FORMLOGIC_AUTHENTICATED=0');
        try {
            $me = Context::caller(self::request([]));
        } finally {
            putenv('FORMLOGIC_AUTHENTICATED');
        }
        self::assertSame(['visitor', false], [$me['userId'], $me['isOwner']]);
    }

    /** @return array<string, array{list<array{string, string, int, string}>, list<array{string, string, int, string}>}> */
    public static function ownerRows(): array
    {
        $member = ['u2', 'employee', 0, 'active'];
        return [
            'kept as sandbox-owner by an older version' => [[['sandbox-owner', 'owner', 1, 'active'], $member], [['u1', 'owner', 1, 'active'], $member]],
            'both rows' => [[['sandbox-owner', 'owner', 1, 'active'], ['u1', 'owner', 1, 'active'], $member], [['u1', 'owner', 1, 'active'], $member]],
            'the owner had asked to join' => [[['sandbox-owner', 'owner', 1, 'active'], ['u1', 'employee', 0, 'pending']], [['u1', 'owner', 1, 'active']]],
            'nothing to do' => [[['u1', 'owner', 1, 'active'], $member], [['u1', 'owner', 1, 'active'], $member]],
            'not set up yet' => [[], []],
        ];
    }

    #[DataProvider('ownerRows')]
    public function testTheOwnerHasOneTeamRow(array $before, array $after): void
    {
        $db = self::workspace($before);
        $owner = ['userId' => 'u1', 'isOwner' => true];
        Context::settleOwner($db, ['userId' => 'u2', 'isOwner' => false]);
        self::assertSame($before, self::team($db), 'a member changes nothing');
        Context::settleOwner($db, $owner);
        Context::settleOwner($db, $owner);
        self::assertSame($after, self::team($db));
    }

    /** A page opens with several requests at once: another adds the owner after this one looked and before it wrote. */
    public function testTheOwnerIsAddedOnceWhenTwoRequestsOpenTheAppTogether(): void
    {
        $db = self::workspace([]);
        $db->execRaw("CREATE TRIGGER other_request BEFORE INSERT ON team_members BEGIN
            INSERT INTO team_members(user_id, display_name, role, is_owner, status, created_at) VALUES(NEW.user_id, 'First', 'owner', 1, 'active', 1); END");

        $access = Context::requireTeamAccess($db, ['userId' => 'u-owner', 'isOwner' => true, 'signedIn' => true]);

        self::assertSame(['u-owner', 'First'], [$access['member']['user_id'], $access['member']['display_name']]);
        self::assertCount(1, $db->query('SELECT user_id FROM team_members'));
    }

    public function testAMemberWorksOnlyOnceApproved(): void
    {
        $db = self::workspace([['u1', 'owner', 1, 'active']]);
        $member = ['userId' => 'u2', 'isOwner' => false];
        self::assertSame('access_pending', self::refusal(static fn () => Context::requireTeamAccess($db, $member)), 'unknown');
        $db->execute("INSERT INTO team_members VALUES('u2', 'Mia', 'employee', 0, 'pending', 0)");
        self::assertSame('access_pending', self::refusal(static fn () => Context::requireTeamAccess($db, $member)), 'waiting');
        $db->execute("UPDATE team_members SET status = 'active' WHERE user_id = 'u2'");
        self::assertSame('Mia', Context::requireTeamAccess($db, $member)['member']['display_name']);
        self::assertSame('manager_only', self::refusal(static fn () => Context::requireManagerAccess($db, $member)));
        $db->execute("UPDATE team_members SET role = 'manager' WHERE user_id = 'u2'");
        self::assertSame('manager', Context::requireManagerAccess($db, $member)['member']['role']);
    }

    public function testFormChoicesAreTheOnesTheAppStoresInThatTable(): void
    {
        $dropdowns = 0;
        foreach (self::packs() as $slug => $meta) {
            $pdo = new PDO('sqlite::memory:');
            $pdo->exec(self::read($meta, 'server/migrations/schema.sql'));
            $install = json_decode((string) file_get_contents((string) $meta['_installPath']), true, 128, JSON_THROW_ON_ERROR);
            $forms = array_column($install['forms'], null, 'packFormId');
            foreach ($forms as $form) {
                $table = $form['settings']['nativeTableBinding']['table'];
                $columns = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), null, 'name');
                foreach ($form['fields'] as $field) {
                    $at = "{$slug} {$table}.{$field['id']}";
                    if (str_ends_with($field['id'], '_cents')) {
                        self::assertContains($field['type'], ['number', 'hidden'], $at);
                    }
                    foreach ($field['properties']['displayFieldIds'] ?? [] as $shown) {
                        $target = substr($field['properties']['targetFormId'], strlen('@pack:'));
                        self::assertContains($shown, array_column($forms[$target]['fields'], 'id'), $at);
                    }
                    if ($field['type'] === 'hidden') {
                        self::assertFalse($field['required'], $at);
                    }
                    if ($field['type'] !== 'dropdown') {
                        continue;
                    }
                    $dropdowns++;
                    $values = array_column($field['properties']['options'], 'value');
                    self::assertGreaterThan(1, count($values), $at);
                    $default = trim((string) $columns[$field['id']]['dflt_value'], "'");
                    if ($default !== '') {
                        self::assertContains($default, $values, $at);
                    }
                    if ($field['id'] === 'status') {
                        // The status of a team member, once offered on every form with a status
                        self::assertNotContains('active', $values, $at);
                    }
                    if ($slug === 'counterflow-retail-ops-softn' && $table === 'products' && $field['id'] === 'status') {
                        // Taking a return back also writes the product; the states of a return are not the product's
                        self::assertSame(['Active', 'Low stock', 'Discontinued'], $values, $at);
                    }
                }
            }
        }
        self::assertGreaterThan(300, $dropdowns);
    }

    /** @param array<string, string> $headers */
    private static function request(array $headers): \Psr\Http\Message\ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/session');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        return $request;
    }

    /** @param list<array{string, string, int, string}> $team */
    private static function workspace(array $team): Database
    {
        $db = new Database('sqlite::memory:');
        $db->execRaw("CREATE TABLE business_settings(id INTEGER PRIMARY KEY, setup_done INTEGER, owner_name TEXT); INSERT INTO business_settings VALUES(1, 1, 'Olive');");
        $db->execRaw('CREATE TABLE team_members(user_id TEXT PRIMARY KEY, display_name TEXT, role TEXT, is_owner INTEGER, status TEXT, created_at INTEGER)');
        foreach ($team as [$id, $role, $isOwner, $status]) {
            $db->execute('INSERT INTO team_members VALUES(?, ?, ?, ?, ?, 0)', [$id, 'N', $role, $isOwner, $status]);
        }
        return $db;
    }

    /** @return list<array{string, string, int, string}> */
    private static function team(Database $db): array
    {
        return array_map(
            static fn (array $r): array => [$r['user_id'], $r['role'], (int) $r['is_owner'], $r['status']],
            $db->query('SELECT * FROM team_members ORDER BY rowid')
        );
    }

    private static function refusal(callable $work): string
    {
        try {
            $work();
        } catch (HttpException $e) {
            return $e->errorCode;
        }
        return 'allowed';
    }
}
