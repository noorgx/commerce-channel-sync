<?php

namespace App\Domain\Channels;

/** Channel code -> gateway. Bound in AppServiceProvider; tests swap in fakes. */
final class GatewayRegistry
{
    /** @param array<string, ChannelGateway> $gateways */
    public function __construct(private readonly array $gateways) {}

    public function for(string $channelCode): ChannelGateway
    {
        return $this->gateways[$channelCode] ?? throw new \InvalidArgumentException("no gateway for channel {$channelCode}");
    }
}
