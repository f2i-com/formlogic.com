<?php

declare(strict_types=1);

namespace FormLogic\Services\Workspace;

final class PolicyFailure extends \RuntimeException
{
    public static function check(bool $allowed, string $reason = 'not_permitted', int $status = 403): void
    {
        if (!$allowed) {
            throw new self($reason, $status);
        }
    }
}
