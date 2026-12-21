<?php
declare(strict_types=1);
namespace FormLogic\Services\Workspace;

use PDO;

/** Owner picker. Return only the local calendar time and an opaque resource fingerprint. */
final class VacancyChoices
{
    private static function source(string $id): string
    {
        return match ($id) {
            'C183'=>"SELECT id,version,groom_station_id subject,booking_date day,bath_start_time start,
                groom_end_min-bath_start_min minutes,bath_station_id bath FROM appointments WHERE status='cancelled' AND is_demo=0",
            'C192'=>"SELECT id,version,service_type subject,slot_date day,start_time start,duration_minutes minutes
                FROM slots WHERE status='open' AND is_demo=0",
            'C205'=>"SELECT id,version,artist_id subject,session_date day,printf('%02d:%02d',start_min/60,start_min%60) start,
                duration_min minutes FROM sessions WHERE status='cancelled' AND is_demo=0",
            'C206'=>"SELECT id,version,id subject,fitting_date day,fitting_time start FROM fittings
                WHERE status='voided' AND voided_at<>'' AND is_demo=0",
            'C225'=>"SELECT b.id,b.version,g.id record,g.version recordVersion,g.level_id subject,b.lesson_date day,
                g.start_time start,g.duration_min minutes FROM bookings b JOIN classes g ON g.id=b.class_id
                WHERE b.status='cancelled' AND g.status='active' AND b.is_demo=0 AND g.is_demo=0",
            'C307'=>"SELECT id,version,id subject,fitting_date day,start_time start,end_time finish
                FROM fittings WHERE status='cancelled' AND is_demo=0",
            'C350'=>"SELECT id,version,id subject,fitting_date day,fitting_time start FROM fittings WHERE status='cancelled' AND is_demo=0",
            'C384'=>"SELECT s.id,s.version,g.id subject,g.version cohortVersion,s.session_date day,g.start_time start
                FROM sessions s JOIN cohorts g ON g.id=s.cohort_id
                WHERE s.status='scheduled' AND g.status='active' AND s.is_demo=0 AND g.is_demo=0 AND EXISTS
                (SELECT 1 FROM enrolments e WHERE e.cohort_id=g.id AND e.status='withdrawn' AND e.is_demo=0)",
            'C391'=>"SELECT b.id,b.version,s.id record,s.version recordVersion,b.room_id subject,b.booking_date day,
                printf('%02d:%02d',b.start_min/60,b.start_min%60) start,b.end_min-b.start_min minutes
                FROM bookings b JOIN series s ON s.id=b.series_id AND s.room_id=b.room_id
                WHERE b.status='released' AND b.released_at<>'' AND s.status='active' AND b.is_demo=0 AND s.is_demo=0",
            'C392'=>"SELECT id,version,chair_id subject,barber_id barber,service_date day,start_time start,
                duration_minutes minutes FROM appointments WHERE status='cancelled' AND is_demo=0",
            'C399'=>"SELECT id,version,vehicle_id subject,lesson_date day,start_time start,planned_minutes minutes
                FROM lessons WHERE status='cancelled' AND is_demo=0",
            'C407'=>"SELECT b.id,b.version,t.id record,t.version recordVersion,g.level_id subject,g.version classVersion,
                b.lesson_date day,g.start_time start,g.duration_min minutes FROM bookings b
                JOIN transfers t ON t.id=b.transfer_id AND t.learner_id=b.learner_id AND t.status='completed'
                JOIN classes g ON g.id=t.from_class_id AND g.id=b.transferred_from_class_id AND g.level_id=t.from_level_id
                WHERE b.status='booked' AND b.class_id=t.to_class_id AND b.lesson_date>=t.effective_date AND g.status='active'
                AND b.is_demo=0 AND t.is_demo=0 AND g.is_demo=0",
            'C412'=>"SELECT id,version,id subject,pickup_date day,substr(pickup_window,1,5) start,substr(pickup_window,-5) finish
                FROM appointments WHERE status='cancelled' AND cancelled_at<>'' AND is_demo=0",
            default=>throw new PolicyFailure('unknown_contract',422),
        };
    }

    private static function selection(string $id,array $raw): array
    {
        $start=$raw['start'];
        $day=$raw['day'];
        PolicyFailure::check(is_string($day) && preg_match('/^\d{4}-\d\d-\d\d$/D',$day)
            && is_string($start) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$start),'invalid_window',409);
        $minutes=$raw['minutes']??null;
        if (isset($raw['finish'])) {
            $finish=$raw['finish'];
            PolicyFailure::check(is_string($finish) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D',$finish)===1,'invalid_window',409);
            $at=static fn(string $clock)=>60*(int)substr($clock,0,2)+(int)substr($clock,-2);
            $minutes=$at($finish)-$at($start);
        }
        $binding=hash_hmac('sha256',MiningContract::canonical([$id,$raw]),MiningContract::epoch());
        $code=$day.' '.$start.($minutes===null?'':' / '.$minutes.' min').' / '.substr($binding,0,8);
        return ['id'=>$raw['id'],'version'=>$raw['version']]+compact('day','start','minutes','binding','code');
    }

    public static function rows(PDO $db,string $id,bool $source,string $key,bool $exact=false,?array $from=null): array
    {
        PolicyFailure::check(VacancyInbox::supports($id) && ($source || $from!==null),'missing_mapping',409);
        $args=[];
        if ($source) {
            $sql=self::source($id);
        } else {
            $sql="SELECT id,version,service_code code,duration_minutes minutes FROM services
                WHERE status='active' AND is_demo=0 AND duration_minutes BETWEEN 10 AND 480";
            if ($from['minutes']!==null) {
                $sql.=' AND duration_minutes=?';
                $args[]=$from['minutes'];
            }
        }
        $q=$db->prepare("SELECT * FROM ($sql) p WHERE id".($exact?'=? LIMIT 2':'>? ORDER BY id LIMIT 51'));
        $q->execute([...$args,$key]);
        $results=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($exact) {
            PolicyFailure::check(count($results)===1 && $results[0]['id']===$key,'mapping_changed',409);
            return $source?self::selection($id,$results[0]):$results[0];
        }
        return array_map(static function(array $r) use ($source,$id) {
            if ($source) $r=self::selection($id,$r);
            return ['id'=>$r['id'],'version'=>$r['version'],'code'=>$r['code'],
                'label'=>$source?'Verify release before review':$r['minutes'].' min'];
        },$results);
    }

    public static function resolve(PDO $db,string $id,array $from): array
    {
        $q=$db->prepare('SELECT * FROM ('.self::source($id).') p WHERE id=? LIMIT 2');
        $q->execute([$from['id']]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        PolicyFailure::check(count($rows)===1 && MiningContract::canonical(self::selection($id,$rows[0]))===MiningContract::canonical($from),'mapping_changed',409);
        return $rows[0];
    }
}
