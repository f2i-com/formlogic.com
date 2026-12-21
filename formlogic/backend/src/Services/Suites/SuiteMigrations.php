<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

use FormLogic\Database\{SuiteSchema,WorkspaceSchema};
use PDO;

/** Only release-owned additive DDL. No caller-controlled SQL, paths, or automatic repair of drift. */
final class SuiteMigrations
{
    private const RELEASE = [
        '001_grants.sql'=>['suite_handoff_grants','8a6293e4748da739ecfc8e397d14539d2b4d0dc18c356c5d11cf8aec65e3aac2'],
        '002_setup.sql'=>['suite_setup_requests','8db3779eecae0d769aa5998c5480fe4e1397a9a9dff55f1c01efa56ac1175994'],
    ];
    private const RECEIPTS = 'suite_migration_receipts';
    private const LEDGER = 'position INT PRIMARY KEY, migration VARCHAR(64) NOT NULL UNIQUE,
        digest CHAR(64) NOT NULL, method VARCHAR(12) NOT NULL, recorded_at BIGINT NOT NULL';

    public function __construct(private PDO $db) {}

    public static function sources(): array
    {
        $files = [];
        foreach (self::RELEASE as $file=>[$table,$digest]) {
            $path = dirname(__DIR__,3).'/resources/suites/migrations/'.$file;
            $sql = is_file($path) ? str_replace("\r\n","\n",(string)file_get_contents($path)) : '';
            SuiteFailure::check(hash_equals($digest,hash('sha256',$sql)),'migration_mismatch',409);
            $files[$table] = $sql;
        }
        return $files;
    }

    /** Check column types and required nullability, including the host's workspace baseline. */
    private function exists(string $table, string $ddl): bool
    {
        $q = $this->db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        $q->execute([$table]);
        $engine = $q->fetchColumn();
        if ($engine===false) return false;
        $drift = 'schema_mismatch_'.$table;
        SuiteFailure::check($engine==='InnoDB',$drift,409);
        preg_match_all('/(?:^|[(,])\s*([a-z_]+)\s+((?:VAR)?CHAR\(\d+\)|MEDIUMTEXT|TEXT|INT|BIGINT|JSON)([^,]*)/m',
            $ddl,$definitions,PREG_SET_ORDER);
        $cols = array_column($this->db->query("SHOW COLUMNS FROM ".$table)->fetchAll(PDO::FETCH_ASSOC),null,'Field');
        SuiteFailure::check($definitions && count($cols)===count($definitions),$drift,409);
        foreach ($definitions as [,$column,$type,$qualifiers]) {
            $col=$cols[$column] ?? [];
            $required=str_contains($qualifiers,'PRIMARY KEY') || str_contains($qualifiers,'NOT NULL');
            SuiteFailure::check(($col['Type'] ?? '')===strtolower($type) && $col['Null']===($required?'NO':'YES'),$drift,409);
        }
        if ($table==='suite_handoff_grants' || $table==='suite_setup_requests' || $table===self::RECEIPTS) {
            $this->constraints($table,$ddl,$drift);
        }
        return true;
    }

    private function constraints(string $table,string $ddl,string $drift): void
    {
        $indexes=[];
        foreach ($this->db->query("SHOW INDEX FROM ".$table)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            SuiteFailure::check($row['Sub_part']===null,$drift,409);
            $key=($row['Non_unique']?'index:':'unique:').$row['Key_name'];
            $indexes[$key][(int)$row['Seq_in_index']]=$row['Column_name'];
        }
        $expected=match ($table) {
            'suite_handoff_grants'=>['unique:PRIMARY'=>'id','index:by_reviewer'=>'suite_id,reviewer_id,route_id'],
            'suite_setup_requests'=>['unique:PRIMARY'=>'id','unique:owner_consent'=>'owner_id,consent',
                'index:recent'=>'suite_id,route_id,owner_id,created_at','index:by_release'=>'source_id,route_id,release_key'],
            default=>['unique:PRIMARY'=>'position','unique:migration'=>'migration'],
        };
        foreach ($expected as $key=>$list) {
            $columns=$indexes[$key] ?? [];
            ksort($columns);
            SuiteFailure::check(implode(',',$columns)===$list,$drift,409);
        }
        if ($table===self::RECEIPTS) return;
        $q=$this->db->prepare("SELECT c.CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS c
            JOIN information_schema.TABLE_CONSTRAINTS t ON t.CONSTRAINT_SCHEMA=c.CONSTRAINT_SCHEMA AND t.CONSTRAINT_NAME=c.CONSTRAINT_NAME
            WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME=? AND t.CONSTRAINT_TYPE='CHECK' AND t.ENFORCED='YES'");
        $q->execute([$table]);
        // MySQL adds parentheses, character-set introducers and quoted column names.
        $canonical = static function (string $expr): string {
            // MySQL 8.4 also escapes the quotes delimiting each allowed state.
            $parts=preg_split("/('[^']*')/",str_replace("\\'","'",$expr),-1,PREG_SPLIT_DELIM_CAPTURE);
            foreach ($parts as $i=>$part) {
                if ($i%2===0) $parts[$i]=preg_replace('/[\s\(\)\x60]|_utf8mb4/i','',strtolower($part));
            }
            return implode('',$parts);
        };
        $actual=array_map($canonical,$q->fetchAll(PDO::FETCH_COLUMN));
        preg_match_all('/^\s*CHECK (.+?)\s*,?\s*$/m',$ddl,$checks);
        SuiteFailure::check(count($checks[1])===2 && !array_diff(array_map($canonical,$checks[1]),$actual),$drift,409);
    }

    public function run(bool $apply): array
    {
        $sources = self::sources();
        SuiteFailure::check(!$this->db->inTransaction() && $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql',
            'mysql_required',409);
        SuiteFailure::check((int)$this->db->query("SELECT GET_LOCK('formlogic_schema_migration',15)")->fetchColumn()===1,
            'schema_busy',409);
        try {
            $missing = [];
            $base = WorkspaceSchema::tables()+SuiteSchema::tables();
            foreach ($base as $table=>$ddl) {
                if (!$this->exists($table,$ddl)) $missing[]=$table;
            }
            $ledger = $this->exists(self::RECEIPTS,self::LEDGER);
            $records = $ledger ? $this->db->query('SELECT * FROM '.self::RECEIPTS.' ORDER BY position')->fetchAll(PDO::FETCH_ASSOC) : [];
            SuiteFailure::check(count($records)<=count(self::RELEASE),'unknown_suite_migration',409);
            $work=[];
            foreach (self::RELEASE as $file=>[$table,$digest]) {
                $index=count($work);
                $row=$records[$index] ?? null;
                $exists=$this->exists($table,$sources[$table]);
                if ($row!==null) {
                    SuiteFailure::check($exists && (int)$row['position']===$index+1 && $row['migration']===$file
                        && hash_equals($digest,$row['digest']) && in_array($row['method'],['applied','adopted'],true),
                        'suite_migration_drift',409);
                }
                $work[$file]=['sha256'=>$digest,'state'=>$row ? 'recorded' : ($exists ? 'unrecorded' : 'missing')];
            }

            // Inspect all existing tables and receipts before the first DDL statement.
            if ($apply) {
                if ($missing) {
                    WorkspaceSchema::ensure($this->db);
                    foreach ($missing as $table) {
                        SuiteFailure::check($this->exists($table,$base[$table]),'schema_incomplete',409);
                    }
                    $missing=[];
                }
                if (!$ledger) {
                    $this->db->exec('CREATE TABLE '.self::RECEIPTS.' ('.self::LEDGER.') ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin');
                    SuiteFailure::check($this->exists(self::RECEIPTS,self::LEDGER),'schema_incomplete',409);
                }
                $insert=$this->db->prepare('INSERT INTO '.self::RECEIPTS.'(position,migration,digest,method,recorded_at) VALUES(?,?,?,?,?)');
                foreach (array_keys(self::RELEASE) as $i=>$file) {
                    [$table,$digest]=self::RELEASE[$file];
                    if ($work[$file]['state']==='recorded') continue;
                    $create=$work[$file]['state']==='missing';
                    if ($create) $this->db->exec($sources[$table]);
                    SuiteFailure::check($this->exists($table,$sources[$table]),'schema_incomplete',409);
                    $method = $create ? 'applied' : 'adopted';
                    $insert->execute([$i+1,$file,$digest,$method,time()]);
                    $work[$file]['state']=$method;
                }
            }
            $pending=array_intersect(array_column($work,'state'),['missing','unrecorded']);
            return ['ready'=>!$missing && !$pending,'baselineTables'=>count($base),'missingTables'=>$missing,'migrations'=>$work];
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('formlogic_schema_migration')");
        }
    }
}
