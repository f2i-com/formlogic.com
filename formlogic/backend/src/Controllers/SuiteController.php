<?php
declare(strict_types=1);
namespace FormLogic\Controllers;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Services\NativeAppService;
use FormLogic\Services\Suites\{SuiteFailure,SuiteHome,SuiteJobs,SuitePlanner,SuiteRoutes,SuiteStore};
use FormLogic\Services\Workspace\PolicyFailure;
use Psr\Http\Message\{ResponseInterface as Response,ServerRequestInterface as Request};

final class SuiteController
{
    use JsonResponseTrait;

    public function __construct(private SuiteStore $store, private SuitePlanner $planner, private SuiteJobs $jobs,
        private SuiteHome $home, private SuiteRoutes $routes) {}

    /** Web navigation needs the installed app slug. A catalogue slug may identify a different copy. */
    private function businessHome(string $owner,string $id): array
    {
        $data=$this->home->show($owner,$id);
        $ids=array_column($data['apps'],'appId');
        if (!$ids) return $data;
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $launch=array_column($this->store->rows(
            "SELECT a.id,a.slug FROM apps a JOIN workspace_instances i ON i.app_id=a.id
             WHERE a.owner_id=? AND i.enrolled_by=a.owner_id AND a.status<>'archived'
               AND i.business_id=? AND i.site=? AND a.id IN ($marks)",
            [$owner,$data['businessId'],$data['siteId'],...$ids]),'slug','id');
        foreach ($data['apps'] as $index=>$app) {
            if (isset($launch[$app['appId']])) $data['apps'][$index]['launchSlug']=$launch[$app['appId']];
        }
        return $data;
    }

    public function handle(Request $request, Response $response, string $op, array $args): Response
    {
        $response = $response->withHeader('Cache-Control','private, no-store');
        try {
            $owner = (string)$request->getAttribute('userId');
            SuiteFailure::check(!$this->isDemoRequest($request) && !NativeAppService::hasSandboxRootOverrides() && $owner!=='',
                'workspace_required',403);
            $this->store->actor($owner,false);
            $input = $request->getParsedBody() ?? [];
            SuiteFailure::check(is_array($input),'invalid_input');
            $id = $args['id'] ?? '';
            if ($op==='install') {
                SuiteFailure::check(array_keys($input)===['digest'] && is_string($input['digest']), 'invalid_confirmation');
            }
            $data = match ($op) {
                'context' => $this->home->context($owner),
                'plan' => $this->planner->plan($owner,$input),
                'change-plan' => $this->planner->plan($owner,$input,$id),
                'install' => $this->jobs->enqueue($owner,$id,$input['digest'],$request->getHeaderLine('Idempotency-Key')),
                'status' => $this->jobs->status($owner,$id),
                'retry','cancel' => $this->jobs->change($owner,$id,$op),
                'home' => $this->businessHome($owner,$id),
                'review' => $this->store->exclusive($owner,fn()=>$this->routes->review($id,$owner,$input)),
                default => throw new SuiteFailure('not_found',404),
            };
            $status = match ($op) {'plan','change-plan'=>201,'install','retry','cancel'=>202,default=>200};
            return $this->jsonResponse($response,$data,$status);
        } catch (SuiteFailure|PolicyFailure $error) {
            $code = $error->getCode();
            return $this->jsonError($response,match ($code) {
                409=>'Refresh the plan and review the current installation before continuing.',
                410=>'This plan expired. Request a new plan.',
                403,404=>'This suite or operation is unavailable to your account.',
                503=>'The service is temporarily unavailable. Retry shortly.',
                default=>'Review the selected apps, site and permissions.',
            },$code,$error->getMessage());
        } catch (\Throwable $e) {
            error_log('Suite request failed in '.$op.' ('.get_class($e).')');
            return $this->jsonError($response,'Suite service unavailable. Please retry.',503,'suite_unavailable');
        }
    }
}
