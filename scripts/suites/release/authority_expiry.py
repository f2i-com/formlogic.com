"""Cap candidate workspace reviews by the owner setup deadline for guests without a native expiry."""
from pathlib import Path
import subprocess

from authorities.stage import change, check


CHECK = r"""    /**
     * These native guests record an assignment or award until it is withdrawn.
     * An owner setup request also limits the review to its destination and deadline.
     * A direct guest issue can have no setup row and retains the normal link gates.
     */
    private function checkOwnerRelease(array $policy): void
    {
        $route=$policy['recipe'];
        if (!in_array($route,['C075','C281'],true)) return;
        $source=$policy['source']['app'];
        $record=$policy['map']['source'];
        $rows=$this->sql("SELECT source_key,release_key,release_version,owner_id,destination_id,kind,state,expires_at
            FROM suite_setup_requests WHERE source_id=? AND route_id=?
            AND (release_key=? OR (state='preparing' AND release_key IS NULL))".$this->lock(),
            [$source,$route,$record['id']])->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        $key=$this->native->withDatabase($source,static function(PDO $db) use ($route,$source,$record) {
            $column=$route==='C075'?'load_id':'requirement_id';
            $q=$db->prepare("SELECT $column FROM suite_active_authorities WHERE app_id=? AND CAST(id AS TEXT)=? AND version=?");
            $q->execute([$source,$record['id'],$record['version']]);
            return $q->fetchColumn();
        },true);
        PolicyFailure::check(is_string($key) && $key!=='','outside_release',409);
        $matched=false;
        foreach ($rows as $row) {
            // A guest write may still be waiting for its journal acknowledgement.
            if ($row['release_key']===null && $row['source_key']!==$key) continue;
            PolicyFailure::check(!$matched && $row['release_key']===$record['id']
                && $row['kind']==='authority' && $row['state']==='granted' && $row['source_key']===$key
                && (int)$row['release_version']===(int)$record['version']
                && $row['owner_id']===$policy['actor'] && $row['destination_id']===$policy['destination']['app']
                && is_int($policy['expiresAt']) && $policy['expiresAt']<=(int)$row['expires_at']
                && (int)$row['expires_at']>time(),'outside_release',409);
            $matched=true;
        }
    }

"""


def host(api: Path) -> None:
    workspace = api / "src/Services/Workspace"
    check((workspace / "authority.json").is_file() and (api / "config/suite-candidate-guard.php").is_file()
          and not (api / ".env").exists(), "Expected an isolated authority candidate")
    service = workspace / "WorkspaceService.php"
    preview = "            $reviewFields=$this->requestProjection($policy,'propose',null,$receipt);"
    check_link = "        if ($link['recipe']==='C157') PolicyFailure::check($policy['request']===$this->reviewedRequest($policy,$actor),'request_changed',409);"
    declare = "    private function authorise(array $link,string $actor,string $operation): array"
    change(service, [
        (declare, CHECK + declare),
        (preview, "            $this->checkOwnerRelease($policy);\n" + preview),
        (check_link, "        $this->checkOwnerRelease($policy);\n" + check_link),
    ])
    subprocess.run(["php", "-l", service], check=True, stdout=subprocess.DEVNULL)
