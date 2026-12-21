<?php
declare(strict_types=1);

// Local guest acceptance only. Ordinary runs use SQLite :memory: and create no files.
use App\AppFactory;
use SlimCompat\Psr7\ServerRequest;
use SoftnKit\Db;

function check(bool $ok, string $detail): void
{
    if (!$ok) throw new RuntimeException('FL-208: '.$detail);
}

function actor(string $installation, string $owner, string $role = 'owner', bool $sandbox = false): void
{
    foreach ([
        'FORMLOGIC_AUTHENTICATED' => $owner !== '' ? '1' : '0',
        'FORMLOGIC_USER_ID' => $owner,
        'FORMLOGIC_ROLE_ID' => $role,
        'FORMLOGIC_USER_ROLE' => $role,
        'FORMLOGIC_APP_ID' => $installation,
        'FORMLOGIC_CONTEXT' => json_encode(['sandbox'=>$sandbox, 'isOwner'=>$role === 'owner']),
    ] as $key => $value) {
        putenv($key.'='.$value);
        $_ENV[$key] = $value;
    }
}

function request(string $path, ?array $data = null, int $expected = 200, array $headers = []): array
{
    global $app;
    $req = new ServerRequest($data === null ? 'GET' : 'POST', '/api/'.$path, [],
        $headers + ['Accept'=>'application/json','Content-Type'=>'application/json'],
        $data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    $response = $app->handle($req);
    $body = json_decode((string)$response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    check($response->getStatusCode() === $expected, sprintf('%s expected %d saw %d (%s %s)', $path,
        $expected, $response->getStatusCode(), $body['code'] ?? '', $body['error'] ?? ''));
    return $body;
}

// The original guest writes its native milestones using PHP's UTC clock.
// Record approval only once SQLite has reached that instant, with no grace.
function approvalTime(Db $db, string $id): string
{
    $native = (string)$db->scalar('SELECT delivered_at FROM books WHERE id=?', [$id]);
    for ($attempt=0; $attempt<100; $attempt++) {
        $now = (string)$db->scalar("SELECT strftime('%Y-%m-%dT%H:%M:%SZ','now')");
        if ($native !== '' && $now >= $native) return $now;
        usleep(1000);
    }
    throw new RuntimeException('The guest milestone is still in the future.');
}

function fixtureDb(string $path): string
{
    $root = realpath((string)getenv('WORKSPACE_TEST_ROOT'));
    $other = realpath((string)getenv('FL_SUITE_FIXTURE_ROOT'));
    $db = realpath($path);
    check(getenv('APP_ENV') === 'testing' && getenv('WORKSPACE_TEST_ROOT') && getenv('FL_SUITE_FIXTURE_ROOT')
        && $root && $other === $root && preg_match('~^fl-workspace-[a-z0-9_-]{6,}$~iD', basename($root))
        && $db && str_starts_with($db, $root.DIRECTORY_SEPARATOR) && is_file($db) && !is_link($path)
        && stat($db)['nlink'] === 1, 'fixture requires an existing isolated workspace test DB');
    $check = new PDO('sqlite:'.$db, null, null, [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
    $tables = $check->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    check(in_array('books',$tables,true) && in_array('chapters',$tables,true) && in_array('deliveries',$tables,true),
        'fixture must use a freshly installed FL-208 database');
    foreach (['books','chapters','deliveries','suite_authorities','suite_authority_files','passes','queries','responses','style_decisions'] as $name) {
        check(!in_array($name,$tables,true) || !$check->query("SELECT 1 FROM $name LIMIT 1")->fetchColumn(),
            'refusing to seed an occupied installation');
    }
    return $db;
}

check(PHP_SAPI === 'cli' && ($argc === 2 || ($argc === 5 && $argv[2] === '--fixture')),
    'usage: acceptance.php <staged source> [--fixture <appId> <disposable database>]');
$fixture = $argc === 5;
$installation = $fixture ? $argv[3] : 'test-app';
$owner = $fixture ? (string)getenv('FL_SUITE_FIXTURE_OWNER') : 'test-owner';
$site = $fixture ? (getenv('FL_SUITE_FIXTURE_SITE') ?: 'Site A') : 'Site A';
check($installation !== '' && $owner !== '', 'a test installation and owner are required');
$dbPath = $fixture ? fixtureDb($argv[4]) : ':memory:';
$source = realpath($argv[1]);
check($source && is_file($source.'/backend/src/SuiteAuthority.php'), 'supply the staged guest root');
$backend = $source.'/backend';
require_once $backend.'/vendor/autoload.php';
actor($installation, $owner);
if (!$fixture) {
    putenv('SOFTN_DB_PATH=:memory:');
    $old = Db::shared();
    $old->ensureMigrated($backend.'/migrations', 2, $backend.'/schema.sql');
    $old->execute("UPDATE settings SET lead_editor_name='Existing editor'");
    $app = AppFactory::create();
    check($old->userVersion() === 3 && $old->scalar('SELECT lead_editor_name FROM settings') === 'Existing editor',
        'v2 upgrade must preserve existing settings');
} else {
    $app = AppFactory::create($dbPath);
}
$db = Db::shared();
check($db->userVersion() === 3, 'v3 required');
$base = 'suite-authorities/C260';
if (!$db->scalar('SELECT setup_completed FROM settings WHERE id=1')) {
    request('setup', ['studio_name'=>$site, 'load_demo'=>false]);
}
check($db->scalar('SELECT studio_name FROM settings WHERE id=1') === $site, 'site mismatch');

/** Editorial submission and proofread sign-off use only the app's own endpoints. */
function manuscript(string $code, int $count, bool $supplyChecksum): array
{
    global $db;
    $book = request('books', [
        'book_code'=>$code, 'title'=>'Private manuscript title', 'author_name'=>'Confidential author',
        'internal_notes'=>'LOCAL ONLY', 'agreed_passes'=>['copyedit','proofread'],
    ], 201);
    for ($number=1; $number <= $count; $number++) {
        $chapter = request('chapters', [
            'book_id'=>$book['id'], 'chapter_number'=>$number, 'title'=>'Private chapter '.$number,
            'word_count'=>2500, 'initial_file_name'=>'Private-draft.docx',
        ], 201);
        if ($supplyChecksum) {
            request('chapters/'.$chapter['id'].'/replace-file', [
                'file_name'=>'Private-'.$number.'.docx', 'word_count'=>2670,
                'file_sha256'=>hash('sha256','Synthetic verified file '.$number),
            ],201);
        }
        foreach (request('passes')['items'] as $pass) {
            if ($pass['chapter_id'] === $chapter['id']) request('passes/'.$pass['id'].'/approve', []);
        }
    }
    request('books/'.$book['id'].'/deliver', []);
    $final = request('books/'.$book['id']);
    check($final['status'] === 'delivered' && strlen($final['final_manifest_sha256']) === 64, 'immutable final edition required');
    return [
        'book_id'=>$book['id'], 'book_version'=>$final['version'], 'manifest_sha256'=>$final['final_manifest_sha256'],
        'edition_ref'=>'ED-260', 'proof_ref'=>'PROOF-260', 'evidence_ref'=>'APPROVAL-260',
        'quantity'=>5, 'unit'=>'copies', 'approved_at'=>approvalTime($db, $book['id']),
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z', time()+30*86400),
        'confirmed_manifest'=>true, 'confirmed_edition'=>true, 'confirmed_proof'=>true,
        'confirmed_quantity'=>true, 'confirmed_private'=>true, 'idempotency_key'=>'trial-260',
    ];
}
$body = manuscript('BK-260', $fixture ? 1 : 2, true);
check((int)$db->scalar('SELECT COUNT(*) FROM suite_active_authorities') === 0, 'delivery alone gives no print authority');
if (!$fixture) {
    $metadata = manuscript('META-260', 1, false);
    check(request($base,$metadata,409)['code'] === 'file_checksum_required', 'metadata-only hashes cannot authorise proofs');
    actor($installation,'');
    request($base, $body, 401);
    actor($installation,'member','editor');
    request($base, ['role'=>'owner']+$body, 403, ['X-Role'=>'owner']);
    actor($installation,$owner,'owner',true);
    request($base,$body,403);
    actor('',$owner);
    request($base,$body,403);
    actor($installation,$owner);
    foreach (array_keys($body) as $key) {
        request($base, array_diff_key($body, [$key=>true]), 422);
    }
    foreach ([
        ['role'=>'owner'], ['is_demo'=>false], ['confirmed_proof'=>1], ['confirmed_manifest'=>'true'],
        ['quantity'=>0], ['quantity'=>1000001], ['quantity'=>'5'], ['quantity'=>true], ['quantity'=>5.5],
        ['unit'=>'units'], ['unit'=>'pages'], ['unit'=>'copies '], ['expires_at'=>'2050-02-29T10:20:00Z'],
        ['approved_at'=>gmdate('Y-m-d\TH:i:s\Z', time()+3600)], ['expires_at'=>gmdate('Y-m-d\TH:i:s\Z')],
        ['manifest_sha256'=>'book'], ['evidence_ref'=>'free text'], ['evidence_ref'=>'proof-260'],
        ['edition_ref'=>'BK-260'], ['book_version'=>'2'], ['book_id'=>[]],
    ] as $wrong) request($base, $wrong+$body, 422);
    foreach ([
        ['book_version'=>$body['book_version']+1], ['book_id'=>'unknown'], ['manifest_sha256'=>str_repeat('0',64)],
        ['approved_at'=>'2020-01-01T00:00:00Z'],
    ] as $wrong) request($base, $wrong+$body, 409);
    check((int)$db->scalar('SELECT COUNT(*) FROM suite_authorities') === 0 &&
        (int)$db->scalar('SELECT COUNT(*) FROM suite_authority_files') === 0, 'denials must not persist records');
}

$snapshot = static function () use ($db): array {
    $rows = [];
    foreach (['settings','books','chapters','passes','deliveries','queries','responses','style_decisions'] as $table) {
        $rows[$table] = $db->query("SELECT * FROM $table ORDER BY id");
    }
    return $rows;
};
$unchanged = $snapshot();
$authority = request($base,$body,201)['authority'];
$id = $authority['id'];
$path = $base.'/'.$id;
check($authority['status'] === 'active' && $authority['version'] === 1, 'first active version');
check(request($path)['authority'] === $authority, 'read current version');
check(!preg_match('/Private|Confidential|LOCAL ONLY|file_name|internal_notes|manifest_json/', json_encode($authority)), 'minimal fields');
check($unchanged === $snapshot(), 'no operational changes after recording authority');
if ($fixture) {
    echo json_encode([
        'id'=>$id, 'version'=>1, 'appId'=>$installation, 'ownerId'=>$owner,
        'bookId'=>$body['book_id'], 'bookCode'=>$authority['book_code'], 'editionRef'=>$body['edition_ref'],
        'proofRef'=>$body['proof_ref'], 'evidenceRef'=>$body['evidence_ref'], 'expiresAt'=>$body['expires_at'],
        'book_code'=>$authority['book_code'], 'edition_ref'=>$body['edition_ref'], 'proof_ref'=>$body['proof_ref'],
        'evidence_ref'=>$body['evidence_ref'], 'quantity'=>$body['quantity'], 'unit'=>$body['unit'], 'expires_at'=>$body['expires_at'],
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

check(request($base,array_reverse($body,true),201)['replayed'] === true, 'matching retry');
request($base,['quantity'=>6]+$body,409);
request($base,['quantity'=>5.0]+$body,422);
request($base,['idempotency_key'=>'second']+$body,409);
$revoke = ['version'=>1,'idempotency_key'=>'revoke-key'];
actor('another-app',$owner);
request($path,null,404);
request($path.'/revoke',$revoke,404);
actor($installation,'different-owner');
request($path,null,404);
actor($installation,$owner);
request($path.'/revoke',['version'=>2]+$revoke,409);
foreach ([
    "UPDATE books SET version=version+1",
    "UPDATE books SET final_manifest_json='[]'",
    "UPDATE books SET final_manifest_json='invalid'",
    "UPDATE books SET final_manifest_sha256='different'",
    "UPDATE passes SET reviewed_version_no=1 WHERE pass_type='proofread'",
    "UPDATE passes SET version=version+1",
    "UPDATE deliveries SET file_sha256='changed' WHERE status='current'",
    "UPDATE deliveries SET status='superseded' WHERE status='current'",
    "UPDATE settings SET setup_completed=0",
] as $stale) {
    // Isolated rollback probes only, never used in fixture mode.
    $db->pdo()->beginTransaction();
    $db->execute($stale);
    request($path,null,409);
    check((int)$db->scalar('SELECT COUNT(*) FROM suite_active_authorities') === 0, 'stale projection must close');
    $db->pdo()->rollBack();
}
check(request($path.'/revoke',$revoke)['authority']['version'] === 2, 'versioned revocation');
request($path.'/revoke',['version'=>1.0]+$revoke,422);
check(request($path.'/revoke',$revoke)['replayed'] === true, 'revocation retry');
check(request($path)['authority'] === ['id'=>$id,'status'=>'revoked','version'=>2], 'revoked evidence withheld');
request($base,$body,409);
request($base,['idempotency_key'=>'try-again']+$body,409);
check((int)$db->scalar('SELECT COUNT(*) FROM suite_active_authorities') === 0, 'replay cannot reopen revoked evidence');
check((int)$db->scalar("SELECT COUNT(*) FROM audit_log WHERE entity_type='suite_authority'") === 2, 'audit exactly once');
$replacement = request($base,['proof_ref'=>'PROOF-261','evidence_ref'=>'APPROVAL-261','idempotency_key'=>'new-proof']+$body,201)['authority'];
check($replacement['id'] !== $id && $replacement['status'] === 'active', 'fresh approval is a separate authority');
check($snapshot() === $unchanged, 'guest business records unchanged');
echo "FL-208 C260 passed: v2 upgrade, authentic owner scope, current signed manuscript, proofread passes, expiry, stale reads, retry and revocation.\n";
