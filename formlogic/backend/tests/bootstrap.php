<?php

declare(strict_types=1);

use PHPUnit\Event\Facade;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;

require_once dirname(__DIR__).'/vendor/autoload.php';

// Streaming endpoints set a per-request wall-clock deadline. PHPUnit shares
// a process across tests, so restore the runner's budget after each request.
// On Windows a deadline left behind here also counts subsequent I/O waits.
if (PHP_SAPI === 'cli' && function_exists('set_time_limit')) {
    Facade::instance()->registerSubscriber(new class((int)ini_get('max_execution_time')) implements FinishedSubscriber {
        public function __construct(private readonly int $limit) {}

        public function notify(Finished $event): void
        {
            if ((int)ini_get('max_execution_time') !== $this->limit) {
                set_time_limit($this->limit);
            }
        }
    });
}
