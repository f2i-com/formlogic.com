<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

/** One heartbeat per worker host. Aggregate queue counts never expose job or owner IDs. */
final class SuiteWorkerHealth
{
    public function __construct(private SuiteStore $store, private string $storage) {}

    public static function configuration(): array
    {
        return [
            'release'=>SuiteCatalogue::release()['revision'],
            'catalogue'=>SuiteCatalogue::DIGEST,
            'pins'=>SuitePackage::DIGEST,
            'adapters'=>SuiteRoutes::releaseDigest(),
            'rollout'=>SuiteRollout::mode(),
            'discovery'=>SuiteFlags::discover(),
            'install'=>SuiteFlags::install(),
            'delivery'=>SuiteFlags::delivery(),
        ];
    }

    private function path(): string
    {
        return $this->storage.'/suite-worker.json';
    }

    /** Write only after successful execution, including an idle pass. */
    public function heartbeat(int $steps): void
    {
        $beat = SuiteStore::json(['finishedAt'=>time(),'steps'=>$steps,'configuration'=>self::configuration()]);
        $tmp = $this->path().'.'.bin2hex(random_bytes(8));
        try {
            if (file_put_contents($tmp,$beat,LOCK_EX)!==strlen($beat) || !chmod($tmp,0600) || !rename($tmp,$this->path())) {
                throw new SuiteFailure('worker_heartbeat_failed',503);
            }
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }

    public function status(): array
    {
        $now = time();
        $counts = $this->store->one("SELECT
            COUNT(CASE WHEN j.state='queued' THEN 1 END) queued,
            COUNT(CASE WHEN j.state='running' THEN 1 END) running,
            COUNT(CASE WHEN j.state='running' AND j.lease_until<=? THEN 1 END) expiredLeases,
            COUNT(CASE WHEN j.state='retry_wait' THEN 1 END) retryWait,
            COUNT(CASE WHEN j.state IN ('needs_attention','failed') THEN 1 END) attention,
            COUNT(CASE WHEN j.cancel_requested=1 THEN 1 END) withdrawals,
            MIN(CASE WHEN j.state IN ('queued','retry_wait') THEN j.created_at END) oldest
            FROM suite_jobs j WHERE j.active_target IS NOT NULL",[$now]);
        $steps = $this->store->one("SELECT SUM(GREATEST(st.attempts-1,0)) retries,
            COUNT(CASE WHEN st.step_key='home' AND st.state IN ('retry_wait','needs_attention','failed')
                THEN 1 END) publishFailures
            FROM suite_jobs j JOIN suite_steps st ON j.id=st.job_id WHERE j.active_target IS NOT NULL");
        $oldest = $counts['oldest'];
        unset($counts['oldest']);
        $queue = array_map('intval',$counts+$steps);
        $queue['oldestQueuedSeconds'] = $oldest===null ? null : max(0,$now-(int)$oldest);
        $beat = is_file($this->path()) ? json_decode((string)file_get_contents($this->path()),true,8) : null;
        $age = is_int($beat['finishedAt'] ?? null) ? $now-$beat['finishedAt'] : null;
        $config = self::configuration();
        $alerts = [];
        if (!$config['install'] || $config['rollout']==='paused') $alerts[] = 'installation_paused';
        if ($config['rollout']==='invalid') $alerts[] = 'invalid_rollout';
        if ($age===null || $age<0 || $age>300) $alerts[] = 'stale_heartbeat';
        if ($age!==null && $config!=($beat['configuration'] ?? null)) $alerts[] = 'worker_configuration_changed';
        if ($queue['expiredLeases']) $alerts[] = 'lease_expired';
        if ($queue['oldestQueuedSeconds']>300) $alerts[] = 'queue_delayed';
        if ($queue['attention']) $alerts[] = 'jobs_need_attention';
        if ($queue['publishFailures']) $alerts[] = 'publication_failed';
        return ['configuration'=>$config,'heartbeatAgeSeconds'=>$age,'queue'=>$queue,'alerts'=>$alerts];
    }
}
