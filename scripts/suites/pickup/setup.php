<?php
declare(strict_types=1);

use SoftnKit\AppKernel;
use SoftnKit\Db;
use SoftnKit\HttpException;
use SoftnKit\TrustedContext;
use SoftnKit\Validator;

// Existing orders stay outside the review workflow. A different location
// requires a separate installation, never a reassignment of the old queue.
function registerPickup($app, Db $db): void
{
    $app->post('/api/workspace/pickup', function ($req, $res) use ($db) {
        TrustedContext::requireOwner(AppKernel::actor($req));
        $body = AppKernel::input($req);
        $site = Validator::requiredString($body['site'] ?? null, 'site', 100, 'Pickup location');
        if (($body['confirmed'] ?? null) !== true || preg_match('/[\x00-\x1f\x7f]/', $site)) {
            HttpException::unprocessable('Confirm the pickup location.');
        }
        $db->transaction(function () use ($db, $site) {
            $db->execute('INSERT OR IGNORE INTO pickup_setup (id,site,setup_completed) VALUES(1,?,1)', [$site]);
            if ($db->scalar('SELECT site FROM pickup_setup WHERE id=1 AND setup_completed=1') !== $site) {
                HttpException::conflict('This kitchen already has a pickup location.');
            }
        });
        return $res->withJson(['ok' => true]);
    });
}

function recordPickup(Db $db, int $id, int $version): void
{
    $db->execute('INSERT INTO pickup_ready(order_id,version,ready_at,site)
        SELECT ?,?,?,site FROM pickup_setup WHERE id=1 AND setup_completed=1',
        [$id, $version, gmdate('Y-m-d\TH:i:s\Z')]);
}
