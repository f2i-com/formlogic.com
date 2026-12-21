<?php

declare(strict_types=1);

namespace FormLogic\Services;

/** Internal failure class. Never propagate an app response, submitted fields or a sandbox token. */
final class MarketplaceDemoFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The sandbox could not prepare a verified preview.', 503);
    }
}
