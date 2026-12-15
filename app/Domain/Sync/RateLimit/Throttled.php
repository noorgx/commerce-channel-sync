<?php

namespace App\Domain\Sync\RateLimit;

/**
 * A call was not made, or was refused, because of a rate limit. Not a failure: the job waits and tries again,
 * and it does not use up one of its retries.
 */
final class Throttled extends \RuntimeException
{
    public function __construct(public readonly string $channel, public readonly int $retryAfterMs, string $why)
    {
        parent::__construct("{$channel} throttled: {$why} (retry in {$retryAfterMs} ms)");
    }
}
