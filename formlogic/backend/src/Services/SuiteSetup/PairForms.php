<?php
declare(strict_types=1);

namespace FormLogic\Services\SuiteSetup;

use App\Handoff\Rule;
use FormLogic\Services\Workspace\PolicyFailure;
use PDO;

/** Private, owner-only selectors. Never accept database identifiers, revisions or prices as typed evidence. */
final class PairForms
{
    private static function source(string $route): string
    {
        return match ($route) {
            'C026'=>"SELECT id,visit_ref||' · '||visit_date label, licence_number licenceNumber,visit_date workDate
                FROM visits WHERE status='finalised' AND is_demo=0",
            'C356'=>"SELECT w.id,o.order_code||' · '||w.log_date||' · '||w.operator_name label,b.operation_id operationId,
                w.order_id orderId,w.log_date workDate,w.minutes_spent approvedMinutes FROM work_logs w
                JOIN batches b ON b.id=w.batch_id JOIN orders o ON o.id=w.order_id WHERE o.is_demo=0",
            'C388'=>"SELECT t.id,t.entry_code||' · '||v.visit_date label,t.worker_id workerId,v.visit_date workDate,
                t.minutes approvedMinutes FROM time_entries t JOIN visits v ON v.id=t.visit_id WHERE t.status='recorded' AND v.is_demo=0",
            'C389'=>"SELECT id,time_code||' · '||work_date label,interpreter_id workerId,work_date workDate,
                actual_minutes approvedMinutes FROM times WHERE approval_status='approved' AND is_demo=0",
            'C402'=>"SELECT id,entry_code||' · '||work_date label,apprentice_id workerId,work_date workDate,
                duration_minutes approvedMinutes FROM entries WHERE status='approved' AND is_demo=0",
            'C218'=>"SELECT d.id,d.decision_code||' · '||e.entry_code label,e.apprentice_id sourcePerson,e.category_id sourceSubject
                FROM decisions d JOIN entries e ON e.signed_decision_id=d.id WHERE e.status='approved' AND e.is_demo=0",
            'C220'=>"SELECT id,certificate_number label,participant_id sourcePerson,course_id sourceSubject
                FROM certificates WHERE status='issued' AND is_demo=0",
            'C036'=>"SELECT id,visit_ref||' · '||completed_date label,visit_ref visit_code,completed_date work_date
                FROM visits WHERE status='completed' AND is_demo=0",
            'C127'=>"SELECT o.id,b.build_code||' · '||o.component_sku_snapshot label,a.id approval_ref,b.id build_ref,s.currency
                FROM options o JOIN builds b ON b.id=o.build_id JOIN approvals a ON a.build_id=b.id JOIN settings s ON s.id=1
                WHERE a.status='approved' AND b.status='parts_reserved' AND b.is_demo=0",
            'C168'=>"SELECT r.id,r.review_number||' · '||c.claim_number label,e.id event_ref,c.id claim_ref,
                c.contractor_ref,e.duration_minutes duration_min FROM reviews r JOIN shifts s ON s.id=r.shift_id
                JOIN events e ON e.start_at>=s.start_at AND e.end_at<=s.end_at
                JOIN standby_claims c ON c.shift_id=s.id AND c.asset_id=e.asset_id
                WHERE r.decision='approved' AND r.status='recorded' AND e.status='verified' AND r.is_demo=0",
            'C440'=>"SELECT r.id,r.receipt_code||' · '||r.delivery_date label,r.receipt_code,r.docket_ref,r.supplier_id supplier_ref,
                r.received_qty quantity,f.trade_unit_cost_cents unit_minor,f.trade_line_total_cents amount_minor,s.currency
                FROM receipts r JOIN orders o ON o.id=r.order_id JOIN options f ON f.id=o.option_id JOIN settings s ON s.id='studio_settings'
                WHERE r.status='recorded' AND r.is_demo=0",
            'C145'=>"SELECT m.id,h.herd_code||' · '||m.movement_date label,h.id herd_ref,o.owner_code keeper_code,
                p.id origin_ref,p.paddock_code,m.movement_date move_date FROM movements m JOIN herds h ON h.id=m.herd_id
                JOIN owners o ON o.id=h.owner_id JOIN paddocks p ON p.id=m.from_paddock_id WHERE h.status='departed' AND h.is_demo=0",
            'C165'=>"SELECT d.id,d.dispatch_code||' · '||s.sample_code label,d.dispatch_code,d.consignment_note manifest_ref,
                s.id sample_ref,s.sample_code,'UTC' time_basis FROM dispatches d JOIN samples s ON s.dispatch_id=d.id
                WHERE d.status='dispatched' AND d.is_demo=0",
            'C088'=>"SELECT r.id,l.key_code_snapshot||' · '||b.borrower_code label FROM returns r JOIN loans l ON l.id=r.loan_id
                JOIN borrowers b ON b.id=l.borrower_id WHERE l.status='returned' AND l.is_demo=0 AND r.is_void=0",
            'C285'=>"SELECT id,issue_code label FROM issues WHERE status='issued' AND is_demo=0",
            'C434'=>"SELECT id,accessory_code||' · '||serial_or_sku label FROM accessories WHERE status='missing' AND is_demo=0",
            'C444'=>"SELECT c.id,c.confirmation_code||' · '||c.desk_or_asset_ref label,t.version taskVersion
                FROM confirmations c JOIN tasks t ON t.id=c.task_id WHERE t.status='completed' AND t.is_demo=0",
            'C282'=>"SELECT id,action_code||' · '||title label FROM actions WHERE status='open' AND is_demo=0",
            'C442'=>"SELECT id,request_code||' · '||shift_date label,version requestVersion FROM requests WHERE status='open' AND is_demo=0",
            'C447'=>"SELECT m.id,p.period_code||' · '||m.minimum_code||' · '||m.start_date label
                FROM minimums m JOIN periods p ON p.id=m.period_id WHERE p.status='published' AND m.status='active' AND m.is_demo=0",
            default=>throw new \DomainException(),
        };
    }

    private static function target(string $route): string
    {
        return match ($route) {
            'C026','C356','C388','C389','C402'=>"SELECT t.id,s.staff_code||' · '||s.full_name||' · '||t.week_start_date label,
                s.id staffId,s.staff_code staffCode FROM timesheets t JOIN staff s ON s.id=t.staff_id
                WHERE t.status='draft' AND t.is_demo=0 AND s.is_demo=0",
            'C218','C220'=>"SELECT e.id,s.employee_code||' · '||k.skill_code||' · '||r.verification_ref label,
                s.id staffId,s.role_id roleId,e.skill_id skillId,r.id reviewId,r.version reviewVersion,r.review_date validFrom,
                r.valid_until_date validUntil,r.verification_ref verificationRef FROM evidence e JOIN staff s ON s.id=e.staff_id
                JOIN skills k ON k.id=e.skill_id JOIN reviews r ON r.evidence_id=e.id
                WHERE e.status='reviewed' AND r.outcome='competent' AND e.is_demo=0",
            'C036'=>"SELECT t.id,j.job_code||' · '||t.entry_code||' · '||t.work_date label,t.id entry_ref,t.entry_code,
                j.id job_ref,j.job_code FROM time_entries t JOIN jobs j ON j.id=t.job_id WHERE t.status='recorded' AND t.is_demo=0",
            'C127'=>"SELECT o.id,q.quote_code||' · '||v.version_code||' · '||o.option_code label,q.id quote_ref,
                v.id quote_version_ref,o.id quote_option_ref,v.version quote_revision FROM options o JOIN versions v ON v.id=o.version_id
                JOIN quotes q ON q.id=o.quote_id WHERE q.status='draft' AND o.is_demo=0",
            'C168'=>"SELECT d.id,c.contract_code||' · '||d.docket_code label,d.id docket_ref,c.id contract_ref,
                c.contract_code,d.rate_item_id rate_ref FROM dockets d JOIN contracts c ON c.id=d.contract_id
                WHERE c.status='active' AND d.is_demo=0",
            'C440'=>"SELECT l.id,j.job_code||' · '||l.invoice_ref||' · '||l.line_code label,j.id job_ref,j.job_code,l.id expense_ref,
                l.invoice_ref FROM cost_lines l JOIN jobs j ON j.id=l.job_id WHERE l.status='recorded' AND l.is_demo=0",
            'C145'=>"SELECT m.id,h.horse_code||' · '||m.move_code||' · '||t.stall_code label,m.id arrival_ref,h.id animal_ref,
                h.horse_code,m.from_stall_id origin_stall_ref,t.id destination_ref,t.stall_code FROM moves m
                JOIN horses h ON h.id=m.horse_id JOIN stalls t ON t.id=m.to_stall_id WHERE m.status='active' AND m.is_demo=0",
            'C165'=>"SELECT t.id,p.trip_code||' · '||c.container_code label,t.id transfer_ref,p.id trip_ref,
                c.id container_ref,c.container_code,c.seal_code,s.matrix_type matrix FROM transfers t JOIN trips p ON p.id=t.trip_id
                JOIN containers c ON c.trip_id=p.id JOIN samples s ON s.id=c.sample_id WHERE t.status='recorded' AND t.is_demo=0",
            'C088','C285','C434','C444'=>"SELECT ".($route==='C088'?'r.id,r.receipt_code receiptCode,r.version receiptVersion':'i.id').",
                w.worker_code||' · '||i.item_code||' · '||i.asset_tag label,w.worker_code workerCode,i.asset_tag assetTag,
                i.item_code obligationCode,i.version obligationVersion FROM items i JOIN workers w ON w.id=i.worker_id ".
                ($route==='C088'?"JOIN receipts r ON r.item_id=i.id AND r.status='recorded' ":"").
                "WHERE w.status='offboarding' AND i.is_demo=0",
            'C282'=>"SELECT t.id,s.starter_code||' · '||t.task_code||' · '||a.assignment_code label,
                s.starter_code starterCode,t.task_code taskCode,t.version taskVersion,a.assignment_code assignmentCode,
                a.version assignmentVersion FROM tasks t JOIN starters s ON s.id=t.starter_id JOIN assignments a ON a.task_id=t.id
                WHERE t.category='induction_buddy' AND t.status IN ('pending','in_progress') AND t.is_demo=0",
            'C442'=>"SELECT q.id,r.role_code||' · '||s.skill_code label,r.role_code roleCode,r.version roleVersion,
                s.skill_code skillCode,s.version skillVersion,q.version requirementVersion FROM requirements q
                JOIN roles r ON r.id=q.role_id JOIN skills s ON s.id=q.skill_id WHERE q.status='active' AND q.is_demo=0",
            'C447'=>"SELECT r.id,r.request_code||' · '||s.site_code||' · '||r.shift_date label,r.request_code requestCode,
                r.version requestVersion,s.site_code siteCode,r.open_vacancies shortageCount FROM requests r JOIN sites s ON s.id=r.site_id
                WHERE r.status='open' AND r.is_demo=0",
            default=>throw new \DomainException(),
        };
    }

    private static function select(PDO $db,string $sql,?string $id=null): array
    {
        if ($id===null) {
            $rows=$db->query("SELECT id,label FROM ($sql) GROUP BY id HAVING COUNT(*)=1 ORDER BY label,id LIMIT 500");
            return array_map(static fn($r)=>['id'=>(string)$r['id'],'label'=>(string)$r['label']],$rows->fetchAll(PDO::FETCH_ASSOC));
        }
        $q=$db->prepare("SELECT * FROM ($sql) WHERE id=? LIMIT 2");
        $q->execute([$id]);
        $r=$q->fetch(PDO::FETCH_ASSOC);
        PolicyFailure::check($r && (string)$r['id']===$id && !$q->fetch(),'stale_record',409);
        unset($r['id']);
        return $r;
    }

    public static function choices(string $id,PDO $db,bool $source): array
    {
        return self::select($db,$source?self::source($id):self::target($id));
    }

    public static function describe(string $id,PDO $a,PDO $b,string $source,string $target): array
    {
        $left=self::select($a,self::source($id),$source);
        $right=self::select($b,self::target($id),$target);
        $summary=['From '.$left['label'],'To '.$right['label']];
        unset($left['label'],$right['label']);
        $fixed=$left+$right;
        $fields=[];
        $maps=[];
        $add=static function(string $key,string $label,string $type='text',array $meta=[]) use (&$fields): void {
            $fields[]=compact('key','label','type')+$meta;
        };
        $offset=static fn()=>$add('utcOffsetMinutes','Local UTC offset in minutes','integer',
            ['min'=>-720,'max'=>840,'help'=>'Enter signed minutes at the time of the work or certificate, including daylight saving.']);
        $approval=static fn()=>$add('approved_at','Approval time in UTC','instant');
        if (Rule::group($id)==='Time') {
            foreach (['jobId'=>['Job','jobCode',"SELECT id,job_code label FROM jobs WHERE status='active' AND is_demo=0"],
                'costCodeId'=>['Labour code','costCode',"SELECT id,code label FROM codes WHERE category='labour' AND status='active' AND is_demo=0"]] as $key=>[$label,$column,$sql]) {
                $options=self::select($b,$sql);
                $maps[$key]=[$column,array_column($options,'label','id')];
                $add($key,$label,'select',compact('options'));
            }
            $summary[]='Work date '.$fixed['workDate'];
            if ($id==='C026') {
                $add('startedAt','Work started in UTC','instant');
                $add('finishedAt','Work finished in UTC','instant');
                $add('approvedMinutes','Approved minutes','integer',['min'=>1,'max'=>1440]);
            } else $summary[]=$fixed['approvedMinutes'].' approved minutes';
            if (in_array($id,['C026','C388'],true)) $offset();
            $add('timeApprovalRef','Time approval reference');
            $add('approverRef','Approver reference');
            $add('approvedAt','Approval time in UTC','instant');
            $add('confirmSignedWork','The approved minutes agree with the signed work record.','check');
            $add('confirmWorkerMapping','The worker matches the selected staff member and week.','check');
        } elseif (Rule::group($id)==='Learning') {
            $summary[]='Valid from '.$fixed['validFrom'].' to '.$fixed['validUntil'];
            if ($id==='C220') {
                $add('issuedAt','Certificate issued in UTC','instant');
                $offset();
                $add('confirmIssueInstant','I verified the exact issue time and offset.','check');
            }
            $add('confirmAssessment','I verified the assessment, person, skill and validity dates.','check');
        } elseif (Rule::group($id)==='Custody') {
            $add('confirmedWorker','I verified the worker across both records.','check');
            $add('confirmedCustody','I checked the asset and outstanding or returned quantity.','check');
            if ($id==='C444') $add('confirmedPhysicalAsset','The confirmation is for this physical asset.','check');
        } else switch ($id) {
            case 'C036':
                $add('timesheet_ref','Signed timesheet reference');
                $add('started_at','Start time in UTC','instant');
                $add('finished_at','Finish time in UTC','instant');
                $add('approved_minutes','Approved minutes','integer',['min'=>1,'max'=>1440]);
                $approval();
                $add('waiting_excluded','The approved duration excludes waiting time.','check');
                break;
            case 'C127':
                $q=$a->prepare('SELECT id option_ref,version,component_sku_snapshot sku,qty quantity,unit_price_snapshot_cents unit_minor
                    FROM options WHERE build_id=? ORDER BY id LIMIT 65');
                $q->execute([$fixed['build_ref']]);
                $fixed['approved_options']=$q->fetchAll(PDO::FETCH_ASSOC);
                foreach ($fixed['approved_options'] as $line)
                    $summary[]=$line['sku'].' × '.$line['quantity'].' at '.$line['unit_minor'].' '.$fixed['currency'].' minor units';
                $approval();
                break;
            case 'C168':
                $summary[]=$fixed['duration_min'].' minutes';
                $approval();
                $add('allocation_confirmed','I checked the claim, event, contract rate and docket allocation.','check');
                break;
            case 'C440':
                $summary[]=$fixed['quantity'].' units · '.$fixed['amount_minor'].' '.$fixed['currency'].' minor units';
                $add('invoice_line_ref','Supplier invoice line reference');
                $add('invoice_date','Invoice date','date');
                $add('reconciled_at','Reconciliation time in UTC','instant');
                $add('reconciled','I reconciled the receipt, invoice and expense.','check');
                break;
            case 'C145':
                $add('transfer_ref','Transfer record reference');
                $add('microchip','Microchip number from identity check');
                $add('verified_at','Verification time in UTC','instant');
                $add('identity_verified','The microchip and keeper match the departure record.','check');
                $add('arrival_only','This is the documented arrival only.','check');
                break;
            case 'C165':
                $add('seal_record_ref','Seal record reference');
                $add('sealed_at','Original seal applied in UTC','instant');
                $add('observed_at','Transfer observed in UTC','instant');
                $add('original_seal','The original seal is intact.','check');
                $add('manifest_verified','I matched the sample, container and dispatch manifest.','check');
                break;
            case 'C282':
                $add('confirmedRecipient','I matched the mentee with the starter.','check');
                $add('confirmedInduction','I checked the induction assignment and due date.','check');
                break;
            case 'C442':
                $add('publicationCode','Requirements publication reference');
                $add('publicationRevision','Published revision','integer',['min'=>1]);
                $add('publishedAt','Publication time in UTC','instant');
                $add('confirmedPublication','These requirements match the current publication.','check');
                $add('confirmedLookupOnly','Allow a read-only check for this request.','check');
                break;
            case 'C447':
                $summary[]=$fixed['shortageCount'].' open positions';
                $add('rosterRef','Published roster reference');
                $add('rosterRevision','Published revision','integer',['min'=>1]);
                $add('publishedAt','Publication time in UTC','instant');
                $add('roleCode','Roster role code');
                $add('zone','Time zone','text',['help'=>'Use a time zone such as Australia/Sydney.']);
                $add('startAt','Shift start in UTC','instant');
                $add('endAt','Shift end in UTC','instant');
                $q=$a->prepare("SELECT m.member_code FROM members m JOIN minimums n ON n.team_id=m.team_id
                    WHERE n.id=? AND m.status='active' AND m.is_demo=0 ORDER BY m.member_code");
                $q->execute([$source]);
                $options=array_map(static fn($c)=>['id'=>$c,'label'=>$c],$q->fetchAll(PDO::FETCH_COLUMN));
                $add('assignedMemberCodes','Members assigned on the published roster','list',['min'=>0,'options'=>$options]);
                foreach (['SingleRole'=>'This shift covers a single role.','Roster'=>'I verified the published roster.',
                    'Absences'=>'I checked absences.','NoDuplicate'=>'There is no duplicate request.'] as $k=>$label)
                    $add('confirmed'.$k,$label,'check');
                break;
        }
        return compact('fixed','fields','summary','maps');
    }

    public static function input(array $form,array $answers): array
    {
        $input=$form['fixed'];
        PolicyFailure::check(count($answers)===count($form['fields']),'invalid_input',422);
        foreach ($form['fields'] as $field) {
            $key=$field['key'];
            $v=$answers[$key]??null;
            PolicyFailure::check(match ($field['type']) {
                'check'=>$v===true,
                'integer'=>is_int($v) && $v>=($field['min']??1) && $v<=($field['max']??2147483647),
                'list'=>is_array($v) && array_is_list($v) && count(array_filter($v,'is_string'))===count($v)
                    && !array_diff($v,array_column($field['options'],'id')),
                'select'=>is_string($v) && isset($form['maps'][$key][1][$v]),
                default=>is_string($v) && $v!=='' && strlen($v)<=128,
            },'invalid_input',422);
            if (isset($form['maps'][$key])) {
                [$column,$codes]=$form['maps'][$key];
                $input[$column]=$codes[$v];
            }
            if ($field['type']==='list') sort($v,SORT_STRING);
            $input[$key]=$v;
        }
        return $input;
    }
}
