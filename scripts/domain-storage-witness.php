<?php
declare(strict_types=1);

// Only loaded by probe-domain-storage.py from a scratch directory via auto_prepend_file.
// No parameters, response bodies, primary key values or exported fields are written to the report.
namespace FormLogic\Qualification;

use FormLogic\Services\NativeRecordStore;
use PDO;

require_once __DIR__ . '/NativeRecordStore.php';

final class Witness
{
    private static array $created = [];
    private static array $tables = [];
    private static bool $done = false;
    private static string $step = 'no domain writes';

    public static function observe(object $request, callable $run): mixed
    {
        $method = $request->getMethod();
        if (self::$done || !in_array($method, ['POST','PUT','PATCH'],true)
            || preg_match('~^/api/(?:setup|settings|demo|sample|auth|bootstrap|team|users|audit)(?:/|$)~i', $request->getPath())) {
            return $run();
        }
        try {
            $before = self::snapshot();
        } catch (\Throwable) {
            self::$step = 'snapshot unavailable';
            return $run();
        }
        // The original handler, including any exception it throws, runs exactly once.
        $response = $run();
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) return $response;
        try {
            $line = 0;
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
                if (basename($frame['file'] ?? '') === 'acceptance.test.php') $line = $frame['line'];
            }
            self::compare($before, self::snapshot(), $line, $method);
        } catch (\Throwable) {
            self::$step = 'read or export unavailable';
        }
        return $response;
    }

    private static function connect(string $path): PDO
    {
        $db = new PDO('sqlite:' . $path, null, null, [
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $db->exec('PRAGMA trusted_schema=OFF; PRAGMA query_only=ON; PRAGMA busy_timeout=300');
        return $db;
    }

    private static function snapshot(): array
    {
        $dir = realpath(__DIR__ . '/db');
        if (!$dir || realpath(sys_get_temp_dir()) !== $dir) throw new \RuntimeException();
        if (!self::$tables) self::$tables = json_decode(file_get_contents(__DIR__ . '/tables.json'), true, 32, JSON_THROW_ON_ERROR);
        $result = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || $file->isLink() || !preg_match('/\.(?:sqlite3?|db)$/iD', $file->getFilename())) continue;
            $path = $file->getRealPath();
            if (!$path || !str_starts_with($path, $dir . DIRECTORY_SEPARATOR)) continue;
            $db = self::connect($path);
            $tables = $db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
            foreach (self::$tables as $table=>$pk) {
                if (!in_array($table, $tables, true)) continue;
                $result[$path][$table] = [];
                $select = $db->query('SELECT * FROM "' . $table . '" LIMIT 5000');
                while ($row = $select->fetch()) {
                    if (!empty($row['is_demo']) || !empty($row['is_sample']) || array_diff($pk, array_keys($row))) continue;
                    $identity = array_intersect_key($row, array_flip($pk));
                    if (in_array(null, $identity, true)) continue;
                    $key = hash('sha256', serialize($identity));
                    $result[$path][$table][$key] = $row;
                }
                $select->closeCursor();
            }
        }
        return $result;
    }

    private static function compare(array $before, array $after, int $line, string $method): void
    {
        foreach ($after as $path=>$tables) foreach ($tables as $table=>$records) {
            // A table created with initial data on first boot cannot prove a fixture insert.
            if (!isset($before[$path][$table])) continue;
            foreach ($records as $key=>$row) {
                $previous = $before[$path][$table][$key] ?? null;
                if (!$previous) {
                    self::$created[$path][$table][$key] = [$line, $method];
                    self::$step = 'no observed edit of an inserted record';
                    continue;
                }
                if ($row === $previous || !isset(self::$created[$path][$table][$key])) continue;
                $changes = [];
                foreach ($row as $name=>$value) {
                    if (($previous[$name] ?? null) === $value
                        || preg_match('/^(?:id|revision|version|row_version|updated.*|modified.*|created.*|last_modified.*|.*_by|.*_by_id)$/i', $name)) continue;
                    $changes[] = $name;
                }
                if (!$changes) continue;
                self::$step = 'CSV mismatch';
                $columns = self::export($path, $table, $row, $changes);
                if ($columns === 0) continue;
                [$createdAt, $createdMethod] = self::$created[$path][$table][$key];
                self::report([
                    'table'=>$table, 'insert'=>$createdMethod . ' L' . $createdAt,
                    'update'=>$method . ' L' . $line, 'changedFields'=>count($changes),
                    'matchedColumns'=>$columns, 'readOnlyReopen'=>true, 'csvRoundtrip'=>true,
                ]);
                self::$done = true;
                return;
            }
        }
    }

    /** Export on yet another connection. Compare every visible cell and require a changed field. */
    private static function export(string $path, string $table, array $row, array $changes): int
    {
        $store = new NativeRecordStore(self::connect($path));
        $stream = fopen('php://memory', 'w+b');
        try {
            if ($store->export($stream, $table, 'csv', [])) return 0;
            rewind($stream);
            if (fread($stream, 3) !== "\xEF\xBB\xBF") return 0;
            $fields = fgetcsv($stream, 0, ',', '"', '');
            if (!$fields || array_diff(self::$tables[$table], $fields) || !array_intersect($changes, $fields)) return 0;
            $expected = [];
            foreach ($fields as $name) {
                if (!array_key_exists($name, $row)) return 0;
                $v = $row[$name];
                if (is_string($v) && preg_match('/^\s*[=+\-@\t\r]/', $v)) $v = "'" . $v;
                $expected[] = is_float($v) ? json_encode($v, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) : (string) $v;
            }
            while (($record = fgetcsv($stream, 0, ',', '"', '')) !== false) if ($record === $expected) return count($fields);
            return 0;
        } finally {
            fclose($stream);
            $store->close();
        }
    }

    public static function finish(): void
    {
        if (!self::$done) self::report(['reason'=>self::$step]);
    }

    private static function report(array $result): void
    {
        file_put_contents(__DIR__ . '/observation.json', json_encode($result, JSON_THROW_ON_ERROR));
    }
}

register_shutdown_function([Witness::class, 'finish']);
