<?php
declare(strict_types=1);
namespace FormLogic\Controllers;

use FormLogic\Controllers\Concerns\JsonResponseTrait;
use FormLogic\Services\Suites\{SuiteCatalogue,SuiteFailure};
use Psr\Http\Message\ResponseInterface as Response;

/** Resolves public metadata without instantiating any database or pack service. */
final class SuiteDiscoveryController
{
    use JsonResponseTrait;

    public function browse(Response $response, ?string $slug): Response
    {
        $response = $response->withHeader('Cache-Control','no-store');
        try {
            return $this->jsonResponse($response,SuiteCatalogue::browse($slug));
        } catch (SuiteFailure $failure) {
            if ($failure->getCode()===404) return $this->jsonError($response,'Suite unavailable.',404,'suite_not_found');
        } catch (\Throwable) {
            // Never include deployment paths or invalid release content in a public response.
        }
        return $this->jsonError($response,'Suite catalogue unavailable.',503,'catalogue_unavailable');
    }
}
