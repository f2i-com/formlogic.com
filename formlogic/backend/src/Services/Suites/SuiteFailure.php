<?php
declare(strict_types=1);
namespace FormLogic\Services\Suites;

final class SuiteFailure extends \RuntimeException
{
    public function __construct(string $reason, int $status = 422)
    {
        parent::__construct($reason, $status);
    }

    public static function check(mixed $condition, string $reason, int $status = 422): void
    {
        if (!$condition) throw new self($reason, $status);
    }
}
