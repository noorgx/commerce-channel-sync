<?php

namespace App\Domain\Channels;

final readonly class PushResult
{
    private function __construct(public PushOutcome $outcome, public ?int $channelQuantity = null, public ?string $reason = null) {}

    public static function applied(int $quantity): self
    {
        return new self(PushOutcome::Applied, $quantity);
    }

    /** The channel's value was not what we expected: someone changed it there (Shopify compare-and-swap). */
    public static function stale(?int $current): self
    {
        return new self(PushOutcome::Stale, $current);
    }

    public static function rejected(string $reason): self
    {
        return new self(PushOutcome::Rejected, null, $reason);
    }
}
