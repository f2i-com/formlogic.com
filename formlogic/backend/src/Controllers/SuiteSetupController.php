<?php
declare(strict_types=1);

namespace FormLogic\Controllers;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Database\MySQLConnection;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\SuiteSetup\OwnerSetup;
use FormLogic\Services\Suites\{SuiteFailure,SuiteFlags,SuiteStore};
use FormLogic\Services\Workspace\PolicyFailure;
use FormLogic\Support\Environment;
use Psr\Http\Message\{ResponseInterface as Response,ServerRequestInterface as Request};

final class SuiteSetupController
{
    use JsonResponseTrait;

    public function __construct(private MySQLConnection $mysql,private NativeAppService $native,private SuiteStore $store) {}

    public function handle(Request $request,Response $response,string $suite): Response
    {
        $response=$response->withHeader('Cache-Control','private, no-store')->withHeader('Referrer-Policy','no-referrer');
        try {
            $actor=(string)$request->getAttribute('userId');
            PolicyFailure::check($actor!=='' && !$this->isDemoRequest($request) && !NativeAppService::hasSandboxRootOverrides());
            $body=$request->getParsedBody();
            PolicyFailure::check(is_array($body) && is_string($body['operation']??null) && is_string($body['route']??null)
                && preg_match('/^[a-zA-Z0-9_-]{1,36}$/D',$suite)===1 && strlen(json_encode($body,JSON_THROW_ON_ERROR))<=49152,
                'invalid_input',422);
            $revoking=in_array($body['operation'],['revoke','history'],true);
            PolicyFailure::check($revoking || (SuiteFlags::install() && SuiteFlags::delivery()
                && Environment::get('SUITES_OWNER_SETUP')==='1'),'adapter_unavailable',409);
            $this->store->actor($actor,!$revoking);
            $service=new OwnerSetup($this->mysql,$this->native,(string)Environment::nonEmpty('SUITES_HANDOFF_KEY'));
            return $this->jsonResponse($response,$service->run($actor,$suite,$body));
        } catch (PolicyFailure|SuiteFailure $e) {
            $code=in_array($e->getCode(),[403,404,409,422],true)?$e->getCode():403;
            return $this->jsonError($response,'Check permissions, evidence and selected records.',$code,$e->getMessage());
        } catch (\DomainException) {
            return $this->jsonError($response,'Check the selected records and evidence.',409,'mapping_changed');
        } catch (\Throwable $e) {
            error_log('Suite setup unavailable ('.get_class($e).')');
            return $this->jsonError($response,'Setup unavailable.',503,'setup_unavailable');
        }
    }
}
