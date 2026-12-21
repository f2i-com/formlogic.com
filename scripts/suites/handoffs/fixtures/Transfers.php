<?php
declare(strict_types=1);

namespace App\Handoff;

use PDO;

final class TransfersFixture
{
    public static function seed(string $route, PDO $a, PDO $b): array
    {
        $day = '2026-10-01';
        $stamp = $day . 'T09:00:00Z';
        if ($route === 'C145') {
            Rows::fill($a, [
                'owners'=>['owner_code'=>'K-1'],
                'paddocks'=>['paddock_code'=>'GATE-1'],
                'herds'=>['species'=>'horses','arrival_date'=>'2026-09-01','departure_date'=>$day,'status'=>'departed'],
                'movements'=>['sequence_no'=>2,'movement_type'=>'departure','movement_date'=>$day,'from_paddock_id'=>'1',
                    'head_delta'=>-1,'head_count_after'=>0,'created_at'=>$stamp],
            ]);
            $a->exec("INSERT INTO movements(id,herd_id,owner_id,sequence_no,movement_type,movement_date,
                to_paddock_id,head_delta,head_count_after,created_at)
                VALUES ('previous','1','1',1,'arrival','2026-09-01','1',1,1,'2026-09-01T08:00:00Z')");
            Rows::fill($b, ['stalls'=>['id'=>'2','stall_code'=>'BOX-2','stall_type'=>'box_stall']]);
            Rows::fill($b, [
                'owners'=>['owner_code'=>'K-1'],
                'horses'=>['horse_code'=>'HORSE-1','microchip_no'=>'990000000000001'],
                'stalls'=>['stall_code'=>'GATE-1','stall_type'=>'private_paddock'],
                'agreements'=>['current_stall_id'=>'2','start_date'=>$day],
                'moves'=>['from_stall_id'=>'1','to_stall_id'=>'2','move_date'=>$day],
            ]);
            $input = ['transfer_ref'=>'TRANSFER-1','herd_ref'=>'1','keeper_code'=>'K-1','animal_ref'=>'1','horse_code'=>'HORSE-1',
                'origin_ref'=>'1','paddock_code'=>'GATE-1','origin_stall_ref'=>'1','destination_ref'=>'2','stall_code'=>'BOX-2',
                'arrival_ref'=>'1','microchip'=>'990000000000001','move_date'=>$day,'verified_at'=>$stamp,
                'identity_verified'=>true,'arrival_only'=>true];
            $bad = [['origin_ref'=>'other'],['paddock_code'=>'other'],['destination_ref'=>'1'],['microchip'=>''],
                ['microchip'=>990000000000001],['identity_verified'=>false],['arrival_only'=>false],
                ['move_date'=>'2026-10-02'],['verified_at'=>'2026-09-01T12:00:00Z'],['keeper_code'=>'K-2']];
            $source = "UPDATE movements SET head_count_after=2 WHERE id='previous'";
            $wrong = [['arrival_ref'=>'2'],['horse_code'=>'OTHER'],['animal_ref'=>'2'],['microchip'=>'990000000000002'],
                ['origin_stall_ref'=>'3'],['destination_ref'=>'3'],['stall_code'=>'OTHER']];
            $target = "INSERT INTO horses(id,horse_code,owner_id,name,microchip_no,created_at,updated_at)
                VALUES ('2','HORSE-2','1','Duplicate','990000000000001','t','t')";
        } elseif ($route === 'C165') {
            Rows::fill($a, [
                'dispatches'=>['dispatch_code'=>'SEND-1','consignment_note'=>'MANIFEST-1','lab_name'=>'Test laboratory',
                    'courier'=>'Test courier','dispatch_date'=>$day,'status'=>'dispatched','updated_at'=>$day . 'T08:45:00Z'],
                'holes'=>['planned_depth_mm'=>1000,'start_date'=>$day],
                'intervals'=>['from_mm'=>0,'to_mm'=>200,'lithology'=>'Soil'],
                'samples'=>['sample_code'=>'CORE-1','from_mm'=>50,'to_mm'=>100,'sample_type'=>'whole_core',
                    'requested_date'=>$day,'status'=>'dispatched','dispatch_id'=>'1'],
            ]);
            Rows::fill($b, [
                'sites'=>['matrix_type'=>'soil'],
                'trips'=>['planned_date'=>$day,'status'=>'in_transit','lab_name'=>'Test laboratory','courier_name'=>'Test courier'],
                'samples'=>['sample_code'=>'CORE-1','matrix_type'=>'soil','collected_date'=>$day,'collected_time'=>'08:10'],
                'containers'=>['container_code'=>'JAR-1','container_type'=>'soil_jar_250ml','volume_ml'=>250,
                    'seal_code'=>'SEAL-1','custody_status'=>'in_transit','version'=>2,'updated_at'=>$stamp],
                'transfers'=>['transfer_date'=>$day,'transfer_time'=>'09:00','handing_party'=>'Test collector',
                    'receiving_party'=>'Test courier','seal_intact'=>1,'handover_role'=>'field_to_courier','created_at'=>$stamp],
            ]);
            $input = ['dispatch_code'=>'SEND-1','manifest_ref'=>'MANIFEST-1','sample_ref'=>'1','sample_code'=>'CORE-1',
                'container_ref'=>'1','container_code'=>'JAR-1','seal_code'=>'SEAL-1','seal_record_ref'=>'SEALED-1',
                'trip_ref'=>'1','transfer_ref'=>'1','matrix'=>'soil','sealed_at'=>$day . 'T08:30:00Z',
                'observed_at'=>$stamp,'time_basis'=>'UTC','original_seal'=>true,'manifest_verified'=>true];
            $bad = [['matrix'=>'rock'],['matrix'=>'sediment'],['manifest_ref'=>'OTHER'],['manifest_verified'=>false],
                ['seal_record_ref'=>''],['seal_code'=>''],['original_seal'=>false],['time_basis'=>'local'],
                ['sealed_at'=>$day],['sealed_at'=>$stamp],['observed_at'=>$day . 'T08:10:00Z'],['sample_code'=>'other'],
                ['sealed_at'=>$day . 'T08:46:00Z']];
            $source = "UPDATE intervals SET lithology='Granite'";
            $wrong = [['trip_ref'=>'2'],['transfer_ref'=>'2'],['container_ref'=>'2'],['container_code'=>'OTHER'],
                ['seal_code'=>'REPLACED'],['sealed_at'=>$day . 'T08:00:00Z'],['observed_at'=>$day . 'T09:01:00Z']];
            $target = 'UPDATE transfers SET seal_intact=0';
        } else {
            throw new \DomainException();
        }
        return [
            'key'=>'1','target'=>'1','input'=>$input,'invalid'=>array_map(static fn(array $v) => $v + $input, $bad),
            'invalidTarget'=>array_map(static fn(array $v) => $v + $input, $wrong),
            'staleSource'=>$source,'staleTarget'=>$target,
        ];
    }
}
