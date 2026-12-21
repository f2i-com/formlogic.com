<?php
declare(strict_types=1);

namespace FormLogic\Services\Workspace;

/** Only the host builds bindings, inside the same read snapshot as the projection. */
final class RequestBindings
{
    public function support(array $c,array $row): array
    {
        if (isset(PrivateSupportInbox::PLANS[$c['route']])) return PrivateSupportInbox::bind($c,$row);
        $c=$this->bind($c,$row);
        $local=RequestCatalogue::plan($c['route'])['local'];
        PolicyFailure::check(in_array($local,['room','release'],true),'missing_mapping',409);
        foreach ($c['alias_bindings'] as $key=>$b) {
            $c['alias_bindings'][$key]['subject']=$row[$key];
            $c['alias_bindings'][$key]['value']=substr($b['value'],0,40);
        }
        $first=$c['alias_bindings'][$c['permitted_fields'][0]]['value'];
        $c['local'][$local]['subject']=$local==='room'
            ? ($c['alias_bindings']['room_ref']['value']??$c['alias_bindings']['screen_ref']['value']) : $first;
        if ($local==='room') {
            $c['local']['code']=['subject'=>$first,'authority'=>$c['destination_install'],'revision'=>$c['grant_revision'],
                'value'=>'FL-'.strtoupper(substr($first,0,32))];
            $c['local_revisions']['code']=$c['grant_revision'];
        }
        return $c;
    }

    public function bind(array $c,array $row): array
    {
        $id=$c['route'];
        PolicyFailure::check(RequestCatalogue::supports($id));
        $scope=array_intersect_key($c,array_flip(['purpose','source_install','destination_install','source_business','source_site','expires_at']));
        foreach ($c['permitted_fields'] as $key) {
            $v=$row[$key]??null;
            if ($v===null || $v==='') continue;
            if (str_ends_with($key,'_ref')) {
                $subject=$key.':'.$v.($id==='C313' && $key==='revision_ref'?':'.$c['version']:'');
                $c['alias_bindings'][$key]=$scope+['active'=>true,'subject'=>$subject,
                    'value'=>hash_hmac('sha256',MiningContract::canonical([$scope,$c['grant_revision'],$subject]),MiningContract::epoch())];
            }
            // The precise code and projection must also match the owner's signed preview.
            if (($id==='C032' && $key==='fault_code') || ($id==='C313' && $key==='finish_code')) {
                PolicyFailure::check(is_string($v) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,31}$/D',$v)===1,'invalid_field',422);
                $c['codes'][$key]=$c['approved_codes'][$key]=[$v];
            }
            if ($id==='C063' && $key==='unit') {
                PolicyFailure::check(in_array($v,['crate','pallet','each','unit','bin','cage'],true),'unit_mismatch',409);
                $c['approved_unit']=$v;
            }
        }
        return $c;
    }
}
