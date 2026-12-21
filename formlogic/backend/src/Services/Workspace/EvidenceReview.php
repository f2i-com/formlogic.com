<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use Closure;

/**
 * Source previews and durable, review-only decisions share the same projection.
 * resolve must lock and re-read host membership, policy, mapping and record on
 * the journal connection. No guest-supplied context or native action is allowed.
 */
trait EvidenceReview
{
    /** @return array{0:array,1:array,2:array} */
    abstract protected function evidence(string $id,string $op,array $c,array $fields): array;

    public function read(string $id,string $op,array $c,array $fields): array
    {
        [$contract,$source,$local]=$this->evidence($id,$op,$c,$fields);
        return RoutePolicy::project($contract,$op,$c,$fields,$source,$local)['source'];
    }

    /** The operation is authenticated independently from the evidence read grant. */
    public function decide(ReviewJournal $journal,string $id,string $op,Closure $resolve,?string $preview=null): array
    {
        PolicyFailure::check(in_array($op,['propose','review','accept','reject','export'],true),'operation_not_permitted');
        return $journal->run($id,$op,function(string $action) use ($resolve,$id): array {
            $c=$resolve($id,$action);
            $entry=RouteCatalogue::entry($id);
            $fields=$c['permitted_fields']??[];
            RoutePolicy::authorizeRead($entry,$action,$c,$fields);
            $who=$action==='propose'?'release_actor':'reviewer';
            PolicyFailure::check(($c[$who]??null)===$c['actor'] && ($c['release_confirmed']??null)===true);
            PolicyFailure::check(is_int($c['expires_at']??null) && $c['expires_at']>time(),'expired',409);
            [$contract,$source,$local]=$this->evidence($id,$action==='propose'?'propose':'review',$c,$fields);
            return [$contract,$c,static fn()=>[$source,$local]];
        },$preview);
    }
}
