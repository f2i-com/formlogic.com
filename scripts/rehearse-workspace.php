<?php
declare(strict_types=1);

// CLI fixture called in four separate processes by test-workspace.py --migration.
use FormLogic\Database\{MySQLConnection, SQLiteConnection, WorkspaceSchema};

function verify(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

$phase = $argv[1] ?? '';
$root = getenv('WORKSPACE_TEST_ROOT');
$database = (string)getenv('DB_DATABASE');
verify(PHP_SAPI === 'cli' && getenv('APP_ENV') === 'testing' && $root && is_dir("$root/data")
    && in_array($phase, ['populate', 'upgrade', 'rollback', 'reapply'], true)
    && preg_match('/^fl_test_[a-f0-9]{16}$/D', $database)
    && (int)getenv('DB_PORT') > 0 && (int)getenv('DB_PORT') !== 3306, 'Expected private test runner');
foreach (['WORKSPACE_READ','WORKSPACE_WRITE','WORKSPACE_EVENTS'] as $flag) {
    verify(getenv($flag) === '0', 'Keep all gates off');
}
require __DIR__.'/../formlogic/backend/vendor/autoload.php';
$priorWorkspace = getenv('WORKSPACE_SUITE_UPGRADE') === '1';
if ($phase === 'populate' || $phase === 'rollback') {
    if ($priorWorkspace) require "$root/WorkspaceSchema.php";
    require "$root/MySQLConnection.php";
    require "$root/SQLiteConnection.php";
}
$mysql = new MySQLConnection([
    'host'=>'127.0.0.1', 'port'=>(int)getenv('DB_PORT'), 'database'=>$database,
    'username'=>'root', 'password'=>getenv('DB_PASSWORD'), 'charset'=>'utf8mb4', 'collation'=>'utf8mb4_unicode_ci',
]);
$db = $mysql->getConnection();
verify(realpath("$root/data") === realpath($db->query('SELECT @@datadir')->fetchColumn()), 'Wrong test database');
$mysql->ensureSchemaCurrent();
$mysql->ensureSchemaCurrent();
verify($db->query("SELECT meta_value FROM schema_meta WHERE meta_key='schema_stamp'")->fetchColumn() === MySQLConnection::schemaCodeStamp(), 'Incorrect schema stamp');
$present = array_intersect(array_keys(WorkspaceSchema::tables()), $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
verify(count($present) === ($phase === 'populate' && !$priorWorkspace ? 0 : 8), 'Unexpected workspace table count');
$suites = array_intersect(array_keys(FormLogic\Database\SuiteSchema::tables()), $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
verify(count($suites) === ($phase === 'populate' ? 0 : 8), 'Unexpected suite table count');
if ($priorWorkspace && $phase === 'populate') {
    $db->exec("INSERT INTO workspace_businesses VALUES('mine','owner','Existing business',1)");
    $db->exec("INSERT INTO workspace_instances VALUES('app','mine','existing','North','owner',1)");
}
if ($priorWorkspace) {
    verify($db->query("SELECT site FROM workspace_instances WHERE app_id='app'")->fetchColumn() === 'North', 'Lost membership');
}
if ($phase === 'upgrade') {
    $db->exec("INSERT INTO suite_releases VALUES(REPEAT('a',64),'v1',REPEAT('b',64),'[]','paused',1)");
    if ($priorWorkspace) {
        $db->exec("INSERT INTO suite_import_receipts VALUES(REPEAT('c',64),REPEAT('d',64),'owner','mine','North','existing','app',1)");
    }
}
if ($phase !== 'populate') {
    verify($db->query("SELECT state FROM suite_releases")->fetchColumn() === 'paused', 'Rollback restored access');
    if ($priorWorkspace) {
        verify($db->query("SELECT app_id FROM suite_import_receipts")->fetchColumn() === 'app', 'Rollback lost import receipt');
    }
}
$forms = new SQLiteConnection("$root/previous-forms");
$form = $forms->getFormDatabase('existing-form', true);
if ($phase === 'populate') {
    $db->exec("INSERT INTO users(id,email,password_hash,name) VALUES('owner','local@example.test','x','Local owner')");
    $db->exec("INSERT INTO apps(id,owner_id,name,slug,custom_screen,custom_logic) VALUES('app','owner','Example','sample-pit','<p>Original</p>','return 123')");
    $db->exec("INSERT INTO app_roles(id,app_id,name) VALUES('role','app','Restricted observer')");
    $db->exec("INSERT INTO forms(id,user_id,title,logic_script) VALUES('existing-form','owner','Original','return 321')");
    $db->exec("INSERT INTO pack_installations(id,user_id,pack_id,pack_name,form_ids,app_ids) VALUES('existing','owner','local','Local',JSON_ARRAY('existing-form'),JSON_ARRAY('app'))");
    $form->exec("INSERT INTO fields(id,type,label,field_order) VALUES('extra','text','Custom label',1)");
    $form->exec("INSERT INTO responses(id,answers) VALUES('old',json_object('extra','0007'))");
}
if ($phase === 'upgrade') {
    $mysql->ensureSchemaCurrent(true);
    $db->exec("INSERT INTO workspace_audit(id,link_id,revision,actor,action,trace_id,occurred_at) VALUES('proof','fixture',1,'owner','pause','trace',1)");
}
if ($phase !== 'populate') {
    verify($db->query("SELECT action FROM workspace_audit WHERE id='proof'")->fetchColumn() === 'pause', 'Missing retained evidence');
}
$state = [];
foreach (['apps','app_roles','forms','pack_installations'] as $table) {
    $state[$table] = $db->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
    verify(count($state[$table]) === 1, "Unexpected $table count");
}
$state['fields'] = $form->query('SELECT * FROM fields')->fetchAll(PDO::FETCH_ASSOC);
$state['old'] = $form->query("SELECT * FROM responses WHERE id='old'")->fetch(PDO::FETCH_ASSOC);
verify(count($state['fields']) === 1 && is_array($state['old']), 'Missing custom field or response');
$encoded = json_encode($state, JSON_THROW_ON_ERROR);
if ($phase === 'populate') {
    file_put_contents("$root/baseline.json", $encoded);
}
verify(file_get_contents("$root/baseline.json") === $encoded, 'Existing metadata or records changed');
if ($phase === 'rollback') {
    $form->exec("INSERT INTO responses(id,answers) VALUES('later',json_object('extra','0008'))");
}
if ($phase === 'reapply') {
    verify($form->query("SELECT json_extract(answers,'$.extra') FROM responses WHERE id='later'")->fetchColumn() === '0008', 'Rollback write lost');
}
echo $phase.' '.MySQLConnection::schemaCodeStamp().' passed'.PHP_EOL;
