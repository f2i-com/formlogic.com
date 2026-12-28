<?php
declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use PDO;

/** Synthetic rows placed only in freshly imported disposable guest databases. */
trait MediaFixture
{
    private const DAY='2026-03-20';
    private const STAMP='2026-03-20T01:02:03Z';

    private function row(string $app,string $table,string $id,array $input): void
    {
        $this->native->withDatabase($app,static function(PDO $db) use ($table,$id,$input) {
            $columns=array_column($db->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC),'name');
            $fields=['id'=>$id]+$input+['created_at'=>self::STAMP];
            if (in_array('updated_at',$columns,true)) $fields['updated_at']=self::STAMP;
            $db->prepare("INSERT INTO $table(".implode(',',array_keys($fields)).') VALUES('.
                implode(',',array_fill(0,count($fields),'?')).')')->execute(array_values($fields));
        },true);
    }

    private function seedGuests(string $id,string $s,string $d): void
    {
        $day=self::DAY;
        $stamp=self::STAMP;
        $name='Confidential';
        $checksum=hash('sha256','Reviewed synthetic content');
        $size=['width_mm'=>300,'height_mm'=>400];
        $src=fn(string $table,string $key,array $input)=>$this->row($s,$table,$key,$input);
        $dst=fn(string $table,string $key,array $input)=>$this->row($d,$table,$key,$input);
        if (in_array($id,['C214','C244','C419'],true)) {
            $dst('productions','dst',['production_code'=>'P01','title'=>$name,'opening_date'=>$day,'closing_date'=>$day,'status'=>'draft']);
        }
        if (in_array($id,['C253','C260','C261','C344','C418','C421'],true)) {
            $dst('clients','client',['client_code'=>'C01','company_name'=>$name]);
            $dst('jobs','dst',$size+['job_code'=>'J01','client_id'=>'client','title'=>$name,'quantity'=>777,'delivery_date'=>$day,'status'=>'draft']);
        }
        if ($id==='C257' || $id==='C424') {
            $dst('projects','dst',['project_code'=>'P01','title'=>$name,'client_name'=>$name,'start_date'=>$day,'delivery_due_date'=>$day]);
        }
        if ($id==='C255' || $id==='C428') {
            $dst('rooms','dst',['room_code'=>'R01','name'=>$name]);
        }
        if ($id==='C214') {
            $src('recitals','src',['recital_code'=>'R01','title'=>$name,'recital_date'=>$day,'start_time'=>'09:00','status'=>'programme_locked']);
            $src('works','work',['work_code'=>'W01','title'=>$name,'ensemble_type'=>'duet']);
            $src('performances','rel',['slot_code'=>'P01','recital_id'=>'src','work_id'=>'work','slot_order'=>1,'slot_type'=>'duet','duration_sec'=>600]);
        } elseif ($id==='C241') {
            $src('presenters','presenter',['presenter_code'=>'P01','display_name'=>$name]);
            $src('studios','studio',['studio_code'=>'S01','name'=>$name]);
            $time=['start_time'=>'09:00','end_time'=>'10:00','duration_mins'=>60];
            $src('shows','src',$time+['show_code'=>'S01','title'=>$name,'primary_presenter_id'=>'presenter','default_studio_id'=>'studio',
                'broadcast_day'=>'Friday']);
            $src('slots','rel',$time+['slot_code'=>'SL01','show_id'=>'src','studio_id'=>'studio','broadcast_date'=>$day,
                'series_owner_presenter_id'=>'presenter','effective_presenter_id'=>'presenter']);
            $dst('shows','dst',['show_code'=>'S01','title'=>$name]);
        } elseif ($id==='C243') {
            $src('events','event',['event_code'=>'E01','title'=>$name,'bump_in_date'=>$day,'event_date'=>$day,'bump_out_date'=>$day,'status'=>'allocated']);
            $src('applicants','applicant',['application_code'=>'A01','event_id'=>'event','stall_name'=>$name,'submitted_date'=>$day,'status'=>'approved']);
            $src('pitches','pitch',['pitch_code'=>'P01','event_id'=>'event','zone_code'=>'Z01','sequence_no'=>1,'power_amps'=>10]);
            $src('allocations','src',['allocation_code'=>'AL01','event_id'=>'event','applicant_id'=>'applicant','start_pitch_id'=>'pitch',
                'zone_code'=>'Z01','start_seq'=>1,'end_seq'=>1,'allocated_date'=>$day,'allocated_power_amps'=>10,
                'compliance_verified'=>1,'pitch_span'=>1,'bump_in_slot'=>'09:00']);
            $src('allocation_pitches','line',['allocation_id'=>'src','event_id'=>'event','pitch_id'=>'pitch','pitch_seq'=>1]);
            $dst('services','dst',['service_code'=>'POWER10','name'=>$name,'category'=>'power','supplier_name'=>$name,'sell_price_cents'=>500]);
        } elseif ($id==='C244' || $id==='C418') {
            $src('venues','venue',['venue_code'=>'V01','name'=>$name]);
            $src('artists','artist',['artist_code'=>'A01','stage_name'=>$name]);
            $src('shows','src',['show_code'=>'S01','title'=>$name,'venue_id'=>'venue','artist_id'=>'artist','show_date'=>$day,
                'doors_time'=>'08:00','set_time'=>'09:00']);
        } elseif ($id==='C247') {
            $src('acts','act',['act_code'=>'A01','name'=>$name]);
            $time=['act_id'=>'act','party_date'=>$day,'start_min'=>570,'end_min'=>690,'client_name'=>$name,'venue_suburb'=>$name];
            $src('enquiries','enquiry',$time+['enquiry_code'=>'E01','enquiry_date'=>$day,'status'=>'converted']);
            $src('bookings','src',$time+['booking_code'=>'B01','enquiry_id'=>'enquiry','setup_mins'=>30,'packdown_mins'=>30,
                'confirmed_at'=>$stamp,'status'=>'confirmed']);
            $src('props','prop',['prop_code'=>'P01','name'=>$name,'quantity_total'=>1]);
            $src('prop_allocations','rel',['booking_id'=>'src','prop_id'=>'prop','party_date'=>$day,'onsite_start_min'=>540,
                'onsite_end_min'=>720,'qty_reserved'=>1]);
            $dst('kits','1',['code'=>'P01','name'=>$name]);
        } elseif ($id==='C248' || $id==='C421') {
            $src('booths','booth',['booth_code'=>'B01','name'=>$name]);
            $src('layouts','layout',$size+['layout_code'=>'L01','name'=>$name]);
            $src('events','event',['event_code'=>'E01','booth_id'=>'booth','layout_id'=>'layout','event_name'=>$name,
                'client_name'=>$name,'venue_name'=>$name,'event_date'=>$day,'bump_in_time'=>'09:00','start_time'=>'10:00',
                'end_time'=>'12:00','packdown_time'=>'13:00','bump_in_min'=>540,'start_min'=>600,'end_min'=>720,
                'packdown_min'=>780,'backdrop_name'=>$name,'attendant_name'=>$name,'status'=>'confirmed']);
            if ($id==='C248') {
                $src('equipment','src',['item_code'=>'EQ01','event_id'=>'event','item_name'=>$name,'quantity'=>1,'unit_label'=>'each']);
                $dst('assets','1',['sku'=>'EQ01','name'=>$name,'quantity_unit'=>'each']);
            } else {
                $src('proofs','rel',['proof_code'=>'P01','event_id'=>'event','layout_id'=>'layout','revision_number'=>2,
                    'artwork_ref'=>'ART','heading_text'=>$name,'status'=>'approved']);
                $src('approvals','src',['approval_code'=>'A01','event_id'=>'event','proof_id'=>'rel','proof_revision'=>2,
                    'artwork_ref'=>'ART','decision'=>'approved','approver_name'=>$name,'decided_at'=>$stamp]);
                $this->seed($s,"UPDATE events SET status='ready',approved_proof_id='rel',approved_proof_revision=2,approved_artwork_ref='ART',approved_at=?",[$stamp]);
            }
        } elseif ($id==='C252') {
            $src('clients','client',['client_code'=>'C01','company_name'=>$name]);
            $src('jobs','job',$size+['job_code'=>'J01','client_id'=>'client','title'=>$name,'quantity'=>120,'delivery_date'=>$day,'status'=>'approved_for_print']);
            $refs=['job_id'=>'job','client_id'=>'client'];
            $src('proofs','proof',$refs+['proof_code'=>'P01','title'=>$name,'current_revision_no'=>2]);
            $refs['proof_id']='proof';
            $src('revisions','revision',$refs+$size+['revision_code'=>'R01','revision_no'=>2,'file_name'=>$name,'file_checksum'=>$checksum,'quantity'=>120]);
            $refs['revision_id']='revision';
            $src('decisions','decision',$refs+['decision_code'=>'D01','decision_type'=>'approved','revision_no'=>2,'revision_checksum'=>$checksum,
                'reviewer_name'=>$name,'reviewer_role'=>'client','decided_at'=>$stamp]);
            $this->seed($s,"UPDATE revisions SET status='approved',approved_at=?",[$stamp]);
            $this->seed($s,"UPDATE proofs SET status='approved',approved_revision_id='revision',approved_revision_no=2,approved_checksum=?",[$checksum]);
            $src('tickets','src',$refs+$size+['ticket_code'=>'T01','released_revision_no'=>2,'released_checksum'=>$checksum,'quantity'=>120,'delivery_date'=>$day]);
            $dst('products','dst',['sku'=>'P01','name'=>$name,'unit_label'=>'units']);
        } elseif ($id==='C253' || $id==='C424') {
            $src('packages','package',['package_code'=>'P01','name'=>$name]);
            $src('sessions','session',['session_code'=>'S01','package_id'=>'package','client_name'=>$name,'session_title'=>$name,'shoot_date'=>$day,'status'=>'editing']);
            // The app takes a selection only while its gallery is published, and locks the gallery after.
            $src('galleries','gallery',['gallery_code'=>'G01','session_id'=>'session','title'=>$name,'status'=>'published']);
            $src('previews','preview',['preview_code'=>'PR01','gallery_id'=>'gallery','original_filename'=>$name]);
            $src('selections',$id==='C253'?'src':'selection',['selection_code'=>'SL01','gallery_id'=>'gallery','preview_id'=>'preview',
                'selection_tier'=>'extra','approval_status'=>'approved','approved_at'=>$stamp]);
            $this->seed($s,"UPDATE galleries SET status='locked',locked_at=?",[$stamp]);
            if ($id==='C424') $src('edits','src',['edit_code'=>'E01','gallery_id'=>'gallery','selection_id'=>'selection',
                'preview_id'=>'preview','original_filename'=>$name,'status'=>'approved']);
        } elseif ($id==='C254') {
            $src('projects','project',['project_code'=>'P01','title'=>$name,'client_name'=>$name]);
            $src('cuts','cut',['cut_code'=>'C01','project_id'=>'project','cut_number'=>1,'duration_ms'=>20000,'title'=>$name,'status'=>'in_review']);
            $time=['project_id'=>'project','timecode_ms'=>1000,'timecode_smpte'=>'00:00:01:00'];
            $src('markers','rel',$time+['marker_code'=>'M01','cut_id'=>'cut','label'=>$name,'category'=>'audio','is_internal'=>0]);
            $src('tasks','src',$time+['task_code'=>'T01','source_cut_id'=>'cut','title'=>$name,'department'=>'sound','due_date'=>$day]);
            $dst('scripts','script',['script_code'=>'S01','title'=>$name,'client_name'=>$name,'voice_artist_name'=>$name,
                'session_date'=>$day,'status'=>'in_review']);
            $dst('lines','dst',['line_code'=>'L01','script_id'=>'script','line_number'=>18,'display_label'=>'18','script_text'=>$name,
                'status'=>'recorded']);
        } elseif ($id==='C255') {
            $src('shows','show',['show_code'=>'S01','title'=>$name]);
            $src('episodes','episode',['episode_code'=>'E01','show_id'=>'show','title'=>$name,'stage'=>'pre_production','record_date'=>$day]);
            $src('segments','src',['episode_id'=>'episode','title'=>$name,'duration_secs'=>360]);
        } elseif ($id==='C256' || $id==='C257') {
            $src('clients','client',['client_code'=>'C01','company_name'=>$name]);
            $src('briefs',$id==='C256'?'brief':'src',['brief_code'=>'B01','client_id'=>'client','title'=>$name,
                'start_date'=>$day,'due_date'=>$day,'status'=>$id==='C256'?'approved':'in_design']);
            if ($id==='C256') {
                $src('deliverables','src',['deliverable_code'=>'D01','brief_id'=>'brief','title'=>$name,'format_type'=>'Digital','status'=>'approved']);
                $dst('sites','dst',['site_code'=>'S01','client_name'=>$name,'project_title'=>$name,'content_due_date'=>$day,
                    'launch_date'=>$day,'status'=>'collecting']);
            }
        } elseif ($id==='C258') {
            $src('artists','artist',['artist_code'=>'A01','full_name'=>$name]);
            $src('works','rel',$size+['work_code'=>'W01','artist_id'=>'artist','title'=>$name,'consignment_start_date'=>$day]);
            $src('exhibitions','exhibit',['exhibition_code'=>'E01','title'=>$name,'opening_date'=>$day,'closing_date'=>$day]);
            $src('placements','src',['placement_code'=>'P01','exhibition_id'=>'exhibit','artist_id'=>'artist','work_id'=>'rel']);
            $dst('profiles','dst',['profile_code'=>'F01','name'=>$name]);
        } elseif ($id==='C260' || $id==='C429') {
            $src('books','book',['book_code'=>'B01','title'=>$name,'author_name'=>$name,'status'=>'delivered','delivered_at'=>$stamp]);
            $chapter=$id==='C429'?'src':'chapter';
            $delivery=$id==='C429'?'rel':'src';
            $src('chapters',$chapter,['book_id'=>'book','chapter_code'=>'C01','chapter_number'=>1,'title'=>$name,
                'status'=>'locked','current_version_no'=>2]);
            $src('deliveries',$delivery,['book_id'=>'book','chapter_id'=>$chapter,'delivery_code'=>'D01','version_no'=>2,
                'file_name'=>$name,'file_sha256'=>$checksum,'word_count'=>800,'supplied_date'=>$day]);
            $this->seed($s,"UPDATE chapters SET current_delivery_id=?",[$delivery]);
            $src('passes','pass',['book_id'=>'book','chapter_id'=>$chapter,'pass_code'=>'P01','pass_type'=>'proofread',
                'status'=>'approved','approved_at'=>$stamp,'reviewed_delivery_id'=>$delivery,'reviewed_version_no'=>2]);
            if ($id==='C429') $dst('languages','dst',['pair_code'=>'EN-FR','source_lang_code'=>'en','source_lang_name'=>'English',
                'target_lang_code'=>'fr','target_lang_name'=>'French']);
        } elseif ($id==='C261') {
            $src('advertisers','client',['advertiser_code'=>'C01','company_name'=>$name]);
            $src('positions','position',['position_code'=>'P01','name'=>$name,'slot_geometry'=>'full_page','trim_width_mm'=>300,'trim_height_mm'=>400]);
            $src('issues','issue',['issue_code'=>'I01','publication_name'=>$name,'issue_title'=>$name,'publish_date'=>$day,
                'booking_deadline'=>$day,'artwork_deadline'=>$day,'status'=>'open']);
            $src('orders','order',['order_code'=>'O01','issue_id'=>'issue','position_id'=>'position','advertiser_id'=>'client',
                'page_number'=>1,'slot_geometry'=>'full_page','campaign_name'=>$name,'artwork_due_date'=>$day,'status'=>'confirmed']);
            $src('artwork','src',$size+['artwork_code'=>'A01','order_id'=>'order','issue_id'=>'issue','advertiser_id'=>'client',
                'status'=>'submitted','submitted_at'=>$stamp,'revision_no'=>2]);
        } elseif ($id==='C262') {
            $src('projects','project',['project_code'=>'P01','title'=>$name,'artist_name'=>$name]);
            $src('tracks','track',['track_code'=>'T01','project_id'=>'project','title'=>$name]);
            $common=['track_id'=>'track','project_id'=>'project','deliverable_type'=>'radio_edit'];
            $src('mixes','rel',$common+['mix_code'=>'M01','version_no'=>2,'file_name'=>$name,'file_checksum'=>$checksum]);
            $src('approvals','approval',$common+['approval_code'=>'A01','mix_id'=>'rel','version_no'=>2,'mix_checksum'=>$checksum,
                'decision_type'=>'approved','reviewer_name'=>$name,'decided_at'=>$stamp]);
            $this->seed($s,"UPDATE mixes SET status='approved',approved_at=?",[$stamp]);
            $src('deliveries','src',['manifest_code'=>'D01','project_id'=>'project','title'=>$name,'delivery_date'=>$day,'exclude_raw_sessions'=>1]);
            $src('delivery_items','item',$common+['delivery_id'=>'src','mix_id'=>'rel','deliverable_label'=>'radio',
                'approved_version_no'=>2,'approved_checksum'=>$checksum,'file_name'=>$name]);
            $this->seed($s,"UPDATE deliveries SET status='dispatched',finalised_at=?,dispatched_at=?",[$stamp,$stamp]);
            $dst('shows','show',['show_code'=>'S01','title'=>$name]);
            $dst('episodes','dst',['episode_code'=>'E01','show_id'=>'show','title'=>$name,'stage'=>'editing']);
        } elseif ($id==='C344') {
            $src('orders','order',['order_number'=>'O01','customer_name'=>$name,'event_date'=>$day,'pickup_date'=>$day,'status'=>'design_approved']);
            $src('designs','src',['order_id'=>'order','design_code'=>'D01','latest_revision_number'=>2,'latest_revision_id'=>'rel']);
            $src('revisions','rel',['order_id'=>'order','design_id'=>'src','revision_number'=>2,'revision_summary'=>$name,'status'=>'approved']);
            $src('approvals','approval',['order_id'=>'order','design_id'=>'src','revision_id'=>'rel','revision_number'=>2,
                'decision'=>'approved','is_active'=>1]);
            $this->seed($s,"UPDATE orders SET active_design_id='src',approved_revision_id='rel',approved_revision_number=2");
        } elseif ($id==='C419') {
            $src('tracks','track',['track_code'=>'T01','name'=>$name]);
            $src('rooms','room',['room_code'=>'R01','name'=>$name]);
            $src('speakers','speaking',['speaker_code'=>'S01','full_name'=>$name]);
            $src('sessions','session',['session_code'=>'SE01','track_id'=>'track','room_id'=>'room','title'=>$name,
                'session_date'=>$day,'start_time'=>'09:00','end_time'=>'10:00','start_min'=>540,'end_min'=>600,'status'=>'published','published_at'=>$stamp]);
            $src('appearances','src',['appearance_code'=>'A01','session_id'=>'session','speaker_id'=>'speaking','confirmed'=>1,'status'=>'confirmed']);
        } elseif ($id==='C428') {
            $src('scripts','script',['script_code'=>'S01','title'=>$name,'client_name'=>$name,'voice_artist_name'=>$name,
                'session_date'=>$day,'status'=>'pickup_required']);
            $src('lines','line',['line_code'=>'L01','script_id'=>'script','line_number'=>18,'revision_no'=>2,'display_label'=>'18',
                'script_text'=>$name,'status'=>'pickup_required']);
            $src('pickups','src',['pickup_code'=>'P01','script_id'=>'script','line_id'=>'line','line_number'=>18,'new_text'=>$name,
                'line_revision_no'=>2,'due_date'=>$day]);
        }
    }
}
