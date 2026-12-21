<?php

declare(strict_types=1);

namespace FormLogic\Tests\Integration;

use PDO;

/** Build temporary FK-complete records using the installed schema. */
trait SyntheticGuestRows
{
    private function populate(string $app,array $rows): void
    {
        $this->native->withDatabase($app,static function (PDO $db) use ($rows) {
            $db->beginTransaction();
            try {
                $db->exec('PRAGMA defer_foreign_keys=ON');
                $done=[];
                $insert=static function (string $table) use ($rows,$db,&$done,&$insert) {
                    if (isset($done[$table])) return;
                    $done[$table]=true;
                    self::assertMatchesRegularExpression('/^[a-z_0-9]+$/D',$table);
                    $data=$rows[$table]??[];
                    foreach ($db->query("PRAGMA table_info($table)") as $column) {
                        $name=$column['name'];
                        if (in_array($name,['id','version'],true)) $data[$name]='1';
                        if ($column['notnull'] && $column['dflt_value']===null) {
                            $data[$name]??=str_contains($name,'date')?'2026-10-01':'1';
                        }
                    }
                    foreach ($db->query("PRAGMA foreign_key_list($table)") as $fk) {
                        if (isset($data[$fk['from']])) $insert($fk['table']);
                    }
                    $names=implode(',',array_keys($data));
                    $params=implode(',',array_fill(0,count($data),'?'));
                    $db->prepare("INSERT INTO $table ($names) VALUES ($params)")->execute(array_values($data));
                };
                foreach (array_keys($rows) as $table) $insert($table);
                if (isset($rows['decisions'])) {
                    $db->exec("INSERT INTO agreements(id,agreement_code,account_id,predecessor_agreement_id,title,start_date,end_date,status,created_at,updated_at)
                        VALUES('2','RENEW2','1','1','Renewal','2027-10-02','2028-10-01','active','t','t')");
                }
                self::assertSame([],$db->query('PRAGMA foreign_key_check')->fetchAll());
                $db->commit();
            } finally {
                if ($db->inTransaction()) $db->rollBack();
            }
        },true);
    }
}
