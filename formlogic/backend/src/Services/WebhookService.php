<?php

declare(strict_types=1);

namespace FormLogic\Services;

use FormLogic\Helpers\IpSafety;

use FormLogic\Database\MySQLConnection;
use FormLogic\Support\DataEncryption;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use PDO;

class WebhookService
{
    private PDO $mysql;
    private LoggerInterface $logger;
    private ?FormEncryptionService $formEncryption = null;

    public function __construct(MySQLConnection $mysql, ?LoggerInterface $logger = null)
    {
        $this->mysql = $mysql->getConnection();
        $this->logger = $logger ?? new NullLogger();
    }

    // Hosts that must never be reached (cloud metadata + loopback, incl. IPv4-mapped IPv6).
    private const SSRF_BLOCKED_HOSTS = [
        'localhost', '127.0.0.1', '169.254.169.254', 'metadata.google.internal',
        'metadata.azure.internal', '0.0.0.0', '::1', '::ffff:127.0.0.1',
        '::ffff:0:127.0.0.1', '::ffff:169.254.169.254', '::ffff:0.0.0.0',
    ];

    /**
     * Full SSRF-safe validation of a webhook URL — scheme, blocked hosts, DNS resolution,
     * and private/reserved-IP rejection. This is the single authority used identically at
     * create, update, and delivery time, so a URL is vetted the same way everywhere
     * (preventing store/deliver drift and TOCTOU gaps). Returns the resolved IP for
     * DNS-pinning at delivery. Throws \InvalidArgumentException on any failure.
     */
    public static function validateWebhookUrl(string $url): string
    {
        if (str_contains($url, '\\') || preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            throw new \InvalidArgumentException('Invalid webhook URL');
        }
        $parsed = parse_url($url);
        if (!$parsed || empty($parsed['scheme']) || empty($parsed['host']) || isset($parsed['user']) || isset($parsed['pass'])) {
            throw new \InvalidArgumentException('Invalid webhook URL');
        }
        if (!in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
            throw new \InvalidArgumentException('Webhook URL must use HTTP or HTTPS');
        }
        // parse_url keeps the brackets on an IPv6 literal host ("[::1]"); strip them so
        // IPv6 loopback / IPv4-mapped entries match the block list explicitly (rather than
        // only failing later at the IPv4-only DNS step).
        $host = trim($parsed['host'], '[]');
        if (in_array(strtolower($host), self::SSRF_BLOCKED_HOSTS, true)) {
            throw new \InvalidArgumentException('Webhook URL host is not allowed');
        }
        $dnsError = null;
        $approvedIp = null;
        if (!IpSafety::resolvesToPublicHost($host, $dnsError, $approvedIp) || $approvedIp === null) {
            throw new \InvalidArgumentException($dnsError ?: 'Webhook URL resolves to a private or reserved IP address');
        }
        return $approvedIp;
    }

    private const EVENTS = ['response.created', 'response.updated', 'response.deleted', 'form.published'];

    /**
     * What is wrong with the fields of a webhook sent to be made or changed, or null: a list for
     * an event or a description was an error of ours, as was one too long to store.
     *
     * @param array<string, mixed> $data
     */
    public static function problemWith(array $data): ?string
    {
        foreach ((array) ($data['events'] ?? []) as $event) {
            if (!in_array($event, self::EVENTS, true)) {
                return 'Invalid event' . (is_string($event) ? ": $event" : '');
            }
        }
        if (is_string($data['url'] ?? null) && strlen($data['url']) > 2000) {
            return 'The URL can be 2000 characters at most';
        }
        $description = $data['description'] ?? '';
        return is_string($description) && mb_strlen($description) <= 255 ? null : 'The description is a text of 255 characters at most';
    }

    public function createWebhook(string $formId, string $userId, string $url, array $events, ?string $description = null): array
    {
        // E2EE §9.2 gate: webhooks carry answer payloads — creation is refused on
        // private forms (the enable preflight guarantees none pre-exist, so this
        // closes the post-enable half of the two-ended invariant). Mid-enable the
        // refusal is encryption_enabling (409) — the enable-race gate.
        $this->formEncryption ??= new FormEncryptionService($this->mysql);
        $this->formEncryption->assertNotEnabling($formId);
        if ($this->formEncryption->isPrivate($formId)) {
            throw new PrivateFormEncryptedException('Webhooks are not available on private (end-to-end encrypted) forms (private_form_encrypted).');
        }

        // Vet the URL with the same SSRF guards used at delivery time, before storing.
        $this->validateWebhookUrl($url);

        $id = $this->generateUuid();
        $secret = bin2hex(random_bytes(32));

        $stmt = $this->mysql->prepare("
            INSERT INTO webhooks (id, form_id, user_id, url, secret, events, is_active, description)
            VALUES (:id, :form_id, :user_id, :url, :secret, :events, 1, :description)
        ");
        $stmt->execute([
            'id' => $id,
            'form_id' => $formId,
            'user_id' => $userId,
            'url' => $url,
            'secret' => DataEncryption::fromEnvironment()->seal($secret, self::secretContext($id)),
            'events' => json_encode($events),
            'description' => $description,
        ]);

        $webhook = $this->getWebhook($id);
        // Include secret only on creation
        $webhook['secret'] = $secret;
        return $webhook;
    }

    public static function secretContext(string $webhookId): string
    {
        return 'webhooks.secret:' . $webhookId;
    }

    public function getWebhooksForForm(string $formId): array
    {
        $stmt = $this->mysql->prepare("SELECT id, form_id, user_id, url, events, is_active, description, created_at, updated_at FROM webhooks WHERE form_id = :form_id ORDER BY created_at DESC");
        $stmt->execute(['form_id' => $formId]);

        $webhooks = [];
        while ($row = $stmt->fetch()) {
            $webhooks[] = $this->formatWebhook($row);
        }
        return $webhooks;
    }

    public function getWebhook(string $webhookId): ?array
    {
        $stmt = $this->mysql->prepare("SELECT id, form_id, user_id, url, events, is_active, description, created_at, updated_at FROM webhooks WHERE id = :id");
        $stmt->execute(['id' => $webhookId]);
        $row = $stmt->fetch();
        return $row ? $this->formatWebhook($row) : null;
    }

    public function updateWebhook(string $webhookId, array $data): ?array
    {
        // Re-vet with the same full SSRF guards on update.
        if (isset($data['url'])) {
            $this->validateWebhookUrl($data['url']);
        }

        $updates = [];
        $params = ['id' => $webhookId];

        if (isset($data['url'])) {
            $updates[] = "url = :url";
            $params['url'] = $data['url'];
        }
        if (isset($data['events'])) {
            $updates[] = "events = :events";
            $params['events'] = json_encode($data['events']);
        }
        if (isset($data['is_active'])) {
            $updates[] = "is_active = :is_active";
            $params['is_active'] = $data['is_active'] ? 1 : 0;
        }
        if (isset($data['description'])) {
            $updates[] = "description = :description";
            $params['description'] = $data['description'];
        }

        if (empty($updates)) {
            return $this->getWebhook($webhookId);
        }

        $sql = "UPDATE webhooks SET " . implode(', ', $updates) . " WHERE id = :id";
        $stmt = $this->mysql->prepare($sql);
        $stmt->execute($params);

        return $this->getWebhook($webhookId);
    }

    public function deleteWebhook(string $webhookId): bool
    {
        $stmt = $this->mysql->prepare("DELETE FROM webhooks WHERE id = :id");
        $stmt->execute(['id' => $webhookId]);
        return $stmt->rowCount() > 0;
    }

    public function getDeliveries(string $webhookId, int $limit = 20): array
    {
        $stmt = $this->mysql->prepare(
            "SELECT * FROM webhook_deliveries WHERE webhook_id = :webhook_id ORDER BY created_at DESC LIMIT :lim"
        );
        $stmt->bindValue('webhook_id', $webhookId);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        $deliveries = [];
        while ($row = $stmt->fetch()) {
            $deliveries[] = [
                'id' => $row['id'],
                'webhookId' => $row['webhook_id'],
                'event' => $row['event'],
                'responseStatus' => $row['response_status'] ? (int)$row['response_status'] : null,
                'durationMs' => $row['duration_ms'] ? (int)$row['duration_ms'] : null,
                'success' => (bool)$row['success'],
                'errorMessage' => $row['error_message'],
                'createdAt' => $row['created_at'],
            ];
        }
        return $deliveries;
    }

    /**
     * Dispatch a webhook event to all active webhooks for a form.
     *
     * Deliveries run in parallel via curl_multi so a form with N webhooks (or a
     * single slow endpoint) no longer serializes N × the timeout onto the
     * submitter's request — the whole batch is bounded by the slowest single
     * delivery instead of their sum.
     */
    public function dispatch(string $formId, string $event, array $payload): void
    {
        try {
            $stmt = $this->mysql->prepare(
                "SELECT * FROM webhooks WHERE form_id = :form_id AND is_active = 1"
            );
            $stmt->execute(['form_id' => $formId]);

            $matching = [];
            while ($webhook = $stmt->fetch()) {
                $events = json_decode($webhook['events'], true) ?? [];
                if (in_array($event, $events, true)) {
                    $matching[] = $webhook;
                }
            }

            if (!empty($matching)) {
                $this->deliverBatch($matching, $event, $payload);
            }
        } catch (\Exception $e) {
            $this->logger->error('Webhook dispatch error', [
                'formId' => $formId,
                'event' => $event,
                'exception' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Deliver an event to multiple webhooks concurrently with curl_multi.
     */
    private function deliverBatch(array $webhooks, string $event, array $payload): void
    {
        $mh = curl_multi_init();
        // deliveryId => ['ch' => handle, 'webhook' => row, 'body' => string, 'start' => float]
        $handles = [];

        foreach ($webhooks as $webhook) {
            $deliveryId = $this->generateUuid();
            $body = json_encode(['event' => $event, 'payload' => $payload, 'deliveryId' => $deliveryId]);

            // Cap payload size to prevent OOM and excessive bandwidth
            if (strlen($body) > 5 * 1024 * 1024) {
                $this->logger->warning('Webhook payload too large, skipping delivery', [
                    'webhookId' => $webhook['id'],
                    'event' => $event,
                    'payloadSize' => strlen($body),
                ]);
                // Oversized payload won't shrink on retry — permanent failure.
                $this->logDelivery($deliveryId, $webhook['id'], $event, null, null, null, 0, false, 'Payload exceeded 5MB size limit', 'abandoned', 1, null);
                continue;
            }

            try {
                $ch = $this->buildDeliveryHandle($webhook, $event, $body, $deliveryId);
            } catch (\Throwable $e) {
                // SSRF / URL validation failure — schedule a retry (could be a
                // transient DNS issue; the worker re-validates each time).
                $this->logDelivery($deliveryId, $webhook['id'], $event, $body, null, null, 0, false, $e->getMessage(), 'failed', 1, $this->nextRetryTimestamp(1));
                continue;
            }

            curl_multi_add_handle($mh, $ch);
            $handles[$deliveryId] = ['ch' => $ch, 'webhook' => $webhook, 'body' => $body, 'start' => microtime(true)];
        }

        if (empty($handles)) {
            curl_multi_close($mh);
            return;
        }

        // Drive the parallel transfers to completion. Guard against
        // curl_multi_select returning -1 (no fds yet) which would otherwise
        // busy-spin a CPU core for the whole timeout window.
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running) {
                if (curl_multi_select($mh, 1.0) === -1) {
                    usleep(100);
                }
            }
        } while ($running && $status === CURLM_OK);

        foreach ($handles as $deliveryId => $h) {
            $ch = $h['ch'];
            $responseBody = curl_multi_getcontent($ch);
            $responseStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = curl_errno($ch);
            $success = false;
            $errorMessage = null;

            if ($errno || $responseBody === false || $responseStatus === 0) {
                $errorMessage = curl_error($ch) ?: 'curl transfer failed';
            } else {
                $success = $responseStatus >= 200 && $responseStatus < 300;
                if (!$success) {
                    $errorMessage = 'HTTP ' . $responseStatus;
                }
            }

            $durationMs = (int)((microtime(true) - $h['start']) * 1000);
            // Only retry transient failures; a permanent 4xx (404/401/403/422…) won't
            // succeed on retry, so abandon it instead of burning the whole backoff schedule.
            $retryable = !$success && $this->isRetryableStatus($responseStatus);
            $this->logDelivery(
                $deliveryId,
                $h['webhook']['id'],
                $event,
                $h['body'],
                $responseStatus ?: null,
                is_string($responseBody) ? $responseBody : null,
                $durationMs,
                $success,
                $errorMessage,
                $success ? 'success' : ($retryable ? 'failed' : 'abandoned'),
                1,
                $retryable ? $this->nextRetryTimestamp(1) : null
            );

            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }

        curl_multi_close($mh);
    }

    /**
     * Build an SSRF-guarded curl handle for a single webhook delivery.
     * Throws on any URL/host/IP validation failure.
     *
     * @return \CurlHandle
     */
    private function buildDeliveryHandle(array $webhook, string $event, string $body, string $deliveryId)
    {
        // Sign timestamp + body (Stripe-style) and send the timestamp so receivers
        // can verify integrity AND reject stale/replayed deliveries outside a
        // tolerance window. Consumers compute
        // hash_hmac('sha256', timestamp . '.' . rawBody, secret) and also check the
        // timestamp is within an acceptable skew (e.g. 5 minutes).
        $timestamp = (string) time();
        $secret = DataEncryption::fromEnvironment()->open((string) $webhook['secret'], self::secretContext((string) $webhook['id']));
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        // SSRF protection: re-resolve + re-validate at delivery time (same authority as
        // create/update), then pin curl to the validated IP below. Re-checking here closes
        // the store-time -> send-time TOCTOU window (DNS could have changed).
        $resolvedIp = $this->validateWebhookUrl($webhook['url']);

        $ch = curl_init($webhook['url']);
        $curlOpts = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            // Only the first 2000 bytes of a reply are ever stored, but RETURNTRANSFER
            // buffered the WHOLE body first. A receiver answering with a few hundred
            // MB inside the timeout was a memory-limit fatal — in createResponse's
            // request (a 500 for an already-persisted submission) or in the worker,
            // where it also left the row re-selectable forever. Abort past 256 KiB.
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn ($ch, $dlTotal, $dlNow): int => $dlNow > 262144 ? 1 : 0,
            CURLOPT_FOLLOWLOCATION => false, // Block redirects to prevent SSRF via redirect
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-FormLogic-Event: ' . $event,
                'X-FormLogic-Signature: ' . $signature,
                'X-FormLogic-Timestamp: ' . $timestamp,
                'X-FormLogic-Delivery: ' . $deliveryId,
            ],
        ];
        // DNS pinning: connect to the resolved IP to prevent TOCTOU DNS rebinding
        $pin = $resolvedIp !== null ? IpSafety::curlResolveEntry($webhook['url'], $resolvedIp) : null;
        if ($pin !== null) {
            $curlOpts[CURLOPT_RESOLVE] = [$pin];
        }
        // Vendored CA bundle fallback (only when the operator hasn't configured
        // their own curl.cainfo / CURL_CA_BUNDLE — don't override a private CA).
        $caBundle = __DIR__ . '/../../resources/cacert.pem';
        if (!ini_get('curl.cainfo') && !getenv('CURL_CA_BUNDLE') && is_file($caBundle)) {
            $curlOpts[CURLOPT_CAINFO] = $caBundle;
        }
        curl_setopt_array($ch, $curlOpts);

        return $ch;
    }

    /**
     * Persist a delivery attempt record. Best-effort — logging must never break
     * the submission flow. `status` is one of success|failed|abandoned|exhausted;
     * `nextRetryAt` schedules a retry pickup by the worker (null = no retry).
     */
    private function logDelivery(
        string $deliveryId,
        string $webhookId,
        string $event,
        ?string $payload,
        ?int $responseStatus,
        ?string $responseBody,
        int $durationMs,
        bool $success,
        ?string $errorMessage,
        string $status = 'success',
        int $attempt = 1,
        ?string $nextRetryAt = null
    ): void {
        try {
            $stmt = $this->mysql->prepare("
                INSERT INTO webhook_deliveries (id, webhook_id, event, payload, response_status, response_body, duration_ms, success, error_message, status, attempt, next_retry_at)
                VALUES (:id, :webhook_id, :event, :payload, :response_status, :response_body, :duration_ms, :success, :error_message, :status, :attempt, :next_retry_at)
            ");
            $stmt->execute([
                'id' => $deliveryId,
                'webhook_id' => $webhookId,
                'event' => $event,
                // Kept only while a retry needs it: this copy of the answers would otherwise
                // outlive the record, its deletion and the form's retention period.
                'payload' => $status === 'failed' ? $payload : null,
                'response_status' => $responseStatus,
                'response_body' => $responseBody !== null ? self::storableBody($responseBody) : null,
                'duration_ms' => $durationMs,
                'success' => $success ? 1 : 0,
                'error_message' => $errorMessage,
                'status' => $status,
                'attempt' => $attempt,
                'next_retry_at' => $nextRetryAt,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to log webhook delivery', ['exception' => $e->getMessage()]);
        }
    }

    /**
     * Nightly: the delivery log is kept for a month, and no finished delivery holds its payload
     * (rows from before they stopped being stored are cleared here).
     */
    public function purgeDeliveries(int $keepDays = 30): int
    {
        $this->mysql->exec("UPDATE webhook_deliveries SET payload = NULL WHERE payload IS NOT NULL AND status NOT IN ('failed', 'retrying')");
        $stmt = $this->mysql->prepare('DELETE FROM webhook_deliveries WHERE created_at < NOW() - INTERVAL ' . max(1, $keepDays) . ' DAY');
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** Exponential backoff schedule (seconds) after attempt N (1-based). The first attempt is the send itself. */
    private function backoffSeconds(int $attempt): int
    {
        $schedule = [60, 300, 1800, 7200, 21600]; // 1m, 5m, 30m, 2h, 6h
        return $schedule[min(max($attempt, 1), count($schedule)) - 1];
    }

    /** The start of an endpoint's reply for the delivery log: it can be in any encoding, the column takes UTF-8. */
    private static function storableBody(string $body): string
    {
        return mb_strcut(mb_scrub($body, 'UTF-8'), 0, 2000, 'UTF-8');
    }

    private function nextRetryTimestamp(int $attempt): string
    {
        return date('Y-m-d H:i:s', time() + $this->backoffSeconds($attempt));
    }

    /**
     * Drain failed webhook deliveries whose retry time has arrived. Intended to
     * be called by a cron worker (bin/webhook-worker.php). Re-applies the SSRF
     * guards at send time (so a deferred retry can't be exploited via DNS
     * rebinding). Returns a small summary. $maxAttempts counts the first send: six is that and a
     * retry for each of the five steps in backoffSeconds, so the 6h step is reached and an
     * endpoint down for an afternoon still gets the delivery.
     *
     * @return array{processed:int,sent:int,failed:int,abandoned:int}
     */
    public function processPendingRetries(int $maxAttempts = 6, int $batchSize = 50): array
    {
        $maxAttempts = max(1, $maxAttempts);
        $batchSize = max(1, min(500, $batchSize));

        $abandoned = $this->finishDiedAttempts($maxAttempts);

        // Candidates: failed-and-due, OR rows left 'retrying' by a crashed worker
        // whose lease (next_retry_at) has expired (self-healing).
        $stmt = $this->mysql->prepare("
            SELECT id, webhook_id, event, payload, attempt
            FROM webhook_deliveries
            WHERE status IN ('failed', 'retrying') AND attempt < " . (int) $maxAttempts . "
              AND next_retry_at IS NOT NULL AND next_retry_at <= NOW()
            ORDER BY next_retry_at ASC
            LIMIT " . (int) $batchSize . "
        ");
        $stmt->execute();
        $rows = $stmt->fetchAll();

        // Atomically claim each row before sending (lease next_retry_at into the
        // future + flip to 'retrying') so an overlapping worker run / second host
        // can't deliver the same row twice. Only the row we win (rowCount==1)
        // proceeds; retryDelivery then sets the final status/next_retry_at.
        $claim = $this->mysql->prepare("
            UPDATE webhook_deliveries
            SET status = 'retrying', next_retry_at = DATE_ADD(NOW(), INTERVAL 300 SECOND)
            WHERE id = :id AND status IN ('failed', 'retrying') AND next_retry_at <= NOW()
        ");

        $sent = 0;
        $failed = 0;
        $processed = 0;
        foreach ($rows as $row) {
            $claim->execute(['id' => $row['id']]);
            if ($claim->rowCount() !== 1) {
                continue; // another worker claimed it first
            }
            $processed++;
            $result = $this->retryDelivery($row, $maxAttempts);
            if ($result === 'success') {
                $sent++;
            } elseif ($result === 'abandoned') {
                $abandoned++;
            } else {
                $failed++;
            }
        }

        $this->recordWorkerHeartbeat();
        return ['processed' => $processed, 'sent' => $sent, 'failed' => $failed, 'abandoned' => $abandoned];
    }

    /**
     * A worker that dies mid-send on the last attempt leaves its row 'retrying' with no attempts
     * left, so the query above never picks it up again, and the row kept its copy of the answers
     * until the deliveries were purged. Once its lease is up it failed like any other last attempt.
     *
     * @return int rows finished
     */
    private function finishDiedAttempts(int $maxAttempts): int
    {
        $stmt = $this->mysql->prepare("
            SELECT id, attempt FROM webhook_deliveries
            WHERE status = 'retrying' AND attempt >= " . (int) $maxAttempts . "
              AND next_retry_at IS NOT NULL AND next_retry_at <= NOW()
        ");
        $stmt->execute();
        $finish = $this->mysql->prepare("
            UPDATE webhook_deliveries
            SET status = 'exhausted', success = 0, next_retry_at = NULL, payload = NULL,
                error_message = 'The worker stopped during the last attempt'
            WHERE id = :id AND status = 'retrying' AND next_retry_at <= NOW()
        ");
        $finished = 0;
        foreach ($stmt->fetchAll() as $row) {
            $finish->execute(['id' => $row['id']]);
            $finished += $finish->rowCount();
        }
        return $finished;
    }

    /**
     * Record that the retry worker ran (so /api/health/deep can warn when it's not scheduled).
     * Best-effort: a heartbeat write must never break the worker.
     */
    private function recordWorkerHeartbeat(): void
    {
        try {
            $this->mysql->exec("
                CREATE TABLE IF NOT EXISTS system_meta (
                    meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    meta_value TEXT NULL,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            $this->mysql->prepare("
                INSERT INTO system_meta (meta_key, meta_value, updated_at)
                VALUES ('webhook_worker_last_run', NOW(), NOW())
                ON DUPLICATE KEY UPDATE meta_value = NOW(), updated_at = NOW()
            ")->execute();
        } catch (\Throwable $e) {
            // ignore — heartbeat is non-essential
        }
    }

    /** Re-send a single stored delivery. Returns success|failed|abandoned. */
    private function retryDelivery(array $row, int $maxAttempts): string
    {
        $deliveryId = (string) $row['id'];
        $attempt = (int) $row['attempt'] + 1;

        $wStmt = $this->mysql->prepare("SELECT * FROM webhooks WHERE id = :id AND is_active = 1");
        $wStmt->execute(['id' => $row['webhook_id']]);
        $webhook = $wStmt->fetch();
        if (!$webhook) {
            $this->updateDeliveryResult($deliveryId, false, null, null, 0, 'Webhook no longer active', 'abandoned', $attempt, null);
            return 'abandoned';
        }

        $body = $row['payload'];
        if (!is_string($body) || $body === '') {
            $this->updateDeliveryResult($deliveryId, false, null, null, 0, 'No stored payload to retry', 'abandoned', $attempt, null);
            return 'abandoned';
        }

        // Record the attempt BEFORE the send. If the process dies mid-send (OOM,
        // kill, deploy restart) the counter used to stay put, the lease expired,
        // and the row was re-selected and re-sent on every pass forever — a poison
        // pill that also took down every row queued behind it.
        $this->mysql->prepare('UPDATE webhook_deliveries SET attempt = :attempt WHERE id = :id')
            ->execute(['attempt' => $attempt, 'id' => $deliveryId]);

        $start = microtime(true);
        try {
            // SSRF guards are re-applied here (not just at enqueue) to prevent a
            // DNS-rebinding TOCTOU on deferred retries.
            $ch = $this->buildDeliveryHandle($webhook, (string) $row['event'], $body, $deliveryId);
        } catch (\Throwable $e) {
            $exhausted = $attempt >= $maxAttempts;
            $this->updateDeliveryResult($deliveryId, false, null, null, 0, $e->getMessage(), $exhausted ? 'exhausted' : 'failed', $attempt, $exhausted ? null : $this->nextRetryTimestamp($attempt));
            return $exhausted ? 'abandoned' : 'failed';
        }

        $responseBody = curl_exec($ch);
        $responseStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $success = false;
        $errorMessage = null;
        if ($errno || $responseBody === false || $responseStatus === 0) {
            $errorMessage = curl_error($ch) ?: 'curl transfer failed';
        } else {
            $success = $responseStatus >= 200 && $responseStatus < 300;
            if (!$success) {
                $errorMessage = 'HTTP ' . $responseStatus;
            }
        }
        curl_close($ch);
        $durationMs = (int)((microtime(true) - $start) * 1000);

        if ($success) {
            $this->updateDeliveryResult($deliveryId, true, $responseStatus ?: null, is_string($responseBody) ? $responseBody : null, $durationMs, null, 'success', $attempt, null);
            return 'success';
        }

        // A permanent 4xx won't succeed on retry — abandon it now instead of cycling the
        // whole backoff schedule against a dead/rejecting endpoint.
        if (!$this->isRetryableStatus($responseStatus)) {
            $this->updateDeliveryResult($deliveryId, false, $responseStatus ?: null, is_string($responseBody) ? $responseBody : null, $durationMs, $errorMessage, 'abandoned', $attempt, null);
            return 'abandoned';
        }
        $exhausted = $attempt >= $maxAttempts;
        $this->updateDeliveryResult($deliveryId, false, $responseStatus ?: null, is_string($responseBody) ? $responseBody : null, $durationMs, $errorMessage, $exhausted ? 'exhausted' : 'failed', $attempt, $exhausted ? null : $this->nextRetryTimestamp($attempt));
        return $exhausted ? 'abandoned' : 'failed';
    }

    /**
     * Whether a delivery with this HTTP status is worth retrying. Transient only:
     * 0 = curl/network failure, 408 timeout, 429 rate-limited, 5xx server error. A
     * permanent 4xx (404/401/403/422…) is not retried.
     */
    private function isRetryableStatus(int $status): bool
    {
        return $status === 0 || $status === 408 || $status === 429 || $status >= 500;
    }

    /** Update an existing delivery row after a retry attempt. */
    private function updateDeliveryResult(string $id, bool $success, ?int $responseStatus, ?string $responseBody, int $durationMs, ?string $errorMessage, string $status, int $attempt, ?string $nextRetryAt): void
    {
        try {
            $stmt = $this->mysql->prepare("
                UPDATE webhook_deliveries
                SET success = :success, response_status = :rs, response_body = :rb, duration_ms = :dm,
                    error_message = :err, status = :status, attempt = :attempt, next_retry_at = :nr,
                    payload = IF(:keep = 1, payload, NULL)
                WHERE id = :id
            ");
            $stmt->execute([
                'success' => $success ? 1 : 0,
                'rs' => $responseStatus,
                'rb' => $responseBody !== null ? self::storableBody($responseBody) : null,
                'dm' => $durationMs,
                'err' => $errorMessage,
                'status' => $status,
                'attempt' => $attempt,
                'nr' => $nextRetryAt,
                'keep' => $status === 'failed' ? 1 : 0,
                'id' => $id,
            ]);
        } catch (\Exception $e) {
            $this->logger->error('Failed to update webhook delivery', ['exception' => $e->getMessage()]);
        }
    }

    private function formatWebhook(array $row): array
    {
        return [
            'id' => $row['id'],
            'formId' => $row['form_id'],
            'userId' => $row['user_id'],
            'url' => $row['url'],
            'events' => json_decode($row['events'], true) ?? [],
            'isActive' => (bool)$row['is_active'],
            'description' => $row['description'],
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }

    private function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
