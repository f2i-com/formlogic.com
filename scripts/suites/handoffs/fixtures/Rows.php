<?php
declare(strict_types=1);
namespace App\Handoff;

use PDO;
use RuntimeException;

/** Synthetic rows on disposable installations only. */
final class Rows
{
    public static function fill(PDO $db,array $rows): void
    {
        $db->beginTransaction();
        try {
            $db->exec('PRAGMA defer_foreign_keys=ON');
            $done=[];
            $insert=static function (string $table) use ($rows,$db,&$done,&$insert) {
                if (isset($done[$table])) return;
                $done[$table]=true;
                if (!preg_match('/^[a-z_0-9]+$/D',$table)) throw new RuntimeException($table);
                $data=$rows[$table]??[];
                foreach ($db->query("PRAGMA table_info($table)") as $column) {
                    $name=$column['name'];
                    if (in_array($name,['id','version'],true)) $data[$name]??='1';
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
            if ($db->query('PRAGMA foreign_key_check')->fetch()) throw new RuntimeException('Broken fixture');
            $db->commit();
        } finally {
            if ($db->inTransaction()) $db->rollBack();
        }
    }

    public static function seed(string $id,PDO $a,PDO $b): array
    {
        $group=Rule::group($id);
        require_once __DIR__."/$group.php";
        $fixture=__NAMESPACE__.'\\'.$group.'Fixture';
        $data=$fixture::seed($id,$a,$b);
        foreach ([$a,$b] as $db) {
            if ($db->query('PRAGMA foreign_key_check')->fetch()) throw new RuntimeException('Broken fixture');
        }
        return $data;
    }
}
