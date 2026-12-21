<?php
declare(strict_types=1);

namespace App;

use PDO;
use SlimCompat\App;

/** Included only in the private FL-001 candidate. Staff cannot impersonate this host service. */
final class KitReservations
{
    private const ACTOR = 'workspace-kit';
    private const PATH = '/api/workspace/kit-reservations';

    public function __construct(private PDO $db, private HireRepository $repo) {}

    public function register(App $app): void
    {
        $app->post(self::PATH, [$this, 'reserve']);
    }

    public function reserve($req, $res)
    {
        $actor = $req->getAttribute('actor');
        if (($actor['mode'] ?? '') !== 'hosted' || ($actor['user_id'] ?? '') !== self::ACTOR
            || ($actor['raw_role'] ?? '') !== 'staff' || !TrustedContext::isStaffOrOwner($actor)) {
            return $res->withJson(['error_code'=>'not_permitted'], 403);
        }
        $p = $req->getParsedBody();
        $keys = ['effect', 'asset_id', 'asset_version', 'settings_version', 'qty', 'start_date', 'end_date'];
        if (!is_array($p) || count($p) !== count($keys) || array_diff($keys, array_keys($p))
            || !is_string($p['effect']) || !preg_match('/^[0-9a-f]{64}$/D', $p['effect'])
            || !is_string($p['asset_id']) || !preg_match('/^[1-9][0-9]{0,17}$/D', $p['asset_id'])
            || !is_int($p['qty']) || $p['qty'] < 1 || $p['qty'] > 1000000
            || !is_int($p['asset_version']) || !is_int($p['settings_version'])
            || !is_string($p['start_date']) || !is_string($p['end_date'])) {
            return $res->withJson(['error_code'=>'bad_request'], 422);
        }
        try {
            $receipt = Database::transaction($this->db, function () use ($p, $actor) {
                // Take the same writer reservation as HireRepository before checking for replay.
                $this->db->exec('UPDATE settings SET version=version WHERE id=1');
                $idempotency = new IdempotencyService($this->db);
                $hash = IdempotencyService::hashBody($p);
                $hit = $idempotency->lookup($p['effect'], 'POST', self::PATH, self::ACTOR, $hash);
                if ($hit !== null) {
                    if ($hit['conflict'] || empty($hit['payload']['booking_id'])) {
                        throw new HttpException(409, 'receipt_conflict', 'Reservation changed.');
                    }
                    return $hit['payload'];
                }
                $conflict = $this->db->prepare('SELECT 1 FROM bookings WHERE customer_ref=? LIMIT 1');
                $conflict->execute(['C004-' . $p['effect']]);
                if ($conflict->fetchColumn()) {
                    throw new HttpException(409, 'manual_conflict', 'Review the existing booking.');
                }
                // This contract only supports zero-rate internal stock at the selected depot.
                $check = $this->db->prepare("SELECT s.depot_name FROM assets a JOIN settings s ON s.id=1
                    WHERE a.id=? AND a.version=? AND a.tracking_mode='bulk' AND a.status='active'
                    AND a.quantity_unit='each' AND a.is_demo=0 AND a.daily_rate_cents=0 AND a.deposit_cents=0
                    AND s.setup_completed=1 AND s.version=? AND trim(s.depot_name)<>''");
                $check->execute([$p['asset_id'], $p['asset_version'], $p['settings_version']]);
                $depot = $check->fetchColumn();
                if ($depot === false) {
                    throw new HttpException(409, 'stale_mapping', 'Review the depot and stock mapping.');
                }
                $booking = $this->repo->createBooking([
                    'customer_name'=>$depot, 'customer_ref'=>'C004-' . $p['effect'],
                    'period_type'=>'day', 'start_date'=>$p['start_date'], 'end_date'=>$p['end_date'],
                    'status'=>'reserved', 'lines'=>[['asset_id'=>$p['asset_id'], 'qty'=>$p['qty']]],
                ], $actor);
                $receipt = ['booking_id'=>(string)$booking['id']];
                $idempotency->store($p['effect'], 'POST', self::PATH, self::ACTOR, $hash, 201, $receipt);
                return $receipt;
            });
            return $res->withJson($receipt, 201);
        } catch (HttpException $e) {
            return $res->withJson(['error_code'=>'reservation_conflict'], 409);
        } catch (\Throwable $e) {
            return $res->withJson(['error_code'=>'unavailable'], 503);
        }
    }
}
