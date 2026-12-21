<?php
declare(strict_types=1);
namespace FormLogic\Controllers;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Database\MySQLConnection;
use FormLogic\Services\Handoffs\SuiteHandoff;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\{SuiteFailure,SuiteStore};
use FormLogic\Services\Workspace\PolicyFailure;
use FormLogic\Support\Environment;
use Psr\Http\Message\{ResponseInterface as Response,ServerRequestInterface as Request};

final class SuiteHandoffController
{
    use JsonResponseTrait;

    public function __construct(private MySQLConnection $mysql,private NativeAppService $native,private SuiteStore $store) {}

    public function handle(Request $request,Response $response): Response
    {
        $response=$response->withHeader('Cache-Control','private, no-store');
        try {
            $actor=(string)$request->getAttribute('userId');
            PolicyFailure::check($actor!=='' && !$this->isDemoRequest($request) && !NativeAppService::hasSandboxRootOverrides());
            $this->store->actor($actor,false);
            $body=$request->getParsedBody();
            PolicyFailure::check(is_array($body) && is_string($body['operation']??null));
            $op=$body['operation'];
            $owner=in_array($op,['preview','grant','send'],true);
            $keys=['operation','confirm','manual',$owner?'scope':'id'];
            $manual=$body['manual']??false;
            $token=$body['confirm']??'';
            PolicyFailure::check(!array_diff(array_keys($body),$keys) && is_bool($manual) && is_string($token)
                && ($owner?is_array($body['scope']??null):
                    (is_string($body['id']??null) && preg_match('/^[0-9a-f]{32}$/D',$body['id'])===1)),'invalid_input',422);
            $host=new SuiteHandoff($this->mysql,$this->native,(string)Environment::nonEmpty('SUITES_HANDOFF_KEY'));
            if ($op==='revoke') {
                PolicyFailure::check($manual);
                $host->revoke($actor,$body['id']);
                return $this->jsonResponse($response,['status'=>'revoked']);
            }
            $result=$owner?$host->run($actor,$op,$body['scope'],$token,$manual):
                $host->recipient($actor,$op,$body['id'],$token,$manual);
            return $this->jsonResponse($response,$result);
        } catch (PolicyFailure|SuiteFailure $e) {
            $code=in_array($e->getCode(),[403,404,409,422],true)?$e->getCode():403;
            return $this->jsonError($response,'Check the current release, permissions and records.',$code,$e->getMessage());
        } catch (\Throwable $e) {
            error_log('Suite handoff unavailable ('.get_class($e).')');
            return $this->jsonError($response,'Review unavailable.',503,'handoff_unavailable');
        }
    }
}
