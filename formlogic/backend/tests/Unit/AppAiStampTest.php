<?php

declare(strict_types=1);

namespace FormLogic\Tests\Unit;

use FormLogic\Services\AppAiService;
use PHPUnit\Framework\TestCase;

/** Wallet lines, charges and app jobs are ordered by these times. */
final class AppAiStampTest extends TestCase
{
    public function testTheEndOfASecondIsNotWrittenAsItsStart(): void
    {
        $second = gmmktime(13, 18, 43, 12, 31, 2026);
        foreach ([
            '2026-12-31 13:18:43.000' => $second,
            '2026-12-31 13:18:43.050' => $second + 0.05,
            '2026-12-31 13:18:43.999' => $second + 0.9994,
            '2026-12-31 13:18:44.000' => $second + 0.9996,
        ] as $stamp => $time) {
            self::assertSame($stamp, AppAiService::stamp($time));
        }
    }

    public function testALaterTimeIsNeverWrittenAsAnEarlierOne(): void
    {
        $before = '';
        for ($i = 0; $i <= 20000; $i++) {
            $stamp = AppAiService::stamp(1798723123 + $i / 10000);
            self::assertGreaterThanOrEqual($before, $stamp);
            $before = $stamp;
        }
    }
}
