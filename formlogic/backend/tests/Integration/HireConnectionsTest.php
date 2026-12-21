<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Database\{MySQLConnection, SQLiteConnection};
use FormLogic\Services\{AppService, AppUserService, FileStorageService, FormService, HostedAppService,
    NativeAppService, PackService, SandboxRunner, SoftnPackCatalog};
use FormLogic\Services\Workspace\{HireAdapter, PolicyFailure, WorkspaceService};
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/HireHostChecks.php';

/** Private staging only. No live inventory, contacts, deployment or customer settings. */
final class HireConnectionsTest extends TestCase
{
    use HireHostChecks;
    private NativeAppService $native;
    private string $temporary;
    private string $owner;
    private \FormLogic\Database\MySQLConnection $suiteDb;
    private \FormLogic\Services\PackService $suitePacks;
    private const DAY = '2030-10-05';

    private function install(): array
    {
        $root = getenv('WORKSPACE_TEST_ROOT');
        $packs = getenv('WORKSPACE_TEST_PACKS');
        if (!$root || !$packs || !is_file("$packs/FL-001/pack/pack.json")
            || json_decode(file_get_contents("$packs/FL-001/pack/pack.json"), true)['version'] !== '1.1.1') {
            self::markTestSkipped('Use scripts/test-workspace.py with the private stage-hire.py output.');
        }
        self::assertMatchesRegularExpression('/^fl_test_[a-f0-9]{16}$/D', getenv('DB_DATABASE'));
        self::assertNotEquals(3306, (int)getenv('DB_PORT'));
        $sql = new MySQLConnection(['host'=>'127.0.0.1', 'port'=>(int)getenv('DB_PORT'), 'database'=>getenv('DB_DATABASE'),
            'username'=>'root', 'password'=>getenv('DB_PASSWORD'), 'charset'=>'utf8mb4', 'collation'=>'utf8mb4_unicode_ci']);
        $db = $sql->getConnection();
        self::assertDirectoryExists("$root/data");
        self::assertSame(realpath("$root/data"), realpath($db->query('SELECT @@datadir')->fetchColumn()));
        $sql->ensureSchemaCurrent();
        $this->owner = 'owner-'.bin2hex(random_bytes(8));
        $db->prepare("INSERT INTO users (id,email,password_hash,name,plan,cloud_until)
            VALUES(?,?,'x','Local owner','personal',DATE_ADD(NOW(),INTERVAL 30 DAY))")
            ->execute([$this->owner, $this->owner.'@example.test']);
        $this->temporary = $root.'/'.bin2hex(random_bytes(6));
        mkdir($this->temporary, 0700, true);
        $forms = new FormService($sql, new SQLiteConnection("$this->temporary/forms"), null,
            new FileStorageService(['storagePath'=>"$this->temporary/uploads"]));
        $this->native = new NativeAppService("$this->temporary/native");
        $this->host = new WorkspaceService($sql,$this->native,new AppUserService($sql));
        $this->hostDb = $db;
        $installer = new PackService($sql, $forms, new AppService($sql, $forms), new AppUserService($sql),
            new HostedAppService(new SandboxRunner(), "$this->temporary/hosted"), $this->native);
        $this->suiteDb=$sql;
        $this->suitePacks=$installer;
        $ids = [];
        foreach (['FL-001','FL-002','FL-033'] as $code) {
            $path = "$packs/$code/pack";
            $meta = json_decode(file_get_contents("$path/pack.json"), true, 32, JSON_THROW_ON_ERROR);
            $slug = $meta['slug'];
            $local = "$this->temporary/packs-$code/$slug";
            mkdir($local, 0700, true);
            foreach (['pack.json','install.json',$meta['softnArchive']] as $name) {
                self::assertTrue(copy("$path/$name", "$local/$name"));
            }
            $catalog = new SoftnPackCatalog("$this->temporary/packs-$code");
            $pack = $installer->importPack($catalog->buildInstallablePack($slug, 'softn_only'), $this->owner, approvedConnectorGrants:[]);
            $ids[] = $pack['apps'][0]['id'];
        }
        return $ids;
    }

    private function api(string $app, string $path, ?array $body=null, int $expected=0, string $query='', string $method='POST'): array
    {
        $who = ['appId'=>$app, 'userId'=>$this->owner, 'roleId'=>'owner'];
        $response = $this->native->containerRequest($app, [
            'method'=>$body === null ? 'GET' : $method, 'path'=>'/api/'.$path, 'query'=>$query,
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>$body === null ? '' : base64_encode(json_encode((object)$body, JSON_THROW_ON_ERROR)),
        ], $who+['authenticated'=>true,'userRole'=>'owner','formlogic'=>$who], 1);
        $text = base64_decode($response['bodyBase64']);
        self::assertContains($response['status'], $expected ? [$expected] : [200,201], $path.' '.substr($text, 0, 160));
        return json_decode($text, true, 64, JSON_THROW_ON_ERROR);
    }

    private function context(string $id, string $from, string $to): array
    {
        $fields = HireAdapter::contract($id)['fields'];
        return [
            'route'=>$id, 'active'=>true, 'read'=>true, 'write'=>true, 'events'=>true, 'owners_approved'=>true,
            'actor'=>$this->owner, 'source_install'=>$from, 'destination_install'=>$to, 'mapping_verified'=>true,
            'source_project'=>$this->native->projectKey($from), 'destination_project'=>$this->native->projectKey($to),
            'source_business'=>'organisation', 'destination_business'=>'organisation', 'source_site'=>'A', 'destination_site'=>'A',
            'mapping_revision'=>1, 'grants_current'=>true, 'versions_current'=>true, 'source_current'=>true, 'authority_verified'=>true,
            'grants'=>['propose','accept','review','apply','handoff'], 'permitted_fields'=>$fields, 'selected_fields'=>$fields,
            'native_action_verified'=>true, 'handoff_only'=>true, 'local_revisions'=>['stop_ref'=>1,'window_at'=>1],
        ];
    }

    private function denied(callable $fn): void
    {
        try {
            $fn();
            self::fail('An unsupported or unauthorised request was accepted.');
        } catch (PolicyFailure $failure) {
            self::assertContains($failure->getCode(), [403,409,422]);
        }
    }

    /** Two independent PHP processes receive a reviewed request for the only remaining stock. */
    private function compete(array $context, array $maps, array $digests): array
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
        $adapter = new FormLogic\Services\Workspace\HireAdapter(new FormLogic\Services\NativeAppService($input['path']));
        try {
            echo $adapter->apply($input['context'], $input['mapping'], $input['digest']);
        } catch (FormLogic\Services\Workspace\PolicyFailure $e) {
            echo $e->getMessage();
        }
        PHP;
        $workers = [];
        foreach ($maps as $n=>$map) {
            $process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', '-r', $code],
                [['pipe','r'],['pipe','w'],['pipe','w']], $pipes, dirname(__DIR__, 2));
            self::assertIsResource($process);
            $workers[] = [$process, $pipes];
        }
        foreach ($workers as $n=>[, $pipes]) {
            fwrite($pipes[0], json_encode(['path'=>"$this->temporary/native", 'context'=>$context,
                'mapping'=>$maps[$n], 'digest'=>$digests[$n]], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
        }
        $results = [];
        foreach ($workers as [$process, $pipes]) {
            $results[] = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr);
        }
        return $results;
    }

    public function testConfirmedKitCompetitionAndRestrictedDispatch(): void
    {
        [$hire, $party, $courier] = $this->install();
        $adapter = new HireAdapter($this->native);
        $this->api($hire, 'setup', ['depot_name'=>'Internal stock', 'currency'=>'AUD']);
        $this->api($party, 'setup', ['business_name'=>'Party stock', 'currency'=>'AUD', 'turnaround_days'=>1]);
        $asset = $this->api($hire, 'assets', ['sku'=>'DEP-01', 'name'=>'Internal marquee',
            'tracking_mode'=>'bulk', 'total_qty'=>3, 'quantity_unit'=>'each', 'daily_rate_cents'=>0])['asset']['id'];
        $component = $this->api($party, 'components', ['sku'=>'MRQ-01', 'name'=>'Marquee',
            'total_qty'=>6, 'daily_rate_cents'=>98123, 'quantity_unit'=>'each'])['component']['id'];
        $kit = $this->api($party, 'kits', ['code'=>'TEST-01', 'name'=>'Kit', 'guest_capacity'=>50,
            'package_price_cents'=>1234567, 'items'=>[['component_id'=>$component, 'qty_required'=>3]]])['kit']['id'];
        $ctx = $this->context('C004', $party, $hire);
        $maps = $digests = [];
        foreach ([0,1,2] as $n) {
            $reservation = $this->api($party, 'reservations', [
                'event_name'=>'Test '.$n, 'customer_name'=>'Private guest', 'customer_contact'=>'Not for dispatch',
                'delivery_date'=>self::DAY, 'event_date'=>'2030-10-06', 'collection_date'=>'2030-10-07',
                'kits'=>[['kit_id'=>$kit, 'qty'=>1]],
            ])['reservation']['id'];
            $map = ['zone'=>'Australia/Sydney', 'reservation'=>(string)$reservation, 'component'=>(string)$component,
                'kit'=>(string)$kit, 'asset'=>(string)$asset];
            $this->denied(fn () => $adapter->project('C004', 'propose', $ctx, $map));
            $this->api($party, "reservations/$reservation/confirm", [], $n < 2 ? 200 : 409);
            if ($n === 2) {
                break;
            }
            $proposal = $adapter->project('C004', 'propose', $ctx, $map);
            self::assertSame('3', $proposal['source']['quantity']);
            self::assertSame('2030-10-04T14:00:00.000000Z', $proposal['source']['start_at']['utc']);
            self::assertSame('2030-10-08T13:00:00.000000Z', $proposal['source']['end_at']['utc']);
            self::assertSame($proposal, $adapter->project('C004', 'accept', $ctx, $map));
            $maps[] = $map;
            $digests[] = $proposal['digest'];
        }
        foreach (['grants_current'=>false, 'read'=>false, 'destination_site'=>'B', 'destination_business'=>'other',
                  'versions_current'=>false, 'permitted_fields'=>[], 'selected_fields'=>[]] as $key=>$bad) {
            $this->denied(fn () => $adapter->project('C004', 'propose', [$key=>$bad]+$ctx, $maps[0]));
        }
        $this->denied(fn () => $adapter->apply($ctx, $maps[0], $digests[0]));
        $approved = ['accepted'=>true] + $ctx;
        $this->denied(fn () => $adapter->apply($approved, $maps[1], $digests[0]));
        $this->api($hire, 'workspace/kit-reservations', [], 403);
        $results = $this->compete($approved, $maps, $digests);
        self::assertContains('reservation_conflict', $results, implode(',', $results));
        $winners = array_filter($results, 'ctype_digit');
        self::assertCount(1, $winners, implode(',', $results));
        $index = array_key_first($winners);
        $id = $winners[$index];
        self::assertSame($id, $adapter->apply($approved, $maps[$index], $digests[$index]));
        $booking = $this->api($hire, "bookings/$id")['booking'];
        self::assertSame('reserved', $booking['status']);
        self::assertSame('Internal stock', $booking['customer_name']);
        self::assertSame(0, $booking['hire_subtotal_cents']);
        $this->api($hire, "bookings/$id", ['status'=>'active','version'=>$booking['version']], 200, '', 'PATCH');
        $this->api($hire, "bookings/$id/returns", ['lines'=>[['booking_line_id'=>$booking['lines'][0]['id'],
            'qty_returned'=>2,'return_condition'=>'good']]]);
        $available = $this->api($hire, 'availability', null, 200, 'start_date=2030-10-05&end_date=2030-10-07');
        self::assertSame(2, $available['items'][0]['available_qty']);
        $this->dispatchReview($party, $courier, $maps[0]['reservation'], $adapter);
    }

    private function dispatchReview(string $party, string $courier, string $reservation, HireAdapter $adapter): void
    {
        $this->api($courier, 'setup', ['depot_name'=>'Courier','service_areas'=>['West'],
            'delivery_outcomes'=>['Delivered','Missing'], 'currency'=>'AUD','version'=>1]);
        $run = $this->api($courier, 'runs', ['run_code'=>'DAY-01','run_date'=>self::DAY,'driver_name'=>'Private driver',
            'vehicle_rego'=>'QA-01','service_area'=>'West'])['run']['id'];
        $loadRow = $this->api($party, 'loads', ['van_name'=>'Store van', 'load_date'=>self::DAY,
            'load_type'=>'delivery', 'van_capacity_kg'=>1500, 'reservation_ids'=>[$reservation]])['load'];
        $load = $loadRow['id'];
        $consignment = $this->api($courier, 'consignments', ['consignment_code'=>'QA-001','sender_name'=>'Private depot',
            'external_ref_id'=>$loadRow['load_code'],
            'recipient_name'=>'Private venue','pickup_address'=>'Local depot','delivery_address'=>'Local venue',
            'service_area'=>'West','booked_on'=>self::DAY, 'parcels'=>[['parcel_barcode'=>'LOCAL001','weight_grams'=>2000]]]);
        $stop = $this->api($courier, "runs/$run/stops", ['consignment_id'=>$consignment['consignment']['id'],
            'stop_type'=>'delivery','eta_window'=>'2030-10-05T09:30:00+10:00'])['stop']['id'];
        $ctx = $this->context('C005', $party, $courier);
        $map = ['zone'=>'Australia/Sydney', 'load'=>(string)$load, 'stop'=>(string)$stop,
            'consignment'=>(string)$consignment['consignment']['id']];
        $this->denied(fn () => $adapter->project('C005','propose',$ctx,$map));
        $this->api($party, "loads/$load/pack-order/$reservation", []);
        $this->denied(fn () => $adapter->project('C005','propose',$ctx,['consignment'=>'99999']+$map));
        $card = $adapter->project('C005','propose',$ctx,$map);
        self::assertTrue($card['review_only']);
        self::assertSame(['load_ref'], array_keys($card['source']));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $card['source']['load_ref']);
        self::assertSame((string)$stop, $card['local']['stop_ref']['value']);
        self::assertSame('2030-10-04T23:30:00.000000Z', $card['local']['window_at']['value']['utc']);
        self::assertDoesNotMatchRegularExpression('/Private|address|price|guest|contact|piece_count|:(1234567|98123)/i',
            json_encode($card, JSON_THROW_ON_ERROR));
        $this->denied(fn () => $adapter->project('C005','propose',['handoff_only'=>false]+$ctx,$map));
        $this->denied(fn () => $adapter->project('C005','propose',['grants'=>['propose']]+$ctx,$map));
        $this->denied(fn () => $adapter->project('C005','apply',$ctx,$map));
        $this->api($party, "loads/$load/dispatch", []);
        $this->denied(fn () => $adapter->project('C005','review',$ctx,$map));
    }
}
