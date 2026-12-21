<?php
declare(strict_types=1);

namespace App\Handoff;

use PDO;

final class FinanceFixture
{
    public static function seed(string $route, PDO $a, PDO $b): array
    {
        $day = '2026-10-01';
        $now = $day . 'T16:30:00Z';
        $job = ['job_code'=>'JOB-1','start_date'=>$day];
        switch ($route) {
            case 'C036':
                Rows::fill($a, [
                    'visits'=>['status'=>'completed','visit_ref'=>'VIS-1','completed_date'=>$day,
                        'access_delay_minutes'=>20,'crew_lead'=>'Crew Lead'],
                    'sections'=>['section_status'=>'cleaned','cleaned_at'=>$day . 'T10:30:00Z'],
                ]);
                Rows::fill($b, [
                    'jobs'=>$job,
                    'time_entries'=>['entry_code'=>'ENTRY-1','work_date'=>$day,'worker_name'=>'Crew Lead',
                        'hours_worked'=>1.5,'hourly_rate_cents'=>4000,'labour_cost_cents'=>6000],
                ]);
                $input = ['timesheet_ref'=>'TS-01','visit_code'=>'VIS-1','job_ref'=>'1','job_code'=>'JOB-1',
                    'entry_ref'=>'1','entry_code'=>'ENTRY-1','work_date'=>$day,'started_at'=>$day . 'T09:00:00Z',
                    'finished_at'=>$day . 'T10:30:00Z','approved_at'=>$now,'approved_minutes'=>90,'waiting_excluded'=>true];
                $bad = [['approved_minutes'=>20],['approved_minutes'=>'90'],['visit_code'=>'VIS-2'],
                    ['waiting_excluded'=>false],['approved_at'=>$day . 'T08:00:00Z'],['timesheet_ref'=>'']];
                $source = "UPDATE sections SET section_status='access_delayed'";
                $wrong = [['entry_ref'=>'2'],['entry_code'=>'OTHER'],['job_ref'=>'2'],['job_code'=>'OTHER'],
                    ['started_at'=>$day . 'T09:30:00Z','approved_minutes'=>60]];
                $target = 'UPDATE time_entries SET hours_worked=2';
                break;

            case 'C127':
                $valid = gmdate('Y-m-d', time() + 86400 * 10);
                Rows::fill($a, [
                    'builds'=>['status'=>'parts_reserved','parts_subtotal_cents'=>35000,'labour_fee_cents'=>5000,
                        'subtotal_cents'=>40000,'gst_percent_snapshot'=>10,'gst_cents'=>4000,'total_inc_gst_cents'=>44000],
                    'components'=>['sku'=>'BIKE-01','category'=>'tyres','qty_on_hand'=>3,'qty_reserved'=>2,'retail_price_cents'=>17500],
                    'options'=>['component_sku_snapshot'=>'BIKE-01','category'=>'tyres','qty'=>2,
                        'unit_price_snapshot_cents'=>17500,'shortage_status'=>'reserved'],
                    'reservations'=>['qty'=>2,'reserved_at'=>$day . 'T08:00:00Z'],
                    'approvals'=>['approval_type'=>'initial_spec','quoted_total_cents'=>44000,'status'=>'approved',
                        'decided_at'=>$day . 'T10:00:00Z','decided_by'=>'Reviewer'],
                ]);
                Rows::fill($b, [
                    'quotes'=>['active_version_id'=>'1','valid_until'=>$valid],
                    'versions'=>['tax_rate_bps'=>1000,'issued_date'=>$day,'valid_until'=>$valid],
                    'options'=>['option_code'=>'BIKE-01','unit'=>'each','default_quantity'=>2,'max_quantity'=>2,
                        'taxable'=>1,'unit_price_cents'=>17500],
                ]);
                $line = ['option_ref'=>'1','version'=>1,'sku'=>'BIKE-01','quantity'=>2,'unit_minor'=>17500];
                $input = ['approval_ref'=>'1','build_ref'=>'1','quote_ref'=>'1','quote_version_ref'=>'1',
                    'quote_option_ref'=>'1','quote_revision'=>1,'currency'=>'AUD','approved_at'=>$now,'approved_options'=>[$line]];
                $bad = [['approved_options'=>[]],['approved_options'=>[$line,$line]],['currency'=>'USD'],
                    ['approved_options'=>[['version'=>2]+$line]],['approved_options'=>[['sku'=>'OTHER']+$line]],
                    ['approved_options'=>[['quantity'=>1,'unit_minor'=>35000]+$line]]];
                $source = 'UPDATE options SET version=version+1';
                $wrong = [['quote_ref'=>'2'],['quote_version_ref'=>'2'],['quote_option_ref'=>'2'],['quote_revision'=>2]];
                $target = 'UPDATE versions SET version=version+1';
                break;

            case 'C168':
                $start = $day . 'T09:00Z';
                $end = $day . 'T10:30Z';
                Rows::fill($a, [
                    'assets'=>['asset_code'=>'RIG-1','owner_contractor'=>'Example Mining'],
                    'reasons'=>['category'=>'standby','is_billable_standby'=>1],
                    'shifts'=>['shift_date'=>$day,'start_at'=>$day . 'T08:00Z','end_at'=>$day . 'T16:00Z',
                        'scheduled_minutes'=>480,'status'=>'reviewed'],
                    'events'=>['status'=>'verified','event_type'=>'standby','duration_minutes'=>90,
                        'start_at'=>$start,'end_at'=>$end,'verified_by'=>'Supervisor','verified_at'=>$day . 'T16:01:00Z'],
                    'event_reasons'=>['reason_start_at'=>$start,'reason_end_at'=>$end,'is_primary'=>1,'attributed_minutes'=>90],
                    'reviews'=>['decision'=>'approved','raw_event_minutes_snapshot'=>90,'elapsed_downtime_minutes_snapshot'=>90,
                        'reviewed_date'=>$day,'created_at'=>$day . 'T16:10:00Z'],
                    'standby_claims'=>['contractor_ref'=>'CTR-1','claim_date'=>$day,'status'=>'approved','rate_cents_per_hr'=>18000,
                        'billable_standby_minutes'=>90,'claim_amount_cents'=>27000,'updated_at'=>$day . 'T16:20:00Z'],
                ]);
                Rows::fill($b, [
                    'contracts'=>['contract_code'=>'CON-1','contractor_name'=>'Example Mining','start_date'=>$day,'end_date'=>'2027-10-01'],
                    'periods'=>['start_date'=>$day,'end_date'=>'2026-10-31','cutoff_date'=>'2026-10-31'],
                    'rate_items'=>['material_class'=>'dayworks','unit'=>'hr','unit_rate_cents'=>18000],
                    'dockets'=>['work_date'=>$day,'fleet_ref'=>'RIG-1','material_class'=>'dayworks','submitted_qty_tenths'=>15,'unit'=>'hr'],
                ]);
                $input = ['claim_ref'=>'1','event_ref'=>'1','contract_ref'=>'1','contract_code'=>'CON-1','docket_ref'=>'1',
                    'contractor_ref'=>'CTR-1','rate_ref'=>'1','duration_min'=>90,'approved_at'=>$now,'allocation_confirmed'=>true];
                $bad = [['duration_min'=>60],['event_ref'=>'other'],['claim_ref'=>'2'],['approved_at'=>$day . 'T16:19:00Z'],
                    ['contractor_ref'=>'other'],['contract_ref'=>''],['allocation_confirmed'=>false]];
                $source = "INSERT INTO events(id,event_number,asset_id,primary_reason_id,start_at,end_at,duration_minutes,created_at,updated_at)
                    VALUES ('2','OVERLAP','1','1','2026-10-01T09:30Z','2026-10-01T10:00Z',30,'t','t')";
                $target = "UPDATE periods SET status='closed'";
                $wrong = [['docket_ref'=>'2'],['contract_ref'=>'2'],['rate_ref'=>'2'],['contract_code'=>'OTHER']];
                break;

            case 'C440':
                Rows::fill($a, [
                    'rooms'=>['status'=>'in_procurement'],
                    'suppliers'=>['name'=>'Studio Furniture'],
                    'products'=>['status'=>'ordered','category'=>'furniture','unit_label'=>'each','required_qty'=>2,'accepted_option_id'=>'1'],
                    'options'=>['status'=>'approved','trade_unit_cost_cents'=>17500,'trade_line_total_cents'=>35000],
                    'approvals'=>['decision'=>'approved','approved_by'=>'Customer','actor_role'=>'owner','decided_at'=>$now],
                    'orders'=>['ordered_qty'=>2,'received_qty'=>0,'remaining_qty'=>2,'follow_up_required'=>1,
                        'trade_total_cents'=>35000,'status'=>'ordered','order_date'=>$day],
                    'receipts'=>['receipt_code'=>'REC-1','received_qty'=>2,'remaining_after_qty'=>0,'docket_ref'=>'DEL-1','delivery_date'=>$day],
                ]);
                // FL-228 accepts the delivery while the order is open, then updates its totals and room readiness.
                $a->exec("UPDATE orders SET received_qty=2,remaining_qty=0,status='fully_received',
                    follow_up_required=0,version=version+1 WHERE id='1' AND status='ordered'");
                $a->exec("UPDATE products SET status='fully_received',version=version+1 WHERE id='1'");
                $a->exec("UPDATE rooms SET status='ready_for_install',version=version+1 WHERE id='1'");
                Rows::fill($b, [
                    'jobs'=>$job,
                    'cost_lines'=>['invoice_ref'=>'BILL-1','supplier_name'=>'Studio Furniture','incurred_date'=>$day,
                        'actual_qty'=>2,'unit'=>'each','unit_cost_cents'=>17500,'total_cost_cents'=>35000],
                ]);
                $input = ['receipt_code'=>'REC-1','docket_ref'=>'DEL-1','supplier_ref'=>'1','invoice_ref'=>'BILL-1',
                    'invoice_line_ref'=>'ITEM-1','job_ref'=>'1','job_code'=>'JOB-1','expense_ref'=>'1','quantity'=>2,
                    'unit_minor'=>17500,'amount_minor'=>35000,'currency'=>'AUD','invoice_date'=>$day,
                    'reconciled_at'=>$now,'reconciled'=>true];
                $bad = [['invoice_line_ref'=>''],['quantity'=>1],['unit_minor'=>18000],['amount_minor'=>35001],
                    ['currency'=>'USD'],['supplier_ref'=>'other'],['docket_ref'=>'DEL-2'],['reconciled'=>false]];
                $source = "UPDATE receipts SET condition_status='partial_backorder'";
                $target = "UPDATE cost_lines SET invoice_ref='OTHER'";
                $wrong = [['invoice_ref'=>'BILL-2'],['job_ref'=>'2'],['job_code'=>'OTHER'],['expense_ref'=>'2'],
                    ['invoice_date'=>'2026-10-02','reconciled_at'=>'2026-10-02T17:00:00Z']];
                break;
            default:
                throw new \DomainException();
        }
        return [
            'key'=>'1','target'=>'1','input'=>$input,'invalid'=>array_map(static fn(array $v) => $v + $input, $bad),
            'invalidTarget'=>array_map(static fn(array $v) => $v + $input, $wrong),
            'staleSource'=>$source,'staleTarget'=>$target,
        ];
    }
}
