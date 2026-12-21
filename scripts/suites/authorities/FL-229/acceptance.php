<?php
declare(strict_types=1);

// Local guest acceptance only. Ordinary runs use SQLite :memory: and create no files.
use App\AppFactory;
use SlimCompat\Psr7\ServerRequest;
use SoftnKit\Db;

function check(bool $ok, string $detail): void
{
    if (!$ok) throw new RuntimeException('FL-229: '.$detail);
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
    $native = (string)$db->scalar('SELECT submitted_at FROM tenders WHERE id=?', [$id]);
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
    check(in_array('tenders',$tables,true) && in_array('requirements',$tables,true) && in_array('submission_packs',$tables,true),
        'fixture must use a freshly installed FL-229 database');
    foreach (['tenders','requirements','submission_packs','suite_authorities','owners','attachments','reviews','responses'] as $name) {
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
foreach (['TenderUtils','TenderRepository','DemoSeeder','TenderController','AppFactory'] as $file) {
    require_once $backend.'/src/'.$file.'.php';
}
actor($installation, $owner);
if (!$fixture) {
    putenv('SOFTN_DB_PATH=:memory:');
    $old = Db::shared();
    $old->ensureMigrated($backend.'/migrations', 2, $backend.'/schema.sql');
    $old->execute("INSERT INTO owners(id,owner_code,full_name,created_at,updated_at)
                   VALUES ('legacy','OLD','Existing owner','test','test')");
    $wiring = AppFactory::create();
    check($old->userVersion() === 3 && $old->scalar("SELECT full_name FROM owners WHERE id='legacy'") === 'Existing owner',
        'v2 upgrade must preserve prior data');
} else {
    $wiring = AppFactory::create($dbPath);
}
$app = $wiring['app'];
$db = $wiring['db'];
check($db->userVersion() === 3, 'v3 required');
$base = 'suite-authorities/C281';
$today = gmdate('Y-m-d');
$day = static fn(int $offset): string => gmdate('Y-m-d', time()+86400*$offset);
if (!$db->scalar("SELECT setup_completed FROM settings WHERE id='default'")) {
    request('setup', ['practice_name'=>$site, 'load_demo'=>false]);
}
check($db->scalar("SELECT practice_name FROM settings WHERE id='default'") === $site, 'site mismatch');
$tender = request('tenders', [
    'tender_code'=>'TND-281', 'title'=>'Example facilities contract', 'issuing_authority'=>'Example district',
    'open_date'=>$day(-12), 'internal_review_date'=>$day(-4), 'submission_due_date'=>$day(1),
    'internal_notes'=>'DO-NOT-TRANSFER', 'bid_price_cents'=>2350062, 'owner_user_id'=>$owner,
], 201)['tender'];
$tid = $tender['id'];
$requirement = request('requirements', [
    'tender_id'=>$tid, 'clause_number'=>'1.1', 'requirement_code'=>'REQ-0281', 'title'=>'Provide signed schedule',
    'requires_attachment'=>true, 'is_mandatory'=>true, 'internal_due_date'=>$day(-5),
], 201)['requirement'];
$rid = $requirement['id'];
$attachment = request('attachments', [
    'requirement_id'=>$rid, 'file_name'=>'LOCAL-EVIDENCE.pdf', 'document_label'=>'Signed submission schedule',
    'file_size_kb'=>40, 'document_date'=>$day(-8), 'expiry_date'=>$day(100),
], 201)['attachment'];
request('reviews', [
    'requirement_id'=>$rid, 'attachment_id'=>$attachment['id'], 'decision'=>'approved',
    'review_note'=>'Original submission approval only',
], 201);
request('tenders/'.$tid.'/mark-ready', []);
$issued = request('tenders/'.$tid.'/submission-packs', [], 201)['pack'];
$requirement = request('requirements/'.$rid)['requirement'];
$body = [
    'tender_id'=>$tid, 'tender_version'=>request('tenders/'.$tid)['tender']['version'],
    'pack_id'=>$issued['id'], 'pack_version'=>$issued['version'],
    'requirement_id'=>$rid, 'requirement_version'=>$requirement['version'],
    'award_ref'=>'AWARD-281', 'evidence_ref'=>'SIGN-281', 'awarded_at'=>gmdate('Y-m-d\TH:i:s\Z'),
    'signed_at'=>gmdate('Y-m-d\TH:i:s\Z'), 'delivery_date'=>$day(30),
    'confirmed_award'=>true, 'confirmed_signed'=>true, 'confirmed_delivery'=>true,
    'idempotency_key'=>'test-281',
];
if (!$fixture) request($base, $body, 409);
request('tenders/'.$tid.'/submit', ['submission_receipt_ref'=>'SUB-281']);
$body['tender_version'] = request('tenders/'.$tid)['tender']['version'];
$body['pack_version'] = request('submission-packs')['submission_packs'][0]['version'];
$body['awarded_at'] = $body['signed_at'] = approvalTime($db, $tid);
check((int)$db->scalar('SELECT COUNT(*) FROM suite_active_authorities') === 0, 'a submission grants no authority');
if (!$fixture) {
    actor($installation,'');
    request($base, $body, 401);
    actor($installation,'member','staff');
    request($base, ['role'=>'owner']+$body, 403, ['X-Role'=>'owner']);
    actor($installation,$owner,'owner',true);
    request($base,$body,403);
    actor('',$owner);
    request($base,$body,403);
    actor($installation,$owner);
    foreach (['delivery_date','confirmed_delivery','confirmed_signed','confirmed_award','idempotency_key',
        'award_ref','awarded_at','signed_at','evidence_ref','tender_version','pack_version','requirement_version'] as $key) {
        request($base, array_diff_key($body, [$key=>true]), 422);
    }
    foreach ([
        ['role'=>'owner'], ['is_demo'=>false], ['confirmed_award'=>1], ['confirmed_signed'=>'true'], ['user_id'=>$owner],
        ['delivery_date'=>$today], ['delivery_date'=>'2099-02-29'], ['signed_at'=>$day(1).'T01:01:01Z'],
        ['awarded_at'=>$today.'T25:00:00Z'], ['evidence_ref'=>'free text'], ['evidence_ref'=>'award-281'],
        ['award_ref'=>'SUB-281'], ['pack_version'=>'2'], ['requirement_id'=>[]],
    ] as $wrong) request($base, $wrong+$body, 422);
    foreach ([
        ['pack_version'=>$body['pack_version']+1], ['tender_version'=>$body['tender_version']+1],
        ['requirement_version'=>$body['requirement_version']+1], ['pack_id'=>'unrelated'],
        ['awarded_at'=>$day(-1).'T01:01:01Z'],
    ] as $wrong) request($base, $wrong+$body, 409);
    check((int)$db->scalar('SELECT COUNT(*) FROM suite_authorities') === 0, 'denials must not persist records');
}

$snapshot = static function () use ($db): array {
    $rows = [];
    foreach (['settings','tenders','requirements','submission_packs','reviews','attachments','responses','owners'] as $table) {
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
check(!preg_match('/DO-NOT-TRANSFER|LOCAL-EVIDENCE|2350062|internal_notes|manifest_json/', json_encode($authority)), 'minimal fields');
check($unchanged === $snapshot(), 'no operational changes after recording authority');
if ($fixture) {
    echo json_encode([
        'id'=>$id, 'version'=>1, 'appId'=>$installation, 'ownerId'=>$owner,
        'tenderId'=>$tid, 'tenderCode'=>$authority['tender_code'], 'requirementId'=>$rid,
        'requirementCode'=>$authority['requirement_code'], 'packId'=>$issued['id'],
        'awardRef'=>$body['award_ref'], 'evidenceRef'=>$body['evidence_ref'], 'deliveryDate'=>$body['delivery_date'],
    ], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

check(request($base,array_reverse($body,true),201)['replayed'] === true, 'matching retry');
request($base,['delivery_date'=>$day(31)]+$body,409);
request($base,['pack_version'=>(float)$body['pack_version']]+$body,422);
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
    "UPDATE submission_packs SET version=version+1",
    "UPDATE submission_packs SET manifest_json='[]'",
    "UPDATE submission_packs SET manifest_json='invalid'",
    "UPDATE submission_packs SET status='superseded'",
    "UPDATE attachments SET expiry_date='2000-01-01'",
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
$replacement = request($base,['evidence_ref'=>'SIGN-282','idempotency_key'=>'new-proof']+$body,201)['authority'];
check($replacement['id'] !== $id && $replacement['status'] === 'active', 'fresh approval is a separate authority');
check($snapshot() === $unchanged, 'guest business records unchanged');
echo "FL-229 C281 passed: v2 upgrade, authentic owner scope, exact pack, expiry, stale reads, retry and revocation.\n";
