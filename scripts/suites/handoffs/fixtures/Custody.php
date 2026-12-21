<?php
declare(strict_types=1);
namespace App\Handoff;

use PDO;

final class CustodyFixture
{
    public static function seed(string $route,PDO $a,PDO $b): array
    {
        $input=['workerCode'=>'EMP1','assetTag'=>'TAG1','obligationCode'=>'OB1','obligationVersion'=>2,
            'confirmedWorker'=>true,'confirmedCustody'=>true];
        $invalid=[['assetTag'=>'OTHER'],['confirmedCustody'=>false],['confirmedWorker'=>1],['workerCode'=>'EMP2'],['obligationVersion'=>'2']];
        $invalidTarget=[['obligationCode'=>'OTHER'],['obligationVersion'=>1]];
        $item=['item_code'=>'OB1','asset_tag'=>'TAG1','version'=>2,'quantity'=>1,'unit_label'=>'each'];
        $receipts=['receipt_code'=>'REC1','received_date'=>'2026-10-02','quantity_returned'=>1,'status'=>'recorded'];
        $target=['workers'=>['worker_code'=>'EMP1','status'=>'offboarding'],'departures'=>['status'=>'in_progress']];
        $staleTarget="UPDATE items SET asset_tag='unrelated'";
        if ($route==='C088') {
            $when='2026-10-01T18:30:00Z';
            $a->exec("INSERT OR IGNORE INTO settings(id,office_name,timezone,setup_completed,created_at,updated_at) VALUES ('1','Site A','Australia/Sydney',1,'test','test')");
            Rows::fill($a,[
                'borrowers'=>['borrower_type'=>'agent','borrower_code'=>'EMP1'],
                'keys'=>['key_code'=>'TAG1','key_count'=>1,'last_borrower_id'=>'1','last_returned_at'=>$when],
                'loans'=>['return_id'=>'1','status'=>'returned','key_code_snapshot'=>'TAG1','borrower_type_snapshot'=>'agent',
                    'checked_out_at'=>'2026-10-01T03:00:00Z','returned_at'=>$when],
                'returns'=>['returned_at'=>$when,'return_number'=>'RET1'],
            ]);
            $input+=['receiptCode'=>'REC1','receiptVersion'=>1];
            $invalid[]=['receiptVersion'=>0];
            $invalidTarget[]=['receiptCode'=>'OTHER'];
            $invalidTarget[]=['receiptVersion'=>2];
            $item+=['category'=>'Access Keys','status'=>'returned','returned_at'=>'2026-10-02'];
            $target['receipts']=$receipts;
            $staleSource="UPDATE returns SET is_void=1";
            $staleTarget="UPDATE receipts SET status='voided'";
        } elseif ($route==='C285') {
            Rows::fill($a,[
                'workers'=>['employee_code'=>'EMP1'],'variants'=>['sku_code'=>'TAG1','size_label'=>'M'],
                'issues'=>['qty'=>3,'returned_qty'=>1,'issued_at'=>'2026-09-20','status'=>'issued'],
                'returns'=>['qty'=>1,'return_type'=>'return_worn','status'=>'completed'],
            ]);
            $item['quantity']=3;
            $item['category']='Tools & PPE';
            $target['receipts']=$receipts;
            $staleSource="UPDATE returns SET qty=5";
            $staleTarget="UPDATE receipts SET quantity_returned=2";
        } elseif ($route==='C434') {
            Rows::fill($a,[
                'workers'=>['worker_code'=>'EMP1','status'=>'offboarding'],'devices'=>['status'=>'in_stock'],
                'handovers'=>['status'=>'returned','issued_date'=>'2026-09-20','return_date'=>'2026-10-02',
                    'returned_at'=>'2026-10-02T01:10:00Z','return_condition'=>'missing_accessories'],
                'accessories'=>['serial_or_sku'=>'TAG1','quantity'=>3,'returned_quantity'=>1,'status'=>'missing','unit_label'=>'each'],
            ]);
            $item['quantity']=3;
            $item['category']='Laptops & Devices';
            $target['receipts']=$receipts;
            $staleSource="UPDATE accessories SET returned_quantity=3,status='returned'";
            $staleTarget="UPDATE receipts SET worker_id='1',quantity_returned=4";
        } else {
            $when='2026-09-20T01:20:00Z';
            Rows::fill($a,[
                'starters'=>['starter_code'=>'EMP1','status'=>'started'],
                'tasks'=>['category'=>'hardware_equipment','department_queue'=>'it_access','status'=>'completed',
                    'version'=>3,'completed_at'=>$when],
                'assignments'=>['department_queue'=>'it_access','desk_or_asset_ref'=>'TAG1','status'=>'completed','assigned_at'=>$when],
                'confirmations'=>['action_type'=>'confirmed','desk_or_asset_ref'=>'TAG1','confirmed_at'=>$when],
            ]);
            $item['category']='Laptops & Devices';
            $input+=['confirmedPhysicalAsset'=>true,'taskVersion'=>3];
            $invalid[]=['taskVersion'=>2];
            $invalid[]=['confirmedPhysicalAsset'=>false];
            $staleSource="UPDATE tasks SET category='desk_workspace'";
        }
        Rows::fill($b,['items'=>$item]+$target);
        return ['key'=>'1','target'=>'1','input'=>$input,'invalid'=>array_map(fn($x)=>$x+$input,$invalid),
            'invalidTarget'=>array_map(fn($x)=>$x+$input,$invalidTarget),
            'staleSource'=>$staleSource,'staleTarget'=>$staleTarget];
    }
}
