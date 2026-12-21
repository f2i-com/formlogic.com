<?php

declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Database\MySQLConnection;
use FormLogic\Services\Workspace\{PolicyFailure, WorkspaceService};
use FormLogic\Support\Environment;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class WorkspaceController
{
    use JsonResponseTrait;

    public function __construct(private WorkspaceService $service, private MySQLConnection $mysql) {}

    public function handle(Request $request, Response $response, array $args): Response
    {
        $response=$response->withHeader('Cache-Control','private, no-store');
        if ($this->isDemoRequest($request)) return $this->jsonResponse($response,['enabled'=>false]);
        $data=$request->getMethod()==='GET' ? [] : $request->getParsedBody();
        if (!is_array($data)) return $this->jsonError($response,'Choose a workspace operation.',422,'invalid_input');
        try {
            return $this->jsonResponse($response,$this->service->run((string)$args['id'],(string)$request->getAttribute('userId'),$data));
        } catch (PolicyFailure $e) {
            return $this->jsonError($response,'This workspace operation is unavailable. Check the link and permissions.', $e->getCode(),$e->getMessage());
        } catch (\Throwable) {
            return $this->jsonError($response,'The connected app is unavailable. Retry after checking both installations.',409,'unavailable');
        }
    }

    public function count(Request $request, Response $response): Response
    {
        $data=$request->getParsedBody();
        if (Environment::get('PILOT_METRICS')!=='1' || $this->isDemoRequest($request)
            || $request->getHeaderLine('DNT')==='1' || $request->getHeaderLine('Sec-GPC')==='1') return $response->withStatus(204);
        if (!is_array($data) || array_keys($data)!==['event'] || !in_array($data['event'],[
            'industry','listing','sandbox_ready','sample','install_started','install_completed','connection_enabled','first_linked_task',
        ],true)) return $response->withStatus(422);
        $this->mysql->getConnection()->prepare('INSERT INTO pilot_daily_counts VALUES(?,?,1) ON DUPLICATE KEY UPDATE hits=hits+1')
            ->execute([gmdate('Y-m-d'),$data['event']]);
        return $this->jsonResponse($response,['ok'=>true]);
    }
}
