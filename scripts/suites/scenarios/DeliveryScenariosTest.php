<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use FormLogic\Services\SuiteSetup\AuthorityForms;
use FormLogic\Services\Workspace\MiningContract;
use PDO;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/InstalledScenarioFixture.php';

final class DeliveryScenariosTest extends TestCase
{
    use InstalledScenarioFixture;

    private function patch(string $id, string $path, array $body): array
    {
        $who = ['appId'=>$id,'userId'=>$this->user,'roleId'=>'owner'];
        $result = $this->native->containerRequest($id,[
            'method'=>'PATCH','path'=>$path,'query'=>'','headers'=>(object)['content-type'=>'application/json',
                'if-match'=>(string)$body['version'],'idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR)),
        ],['formlogic'=>$who],1);
        $response = base64_decode($result['bodyBase64']);
        self::assertSame(200,$result['status'],$path.' '.substr($response,0,100));
        return json_decode($response,true,64,JSON_THROW_ON_ERROR);
    }

    public function testS20ChangedShowCallLeavesPublishedShiftIntact(): void
    {
        $_ENV['SUITES_ROSTER_REVIEW']='1';
        ['FL-194'=>$show,'FL-231'=>$roster] = $this->provision('S20');
        $reviewer = $this->assign($show,$roster);
        $day = gmdate('Y-m-d',time()+86400*14);
        $this->api($show,'/api/setup',['version'=>1,'company_name'=>'Studio','default_venue'=>'Auditorium',
            'default_production_title'=>'Premiere','departments_csv'=>'SM,LX','default_cue_prefix'=>'Q',
            'default_curtain_time'=>'19:30','default_call_duration_min'=>180,'duration_unit'=>'minutes',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','load_demo'=>false]);
        $production = $this->api($show,'/api/productions',['production_code'=>'PLAY','title'=>'Premiere',
            'venue_name'=>'Auditorium','stage_manager_name'=>'Stage manager','opening_date'=>$day,
            'closing_date'=>gmdate('Y-m-d',time()+86400*21),'cue_prefix'=>'Q'])['production']['id'];
        $scene = $this->api($show,'/api/scenes',['production_id'=>$production,'scene_code'=>'SC1','act_number'=>1,
            'scene_order'=>1,'title'=>'Opening','estimated_min'=>20])['scene']['id'];
        $this->api($show,'/api/cues',['production_id'=>$production,'scene_id'=>$scene,'department'=>'LX',
            'trigger_line'=>'House to half','action_description'=>'Fade','duration_sec'=>6]);
        $sheet = $this->api($show,"/api/productions/$production/issue-sheet",['performance_label'=>'Premiere',
            'performance_date'=>$day,'curtain_time'=>'19:30','change_summary'=>'Final','stage_manager_signoff'=>'Manager'])['edition']['id'];
        $call = $this->api($show,'/api/calls',['production_id'=>$production,'edition_id'=>$sheet,'department'=>'LX',
            'call_type'=>'performance','call_date'=>$day,'call_time'=>'18:00','duration_min'=>240,
            'crew_member_name'=>'Private crew','crew_role'=>'Lighting'])['call']['id'];
        $this->api($show,"/api/calls/$call/acknowledge",['ack_status'=>'acknowledged']);
        $setup = $this->api($roster,'/api/setup',['version'=>1,'org_name'=>'Studio','workplace_site'=>'Studio',
            'default_roles_csv'=>'Lighting','weekly_shift_pattern_csv'=>'Evening 18:00-22:00',
            'week_start_day'=>'monday','min_rest_hours'=>10,'max_weekly_hours'=>38,'duration_unit'=>'hrs',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','load_demo'=>false]);
        $role = $setup['roles_seeded'][0]['id'];
        $worker = $this->api($roster,'/api/employees',['employee_code'=>'LX-01','full_name'=>'Private crew',
            'primary_role_id'=>$role,'employment_type'=>'full_time','max_weekly_hours'=>38])['employee']['id'];
        $shift = $this->api($roster,'/api/shifts',['shift_code'=>'OPEN','role_id'=>$role,'assigned_employee_id'=>$worker,
            'shift_date'=>$day,'start_time'=>'18:00','end_time'=>'22:00','break_minutes'=>0,'site_location'=>'Studio',
            'shift_label'=>'Evening','publish'=>true])['shift'];
        self::assertSame('published',$shift['status']);
        $snapshot = fn()=>$this->api($roster,"/api/shifts/{$shift['id']}")['shift'];
        $before = $snapshot();
        self::assertSame($worker,$before['assigned_employee_id']);
        $original = $this->api($show,"/api/calls/$call")['call'];
        $this->patch($show,"/api/calls/$call",['version'=>$original['version'],'call_time'=>'17:30']);
        $this->api($show,"/api/calls/$call/acknowledge",['ack_status'=>'acknowledged','ack_note'=>'Updated call received']);
        $change = $this->review('C245',$show,$roster,['confirmedRoster'=>true,'confirmedPrivate'=>true,
            'reviewerId'=>$reviewer,'evidenceRef'=>'SHIFT-REV-2','target'=>$role]);
        $start = new \DateTimeImmutable("$day 17:30",new \DateTimeZone('Australia/Sydney'));
        self::assertSame($start->getTimestamp(),strtotime($change['start_at']['utc']));
        self::assertSame(4*3600,strtotime($change['end_at']['utc'])-$start->getTimestamp());
        self::assertStringNotContainsString('Private',json_encode($change));
        self::assertSame($before,$snapshot());
    }

    public function testS21PickupUsesExactRevisionAndRetainsEarlierApproval(): void
    {
        ['FL-203'=>$edit,'FL-207'=>$voice,'FL-210'=>$studio] = $this->provision('S21');
        $day = gmdate('Y-m-d');
        $due = gmdate('Y-m-d',time()+86400*7);
        $this->api($edit,'/api/setup',['version'=>1,'studio_name'=>'Studio','default_frame_rate'=>'25',
            'default_reviewer_roles_csv'=>'Director, Producer','timecode_display'=>'smpte','duration_unit'=>'min_sec',
            'resolution_preset'=>'3840x2160 (4K UHD)','default_codec'=>'ProRes 422 HQ','currency'=>'AUD','date_format'=>'DD/MM/YYYY']);
        $project = $this->api($edit,'/api/projects',['project_code'=>'EDIT-1','title'=>'Opening',
            'client_name'=>'Private','due_date'=>$due])['project']['id'];
        $cut = $this->api($edit,'/api/cuts',['cut_code'=>'CUT-01','project_id'=>$project,'title'=>'Opening',
            'editor_name'=>'Editor','frame_rate'=>'25','duration_ms'=>90000,'change_summary'=>'Narration'])['cut']['id'];
        $this->api($edit,'/api/markers',['marker_code'=>'MARK-01','cut_id'=>$cut,'timecode_ms'=>42480,
            'label'=>'Pickup','category'=>'audio','author_name'=>'Editor','author_role'=>'Producer']);
        $this->api($edit,'/api/tasks',['task_code'=>'EDIT-1','project_id'=>$project,'source_cut_id'=>$cut,'title'=>'Pickup',
            'department'=>'sound','assignee_name'=>'Engineer','priority'=>'high','estimated_minutes'=>45,
            'timecode_ms'=>42480,'due_date'=>$due]);
        $this->api($voice,'/api/setup',['version'=>1,'studio_name'=>'Studio','studio_city'=>'Sydney',
            'project_language'=>'en-AU','line_number_style'=>'prefixed_L','line_number_start'=>1,'line_number_step'=>1,
            'default_delivery_format'=>'WAV 48kHz/24-bit Mono','default_reading_wpm'=>145,'duration_unit'=>'sec',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY']);
        $script = $this->api($voice,'/api/scripts',['script_code'=>'SCRIPT-01','title'=>'Narration','client_name'=>'Private',
            'voice_artist_name'=>'Artist','project_language'=>'en-AU','line_number_style'=>'prefixed_L','session_date'=>$day,
            'delivery_due_date'=>$due,'initial_lines'=>[
                ['line_number'=>1,'character_role'=>'Narrator','script_text'=>'Keep this opening.'],
                ['line_number'=>2,'character_role'=>'Narrator','script_text'=>'Meet at six.'],
            ]])['script']['id'];
        $lines = fn()=>array_column($this->api($voice,'/api/lines')['lines'],null,'line_number');
        $original = $lines();
        self::assertCount(2,$original);
        $record = fn($id)=>$this->api($voice,'/api/takes',['line_id'=>$id,'duration_sec'=>6,'approve_now'=>true])['take'];
        $keep = $record($original[1]['id']);
        $line = $original[2]['id'];
        $old = $record($line);
        $approved = $this->api($voice,"/api/scripts/$script/approve-script",[]);
        self::assertSame('approved',$approved['script']['status']);
        $request = $this->review('C254',$edit,$voice,['scheduledFor'=>$due.'T09:00','target'=>$line]);
        self::assertEqualsCanonicalizing(['cut_ref','marker_ref','due_at'],array_keys($request));
        self::assertStringNotContainsString($line,json_encode($request));
        // line_ref belongs to the receiving app. Verify it in the approved mapping.
        $mapping = $this->db->prepare("SELECT policy_json FROM workspace_links
            WHERE recipe='C254' AND source_id=? AND destination_id=?");
        $mapping->execute([$edit,$voice]);
        self::assertSame($line,json_decode($mapping->fetchColumn(),true,64,JSON_THROW_ON_ERROR)['map']['destination']['id']);
        $rev = $this->api($voice,"/api/lines/$line/revise",['script_text'=>'Meet at seven.',
            'client_comment'=>'New meeting time','due_date'=>$due]);
        self::assertSame('pickup_required',$rev['script']['status']);
        self::assertSame($keep['id'],$lines()[1]['approved_take_id']);
        $replacement = $record($line);
        self::assertSame(2,$replacement['line_revision_no']);
        self::assertNotSame($old['id'],$replacement['id']);
        self::assertSame($replacement['id'],$lines()[2]['approved_take_id']);
        $updated = $this->api($voice,"/api/scripts/$script")['script'];
        self::assertSame('approved',$updated['status']);
        self::assertSame(0,$updated['open_pickups_count']);

        $this->api($studio,'/api/setup',['version'=>1,'studio_name'=>'Studio','chief_engineer_name'=>'Engineer',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','timecode_format'=>'mm:ss',
            'default_sample_rate_khz'=>48,'default_bit_depth'=>24]);
        $session = $this->api($studio,'/api/projects',['project_code'=>'FILM','title'=>'Narration',
            'artist_name'=>'Artist','target_release_date'=>$due])['item']['id'];
        $track = $this->api($studio,'/api/tracks',['track_code'=>'VO','project_id'=>$session,'title'=>'Narration',
            'duration_seconds'=>90])['item']['id'];
        $take = $this->api($studio,"/api/tracks/$track/takes",['take_code'=>$replacement['take_code'],
            'instrument_role'=>'Narration','timecode_ref'=>'00:42','file_ref'=>'Line2-Rev2.wav','is_comp_pick'=>true])['item']['id'];
        $facts = $this->lookup('C259',$voice,$studio,['reference'=>$replacement['id'],'target'=>$take]);
        self::assertArrayHasKey('revision_ref',$facts);
        self::assertArrayHasKey('take_ref',$facts);
        self::assertSame($keep['id'],$lines()[1]['approved_take_id']);
        self::assertSame($replacement['id'],$lines()[2]['approved_take_id']);
    }

    /** Retry an identical confirmed guest action over the same transport key. */
    private function retry(string $app, string $path, array $body, string $field): array
    {
        $who = ['appId'=>$app,'userId'=>$this->user,'roleId'=>'owner'];
        $request = ['method'=>'POST','path'=>$path,'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>base64_encode(json_encode($body,JSON_THROW_ON_ERROR))];
        $send = function () use ($app,$request,$who,$field) {
            $response = $this->native->containerRequest($app,$request,['formlogic'=>$who],1);
            $text = base64_decode($response['bodyBase64']);
            self::assertContains($response['status'],[200,201],$request['path'].' '.substr($text,0,100));
            return json_decode($text,true,64,JSON_THROW_ON_ERROR)[$field];
        };
        $first = $send();
        self::assertSame($first['id'],$send()['id']);
        return $first;
    }

    /** Real new triage issues are separate from billable support and renewals. */
    private function triage(string $siteApp, string $equipment, string $desk, string $client): void
    {
        $this->api($siteApp,'/api/setup',['version'=>1,'agency_name'=>'Studio','care_lead'=>'Engineer',
            'approval_threshold_mins'=>60,'approval_threshold_cents'=>15000,'default_hourly_rate_cents'=>16500,
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','effort_unit'=>'min','default_gst_bps'=>1000]);
        $site = $this->api($siteApp,'/api/sites',['site_code'=>'HQ','site_name'=>'Portal','client_name'=>'Private client',
            'site_url'=>'https://studio.example.test','cms_stack'=>'WordPress','monthly_allowance_mins'=>180,
            'approval_threshold_mins'=>60,'approval_threshold_cents'=>15000])['site']['id'];
        $request = $this->api($siteApp,'/api/requests',['site_id'=>$site,'title'=>'Private',
            'target_page_url'=>'https://studio.example.test/catalogue','change_summary'=>'Private summary','priority'=>'high'])['request'];
        self::assertSame('submitted',$request['status']);
        $room = $this->api($equipment,'/api/setup',['version'=>1,'org_name'=>'Studio','building_site'=>'Studio',
            'default_rooms_csv'=>'Boardroom','default_checklist_csv'=>'Presentation input','lead_check_minutes'=>30,
            'response_sla_minutes'=>15,'cable_length_unit'=>'m','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'load_demo'=>false])['rooms_seeded'][0]['id'];
        $device = $this->api($equipment,'/api/devices',['device_code'=>'AV-1','room_id'=>$room,'asset_tag'=>'ROOM1-HDMI',
            'device_name'=>'Switcher','category'=>'switcher_hdmi','equipment_model'=>'Private','manufacturer'=>'Manufacturer',
            'cable_run_cm'=>150,'serial_number'=>'Private'])['device']['id'];
        $this->api($equipment,"/api/devices/$device/set-status",['status'=>'faulty']);
        $fault = $this->api($equipment,'/api/faults',['room_id'=>$room,'device_id'=>$device,'severity'=>'high',
            'symptom_summary'=>'Private symptom'])['fault'];
        self::assertSame('open',$fault['status']);
        foreach (['C270'=>[$siteApp,$request['id'],'high'],'C271'=>[$equipment,$fault['id'],'normal']] as $id=>[$app,$ref,$priority]) {
            $spec = MiningContract::recipe($id);
            $scope = ['recipe'=>$id,'business'=>$this->business,'destination'=>$desk,'reference'=>$ref,
                'target'=>$client,'selection'=>array_intersect_key($spec,['fields'=>1,'targetFields'=>1]),
                'confirmedSite'=>true,'expiresAt'=>time()+900];
            $perform = fn($operation,$inputs)=>$this->routes->review($this->suite,$this->user,['decisions'=>[
                ['operation'=>$operation,'routeId'=>$id,'revision'=>1]+$inputs,
            ]])['results'][0];
            self::assertSame('ticket_subject_required',$perform('preview',$scope)['code']);
            $scope['ticketSubjectConfirmed']=true;
            $preview = $perform('preview',$scope);
            self::assertTrue($preview['success'],json_encode($preview));
            self::assertSame($spec['fields'],array_keys($preview['preview']['reviewFields']));
            $digest = $preview['preview']['digest'];
            $link = $perform('activate',$scope+['confirm'=>$digest,'enrol'=>true]);
            self::assertTrue($link['success'],json_encode($link));
            $q = ['link'=>$link['linkId'],'revision'=>$link['linkRevision']];
            $get = fn($from)=>$this->runAs($from,$this->user,'inspect',$q)['state'];
            $this->runAs($app,$this->user,'enable',$q+['confirm'=>$digest]);
            $this->denied('not_permitted',fn()=>$this->runAs($desk,$this->user,'propose',$q));
            self::assertSame('review',$this->runAs($app,$this->user,'propose',$q+['confirm'=>$get($app)['token']])['status']);
            $pending = $get($desk);
            self::assertStringNotContainsString('Private',json_encode($pending));
            $accept = $q+['confirm'=>$pending['token']];
            $this->denied('not_permitted',fn()=>$this->runAs($app,$this->user,'approve',$accept));
            self::assertSame('accepted',$this->runAs($desk,$this->user,'approve',$accept)['status']);
            $this->denied('stale_preview',fn()=>$this->runAs($desk,$this->user,'openTicket',$accept));
            $open = $q+['confirm'=>$get($desk)['token']];
            $receipt = $this->runAs($desk,$this->user,'openTicket',$open);
            self::assertSame('delivered',$receipt['status']);
            self::assertSame($receipt,$this->runAs($desk,$this->user,'openTicket',$open));
            $ticket = $this->api($desk,"/api/tickets/{$receipt['receipt']}")['ticket'];
            self::assertSame($pending['subject'],$ticket['subject']);
            self::assertSame($priority,$ticket['priority']);
            self::assertTrue((bool)$ticket['is_internal']);
            self::assertNull($ticket['period_id']);
            $this->runAs($app,$this->user,'revoke',$q);
            $this->denied('stale_revision',fn()=>$get($desk));
        }
    }

    public function testS22ApprovedSupportTimeAndSingleTicket(): void
    {
        $_ENV['SUITES_FINANCE_REVIEW']='1';
        ['FL-220'=>$inbox,'FL-218'=>$care,'FL-219'=>$av,'FL-212'=>$hosting,'FL-211'=>$desk,'FL-246'=>$renewals,'FL-250'=>$costs] = $this->provision('S22');
        $reviewer = $this->assign($desk,$costs);
        $day = gmdate('Y-m-d');
        $due = gmdate('Y-m-d',time()+86400*7);
        $last = gmdate('Y-m-t');
        $this->api($inbox,'/api/setup',['team_name'=>'Studio','default_queues_csv'=>'General,Technical Support',
            'require_peer_review'=>true,'high_priority_review_required'=>true,'default_sla_first_response_min'=>90,
            'default_sla_resolution_min'=>720,'default_send_channel'=>'email_client','duration_unit'=>'minutes',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','version'=>1]);
        $this->api($desk,'/api/setup',['provider_name'=>'Studio','default_increment_min'=>15,'default_rollover_cap_min'=>60,
            'default_sla_hours'=>4,'duration_unit'=>'hr_min','currency'=>'AUD','date_format'=>'DD/MM/YYYY','version'=>1]);
        $this->api($costs,'/api/setup',['business_name'=>'Studio','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'cost_categories'=>['Labour'],'labour_rates'=>[['role'=>'Support','rate_cents_per_hour'=>10000]],
            'default_labour_rate_cents'=>10000,'target_margin_pct'=>32,'setup_completed'=>true]);
        $this->api($renewals,'/api/setup',['version'=>1,'organisation_name'=>'Studio',
            'contract_types_csv'=>'IT Support Retainer','default_notice_period_days'=>7,'quote_lead_days'=>7,
            'quote_validity_days'=>7,'default_billing_cycle'=>'monthly','currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'account_lead_name'=>'Director','coordinator_email'=>'support@example.test','load_demo'=>false]);
        $account = $this->api($renewals,'/api/accounts',['account_code'=>'SUP-01','company_name'=>'Private client',
            'contact_name'=>'Contact','contact_email'=>'support@example.test'])['account']['id'];
        $contract = $this->api($renewals,'/api/agreements',['agreement_code'=>'SUP-01','account_id'=>$account,
            'contract_type'=>'IT Support Retainer','title'=>'Support','inclusions_summary'=>'Help desk and hosting',
            'start_date'=>gmdate('Y-m-01'),'end_date'=>$last,'notice_period_days'=>7,
            'billing_cycle'=>'monthly','agreed_fee_cents'=>36000])['agreement']['id'];
        $this->api($renewals,'/api/notices',['agreement_id'=>$contract,'notice_kind'=>'upcoming_expiry',
            'scheduled_date'=>gmdate('Y-m-d',strtotime($last.' UTC')-86400*7),'summary'=>'Upcoming renewal']);
        $this->api($hosting,'/api/setup',['version'=>1,'agency_name'=>'Studio','account_manager'=>'Support',
            'reminder_windows'=>[90,60,30,14,7],'default_term_months'=>12,'currency'=>'AUD','date_format'=>'DD/MM/YYYY',
            'storage_unit'=>'GB','default_gst_bps'=>1000]);
        $vendor = $this->api($hosting,'/api/providers',['provider_code'=>'P01','name'=>'Local provider',
            'provider_type'=>'combined','auto_renew_policy'=>'manual_only','default_lead_days'=>30])['provider']['id'];
        $local = $this->api($hosting,'/api/clients',['client_code'=>'CLIENT-1','company_name'=>'Private client',
            'primary_contact'=>'Contact','email'=>'client@example.test'])['client']['id'];
        $domain = $this->api($hosting,'/api/domains',['domain_code'=>'D01','client_id'=>$local,'provider_id'=>$vendor,
            'domain_name'=>'studio.example.test','registrant_owner'=>'client_owned','dns_provider'=>'Provider',
            'provider_renewal_date'=>$last,'renewal_term_months'=>12,'wholesale_cost_cents'=>1000,'client_price_cents'=>2000])['domain']['id'];
        $hostDate = gmdate('Y-m-d',time()+86400*60);
        $this->api($hosting,'/api/services',['service_code'=>'HOST-01','client_id'=>$local,'provider_id'=>$vendor,
            'domain_id'=>$domain,'service_name'=>'Business hosting','service_type'=>'managed_hosting','plan_tier'=>'Small',
            'region'=>'Sydney','storage_quota_gb'=>25,'owner_responsibility'=>'agency_managed',
            'provider_renewal_date'=>$hostDate,'billing_cycle_months'=>12,'wholesale_cost_cents'=>5000,'client_price_cents'=>10000]);
        $notices = fn()=>$this->native->withDatabase($renewals,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM notices')->fetchColumn(),true);
        $before = $notices();
        self::assertSame(1,$before);
        $this->api($inbox,'/api/threads',['thread_code'=>'IN-01','queue_name'=>'Technical Support',
            'subject'=>'Private mailbox','customer_name'=>'Private client','customer_email'=>'client@example.test',
            'priority'=>'normal','source_channel'=>'pasted_email','received_date'=>$day,'due_date'=>$due,
            'initial_message'=>'Private support request']);
        $client = $this->api($desk,'/api/clients',['client_code'=>'CLIENT-1','company_name'=>'Private client','primary_contact'=>'Local contact'])['client']['id'];
        $plan = $this->api($desk,'/api/plans',['plan_code'=>'PLN-1','name'=>'Monthly','included_minutes'=>120,
            'rollover_cap_minutes'=>60,'billing_increment_min'=>15,'sla_response_hours'=>4,'monthly_fee_cents'=>36000,
            'overage_rate_cents_per_hour'=>21000])['plan']['id'];
        $period = $this->api($desk,'/api/periods',['period_code'=>'PER-1','client_id'=>$client,'plan_id'=>$plan,
            'period_label'=>'Current','start_date'=>gmdate('Y-m-01'),'end_date'=>$last,'rollover_minutes'=>0])['period']['id'];
        $case = $this->review('C272',$inbox,$desk,['confirmedPrivate'=>true,'evidenceRef'=>'SUP-01']);
        self::assertSame('normal',$case['priority_code']);
        self::assertStringNotContainsString('Private',json_encode($case));
        $tickets = fn()=>$this->native->withDatabase($desk,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM tickets')->fetchColumn(),true);
        self::assertSame(0,$tickets());
        $ticket = $this->retry($desk,'/api/tickets',['ticket_code'=>'TKT-01','client_id'=>$client,'period_id'=>$period,
            'subject'=>'Mailbox sync','category'=>'cloud','priority'=>$case['priority_code'],'requester_name'=>'Private client',
            'assigned_tech'=>'Support','work_scope'=>'included'],'ticket');
        self::assertSame(1,$tickets());
        $entry = $this->retry($desk,'/api/entries',['entry_code'=>'ENT-1','period_id'=>$period,'ticket_id'=>$ticket['id'],
            'technician_name'=>'Support','work_date'=>$day,'work_type'=>'included','raw_minutes'=>60,
            'customer_description'=>'Verified mailbox sync'],'entry');
        self::assertSame('logged',$entry['status']);
        $approved = $this->api($desk,"/api/entries/{$entry['id']}/approve",['version'=>$entry['version']]);
        self::assertSame('approved',$approved['entry']['status']);
        $job = $this->api($costs,'/api/jobs',['job_code'=>'SUP-01','title'=>'Support','customer_name'=>'Private',
            'accepted_estimate_cents'=>50000,'invoice_status'=>'unpaid','profit_benchmark_tag'=>'IT'])['data']['id'];
        $minutes = $this->review('C263',$desk,$costs,['confirmedFinance'=>true,'confirmedPrivate'=>true,
            'reviewerId'=>$reviewer,'evidenceRef'=>'TIME-01','financePeriod'=>$last]);
        self::assertSame(60,$minutes['duration_min']);
        $time = fn()=>$this->native->withDatabase($costs,fn(PDO $db)=>(int)$db->query('SELECT COUNT(*) FROM time_entries')->fetchColumn(),true);
        self::assertSame(0,$time());
        $line = $this->retry($costs,'/api/time-entries',['job_id'=>$job,'entry_code'=>'TIME-01','worker_name'=>'Technician',
            'labour_role'=>'Support','work_date'=>$day,'hours_worked'=>intdiv($minutes['duration_min'],60)],'data');
        self::assertSame(10000,$line['labour_cost_cents']);
        self::assertSame(1,$time());
        self::assertSame(60,$this->api($desk,"/api/periods/$period")['period']['consumed_included_minutes']);
        $term = $this->review('C431',$desk,$renewals,['confirmedFinance'=>true,'confirmedPrivate'=>true,
            'reviewerId'=>$this->assign($desk,$renewals),'evidenceRef'=>'TERM-01','financePeriod'=>$last,
            'confirmedPeriodBoundary'=>true]);
        self::assertSame($last,$term['end_date']);
        $hostingDate = $this->lookup('C432',$hosting,$desk,[]);
        self::assertSame($hostDate,$hostingDate['renewal_date']);
        self::assertNotSame($term['end_date'],$hostingDate['renewal_date']);
        $decision = $this->api($hosting,'/api/decisions',['decision_code'=>'DOM-01','asset_type'=>'domain',
            'domain_id'=>$domain,'requested_term_months'=>12,'quoted_client_price_cents'=>2000])['decision']['id'];
        $accepted = $this->api($hosting,"/api/decisions/$decision/approve",['approval_notes'=>'Client approved one year']);
        self::assertSame('awaiting_provider',$accepted['decision']['execution_status']);
        self::assertSame($last,$accepted['asset_provider_renewal_date']);
        $newDate = gmdate('Y-m-t',strtotime('+1 year',strtotime(gmdate('Y-m-01').' UTC')));
        $renewed = $this->api($hosting,'/api/renewals',['renewal_code'=>'REN-01','decision_id'=>$decision,
            'new_renewal_date'=>$newDate,'renewal_term_months'=>12,'provider_receipt_ref'=>'RECEIPT-01',
            'renewed_at'=>$day,'wholesale_cost_cents'=>1000,'client_charge_cents'=>2000]);
        self::assertSame($newDate,$renewed['asset']['provider_renewal_date']);
        $annual = $this->api($renewals,'/api/agreements',['agreement_code'=>'DOM-01','account_id'=>$account,
            'contract_type'=>'IT Support Retainer','title'=>'Domains','inclusions_summary'=>'Domain renewal',
            'start_date'=>$day,'end_date'=>$newDate,'notice_period_days'=>7,
            'billing_cycle'=>'monthly','agreed_fee_cents'=>2000])['agreement']['id'];
        $renewal = $this->review('C264',$hosting,$renewals,['confirmedFinance'=>true,'confirmedPrivate'=>true,
            'reviewerId'=>$this->assign($hosting,$renewals),'evidenceRef'=>'RECEIPT-01','financePeriod'=>$last,
            'target'=>$annual]);
        self::assertSame($newDate,$renewal['renewal_date']);
        self::assertSame($before,$notices());
        $this->triage($care,$av,$desk,$client);
        self::assertSame(3,$tickets());
        self::assertSame(1,$time());
        self::assertSame($before,$notices());
    }

    /** A submitted requirement is not proof of an award or a signed contract. */
    private function award(string $bids, string $delivery, string $milestone, string $due): void
    {
        $reviewer = $this->assign($bids,$delivery);
        $this->api($bids,'/api/setup',['version'=>1,'practice_name'=>'Studio','practice_email'=>'desk@example.test',
            'default_sections_csv'=>'Design,Timeline','internal_review_lead_days'=>5,'draft_cutoff_lead_days'=>8,
            'size_unit'=>'kb','currency'=>'AUD','date_format'=>'DD/MM/YYYY','default_portal_channel'=>'Client portal',
            'load_demo'=>false]);
        $tender = $this->api($bids,'/api/tenders',['tender_code'=>'BID-01','title'=>'Service design',
            'issuing_authority'=>'Private client','bid_manager_name'=>'Director','owner_user_id'=>$this->user,
            'open_date'=>gmdate('Y-m-d',time()-86400*14),'internal_review_date'=>gmdate('Y-m-d',time()-86400*2),
            'submission_due_date'=>gmdate('Y-m-d',time()+86400),'submission_due_time'=>'17:00',
            'bid_price_cents'=>120000])['tender']['id'];
        $requirement = $this->api($bids,'/api/requirements',['tender_id'=>$tender,'clause_number'=>'1.1',
            'schedule_code'=>'SCH-01','section_name'=>'Design','submission_order'=>1,'title'=>'Design',
            'criteria_text'=>'Service blueprint','weighting_pct'=>100,'is_mandatory'=>true,
            'requires_attachment'=>false,'internal_due_date'=>gmdate('Y-m-d',time()-86400*3)])['requirement']['id'];
        $this->api($bids,'/api/responses',['requirement_id'=>$requirement,'compliance_position'=>'comply',
            'response_text'=>'Service blueprint with review criteria','compliance_evidence_ref'=>'DOC-01']);
        $approved = $this->api($bids,'/api/reviews',['requirement_id'=>$requirement,'decision'=>'approved',
            'review_note'=>'Meets the criteria']);
        self::assertSame('approved',$approved['requirement']['status']);
        $this->api($bids,"/api/tenders/$tender/mark-ready",[]);
        $this->api($bids,"/api/tenders/$tender/submission-packs",[]);
        $sent = $this->api($bids,"/api/tenders/$tender/submit",['submission_receipt_ref'=>'RECEIVED-01']);
        self::assertSame('submitted',$sent['tender']['status']);
        $authorities = fn()=>$this->native->withDatabase($bids,fn(PDO $db)=>
            (int)$db->query('SELECT COUNT(*) FROM suite_active_authorities')->fetchColumn(),true);
        self::assertSame(0,$authorities());
        $form = $this->native->withDatabase($bids,fn(PDO $db)=>AuthorityForms::describe('C281',$db,$requirement),true);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $body = AuthorityForms::body('C281',$form,['award_ref'=>'AWARD-01','awarded_at'=>$now,'signed_at'=>$now,
            'delivery_date'=>$due,'confirmed_award'=>true,'confirmed_signed'=>true,'confirmed_delivery'=>true],
            time()+172800,'CONTRACT-01');
        $guest = $this->api($bids,$form['path'],$body);
        self::assertNotEmpty(AuthorityForms::result('C281',$guest));
        self::assertSame(1,$authorities());
        $before = $this->api($delivery,"/api/milestones/$milestone")['milestone'];
        self::assertSame('planned',$before['status']);
        $facts = $this->review('C281',$bids,$delivery,['confirmedRelease'=>true,'reviewerId'=>$reviewer,
            'evidenceRef'=>'CONTRACT-01','target'=>$milestone]);
        self::assertSame($due,$facts['due_date']);
        self::assertStringNotContainsString('Private',json_encode($facts));
        self::assertSame($before,$this->api($delivery,"/api/milestones/$milestone")['milestone']);
    }

    public function testS23PortalSignoffRequiresInternalReview(): void
    {
        $_ENV['SUITES_OWNER_SETUP']='1';
        $_ENV['SUITES_RELEASE_REVIEW']='1';
        ['FL-229'=>$bids,'FL-241'=>$portal,'FL-224'=>$delivery] = $this->provision('S23');
        $clientUser = $this->assign($portal,$delivery,false);
        $today = gmdate('Y-m-d');
        $due = gmdate('Y-m-d',time()+86400*7);
        $this->api($delivery,'/api/setup',['version'=>1,'practice_name'=>'Studio',
            'default_milestone_template_csv'=>'Design review','default_approvers_csv'=>'Sponsor',
            'default_criteria_template_csv'=>'Review criteria','default_review_window_days'=>5,
            'default_extension_notice_days'=>3,'effort_unit'=>'days','currency'=>'AUD',
            'date_format'=>'DD/MM/YYYY','load_demo'=>false]);
        $project = $this->api($delivery,'/api/projects',['project_code'=>'PRJ-01','title'=>'Design',
            'client_org'=>'Private company','client_contact_name'=>'Sponsor','client_contact_email'=>'sponsor@example.test',
            'lead_consultant'=>'Delivery','scope_baseline_summary'=>'Design a service','start_date'=>$today,
            'baseline_due_date'=>$due,'effort_unit'=>'days','baseline_effort_tenths'=>20,'budget_cents'=>120000,
            'owner_user_id'=>$clientUser,'scaffold_milestones'=>false])['project']['id'];
        $milestone = $this->api($delivery,'/api/milestones',['project_id'=>$project,'milestone_code'=>'MS-01',
            'sequence_no'=>1,'title'=>'Design','deliverable_summary'=>'Service blueprint','approver_name'=>'Sponsor',
            'baseline_due_date'=>$due,'baseline_effort_tenths'=>20,'fee_cents'=>120000,
            'criteria_items'=>[['title'=>'Internal review','verification_method'=>'document_review','is_required'=>true]]])['milestone']['id'];
        $this->award($bids,$delivery,$milestone,$due);
        $submitted = $this->api($delivery,'/api/submissions',['milestone_id'=>$milestone,
            'deliverable_title'=>'Design v1','deliverable_url'=>'https://example.test/design.pdf',
            'summary'=>'Blueprint','checksum_ref'=>'V1']);
        self::assertSame('submitted',$submitted['milestone']['status']);
        $this->patch($portal,'/api/settings',['version'=>1,'business_name'=>'Studio','brand_accent'=>'#145271',
            'currency'=>'AUD','date_format'=>'DD/MM/YYYY','effort_unit'=>'hours','default_response_days'=>5,
            'default_request_types'=>['Client Approval'],'setup_completed'=>true]);
        $client = $this->api($portal,'/api/clients',['client_code'=>'CO-1','company_name'=>'Private company',
            'workspace_slug'=>'company','primary_contact_name'=>'Sponsor','primary_contact_email'=>'sponsor@example.test',
            'owner_user_id'=>$clientUser])['data']['id'];
        $shared = $this->api($portal,'/api/projects',['client_id'=>$client,'project_code'=>'PRJ-01',
            'title'=>'Design','summary'=>'Blueprint','next_action_side'=>'client',
            'next_action_summary'=>'Review','next_action_due_date'=>$due])['data']['id'];
        $doc = $this->api($portal,'/api/documents',['client_id'=>$client,'project_id'=>$shared,'document_code'=>'DOC-1',
            'title'=>'Design v1','category'=>'deliverable','file_name'=>'design.pdf','mime_type'=>'application/pdf',
            'file_size_bytes'=>15,'content_body'=>'Private drawing','visibility'=>'shared'])['data']['id'];
        $approval = $this->api($portal,'/api/approvals',['client_id'=>$client,'project_id'=>$shared,'document_id'=>$doc,
            'approval_code'=>'REF-01','title'=>'Sign off design','summary'=>'Confirm ready for review',
            'due_date'=>$due,'is_mandatory'=>true])['data'];
        $getRole = $this->db->prepare('SELECT role_id FROM app_users WHERE app_id=? AND user_id=?');
        $getRole->execute([$portal,$clientUser]);
        $who = ['appId'=>$portal,'userId'=>$clientUser,'roleId'=>$getRole->fetchColumn()];
        $result = $this->native->containerRequest($portal,[
            'method'=>'POST','path'=>"/api/approvals/{$approval['id']}/decide",'query'=>'',
            'headers'=>(object)['content-type'=>'application/json','idempotency-key'=>bin2hex(random_bytes(12))],
            'bodyBase64'=>base64_encode(json_encode(['version'=>$approval['version'],'decision'=>'approved',
                'decision_note'=>'Accept design','signoff_reference'=>'SIGN-01'],JSON_THROW_ON_ERROR)),
        ],['formlogic'=>$who],1);
        $text = base64_decode($result['bodyBase64']);
        self::assertSame(200,$result['status'],substr($text,0,100));
        self::assertSame('approved',json_decode($text,true,64,JSON_THROW_ON_ERROR)['data']['status']);
        $facts = $this->review('C293',$portal,$delivery,['confirmedPrivate'=>true,'evidenceRef'=>'SIGN-01']);
        self::assertArrayHasKey('revision_ref',$facts);
        self::assertStringNotContainsString('Private',json_encode($facts));
        $this->native->withDatabase($delivery,function (PDO $db) use ($milestone) {
            self::assertSame(0,(int)$db->query('SELECT COUNT(*) FROM decisions')->fetchColumn());
            $get = $db->prepare('SELECT status,fee_cents,payment_status,accepted_at FROM milestones WHERE id=?');
            $get->execute([$milestone]);
            self::assertSame(['submitted',120000,'unpaid',null],$get->fetch(PDO::FETCH_NUM));
        },true);
    }
}
