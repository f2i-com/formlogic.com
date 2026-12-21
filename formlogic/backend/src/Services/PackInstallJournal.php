<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Database\SQLiteConnection;
use PDO;
use RuntimeException;

/**
 * Per-install write-ahead intent. The caller holds the MySQL advisory lock
 * from recovery through commit or compensation. Only freshly allocated IDs
 * can be enrolled. A link's existing target is never an entry here.
 */
final class PackInstallJournal
{
    private string $file;
    private array $items = [];

    public function __construct(
        private PDO $db,
        string $lock,
        private SQLiteConnection $sqlite,
        private NativeAppService $native,
        private HostedAppService $hosting
    ) {
        $scope = $db->query('SELECT DATABASE()')->fetchColumn();
        $this->file = dirname($sqlite->getFormDbPath('pack')) . '/.pack-' . hash('sha256', $scope . "\0" . $lock) . '.json';
    }

    public function reserve(string $kind, string $id): void
    {
        $exists = match ($kind) {
            'form' => !$this->sqlite->formDatabaseFullyRemoved($id),
            'native' => $this->native->packStorageExists($id),
            'hosted' => $this->hosting->packStorageExists($id),
        };
        if ($exists) throw new RuntimeException('Install storage already exists. No data was replaced.', 409);
        $this->items[] = [$kind, $id];
        $tmp = $this->file . '.new';
        if (is_link($tmp) || is_link($this->file)) throw new RuntimeException('Invalid pack journal.');
        $body = json_encode($this->items, JSON_THROW_ON_ERROR);
        $f = fopen($tmp, 'wb');
        if (!$f) throw new RuntimeException('Could not open the install journal.');
        try {
            chmod($tmp, 0600);
            if (fwrite($f, $body) !== strlen($body) || !fflush($f) || !fsync($f)) throw new RuntimeException('Could not save the install journal.');
        } finally {
            fclose($f);
        }
        if (!rename($tmp, $this->file)) throw new RuntimeException('Could not publish the install journal.');
    }

    /** Prefer leaving a journal for retry over guessing a lost commit result. */
    public function recover(): void
    {
        if (is_link($this->file)) throw new RuntimeException('Invalid pack journal.');
        if (!is_file($this->file)) return;
        $items = json_decode((string)file_get_contents($this->file), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($items)) throw new RuntimeException('Invalid pack journal.');
        $this->db->beginTransaction();
        try {
            foreach (array_reverse($items) as [$kind, $id]) {
                if (!in_array($kind, ['form', 'native', 'hosted'], true) ||
                    !is_string($id) || !preg_match('/^[\da-f]{8}(?:-[\da-f]{4}){3}-[\da-f]{12}$/D', $id)) {
                    throw new RuntimeException('Invalid pack journal identifier.');
                }
                // A transaction may have committed before the server disappeared.
                // Never remove a row or touch a project with surviving metadata.
                $stmt = $this->db->prepare($kind === 'form'
                    ? 'SELECT id FROM forms WHERE id = ? FOR UPDATE'
                    : 'SELECT id FROM apps WHERE id = ? FOR UPDATE');
                $stmt->execute([$id]);
                if ($stmt->fetchColumn() !== false) continue;
                $trash = $this->db->prepare('SELECT id FROM trash_items WHERE original_id = ? AND kind = ? LIMIT 1');
                $trash->execute([$id, $kind === 'form' ? 'form' : 'app']);
                if ($trash->fetchColumn() !== false) continue;
                if ($kind === 'form' && !$this->sqlite->deleteFormDatabase($id)) {
                    throw new RuntimeException('Form storage cleanup pending. Retry this installation.');
                }
                if ($kind === 'native') $this->native->remove($id);
                if ($kind === 'hosted') $this->hosting->remove($id);
            }
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        $this->finish();
    }

    public function finish(): void
    {
        if (is_file($this->file) && !@unlink($this->file)) error_log('Install journal retained for the next retry.');
        $this->items = [];
    }
}
