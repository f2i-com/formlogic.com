<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

use PDO;

/** Scope independent decisions to a named, active member of the exact pair of apps.
 * Rejoining an app or changing role invalidates the original approval mandate.
 */
trait IndependentReview
{
    private function reviewerRows(string $left,string $right,string $owner,?string $id=null): array
    {
        $sql="SELECT u.id,u.name AS displayName,r.name AS roleName,
                     a.id AS leftMember,b.id AS rightMember,a.role_id AS leftRole,b.role_id AS rightRole
              FROM app_users a
              JOIN app_users b ON b.user_id=a.user_id
              JOIN app_roles l ON l.id=a.role_id AND l.app_id=a.app_id
              JOIN app_roles r ON r.id=b.role_id AND r.app_id=b.app_id
              JOIN users u ON u.id=a.user_id
              WHERE a.app_id=? AND b.app_id=? AND a.status='active' AND b.status='active' AND u.id<>?";
        $args=[$left,$right,$owner];
        if ($id!==null) {
            $sql.=' AND u.id=?';
            $args[]=$id;
        }
        return $this->sql($sql.' ORDER BY u.name,u.id'.($id!==null?$this->lock():''),
            $args)->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function reviewerLabel(array $row): string
    {
        $label=trim((string)preg_replace('/[\p{Cc}\p{Cf}]/u',' ',(string)$row['displayName']));
        return $label===''?'Member '.substr($row['id'],-8):mb_substr($label,0,100);
    }

    private function reviewers(string $source,string $actor,array $in): array
    {
        $recipe=self::input($in,'recipe');
        $contract=MiningContract::recipe($recipe);
        PolicyFailure::check(($contract['requiresReviewer']??false)===true);
        $dest=self::input($in,isset($in['destination'])?'destination':'instance');
        $a=$this->instance($source,$actor);
        $b=$this->instance($dest,$actor);
        PolicyFailure::check($source!==$dest && self::recipeFamily($recipe,$a)===$contract['source'] && self::matchesReceiver($recipe,$contract,$b)
            && $a['site']===$b['site'] && (!$a['business'] || !$b['business'] || $a['business']===$b['business']));
        if (isset($in['business'])) {
            $business=self::input($in,'business');
            PolicyFailure::check((bool)$this->one('SELECT id FROM workspace_businesses WHERE id=? AND owner_id=?',[$business,$actor]));
            foreach ([$a,$b] as $item) PolicyFailure::check(!$item['business'] || $item['business']===$business);
        }
        $list=[];
        foreach ($this->reviewerRows($source,$dest,$actor) as $row) {
            try {
                $this->permission($source,$dest,$row['id'],'review');
            } catch (PolicyFailure) {
                continue;
            }
            $list[]=['id'=>$row['id'],'displayName'=>self::reviewerLabel($row),'roleName'=>$row['roleName']];
        }
        return ['reviewers'=>$list];
    }

    private function reviewerBinding(array $p): array
    {
        $id=$p['reviewerId']??'';
        PolicyFailure::check(is_string($id) && $id!=='' && $id!==$p['actor'] && $p['delegate']==='',
            'independent_reviewer_required',403);
        $a=$p['source']['app'];
        $b=$p['destination']['app'];
        $rows=$this->reviewerRows($a,$b,$p['actor'],$id);
        PolicyFailure::check(count($rows)===1 && $rows[0]['id']===$id,'reviewer_unavailable',403);
        $this->permission($a,$b,$id,'review');
        return array_intersect_key($rows[0],array_flip(['leftMember','rightMember','leftRole','rightRole']));
    }

    private static function extraScopes(string $id): array
    {
        if (SupplementalInbox::supports($id)) {
            $scopes=SupplementalInbox::isPrivate($id)?['private']:[];
            if (SupplementalInbox::ledger($id)) $scopes[]='ledger';
            return $scopes;
        }
        if (ServiceInbox::supports($id)) return ServiceInbox::handoff($id)?['private','handoff']:['private'];
        if (MediaInbox::supports($id)) return [$id==='C252'?'ledger':'private'];
        if (SourcingInbox::supports($id)) return ['private','ledger'];
        if (ReleaseInbox::supports($id)) return array_values(array_diff(RouteCatalogue::entry($id)['policies'],['standard']));
        if (RosterInbox::supports($id)) return ['private','workforce'];
        if (FinanceInbox::supports($id)) {
            $policies=RouteCatalogue::entry($id)['policies'];
            PolicyFailure::check(in_array('finance',$policies,true) && !array_diff($policies,['finance','private','handoff','ledger']));
            return $policies;
        }
        if (AssetInbox::supports($id)) {
            $scopes=['private'];
            if (AssetInbox::ledger($id)) $scopes[]='ledger';
            if (AssetInbox::handoff($id)) $scopes[]='handoff';
            return $scopes;
        }
        return [];
    }

    private function checkDecisionRole(array $p,string $actor,string $operation): void
    {
        PolicyFailure::check(isset($p['suite'],$p['reviewerBinding'])
            && $p['reviewerBinding']===$this->reviewerBinding($p),'reviewer_changed',409);
        $allowed=match ($actor) {
            $p['actor']=>['read','propose'],
            $p['reviewerId']=>['read','review','accept','reject'],
            default=>[],
        };
        PolicyFailure::check($allowed && in_array($operation,array_merge($allowed,self::extraScopes($p['recipe'])),true));
    }
}
