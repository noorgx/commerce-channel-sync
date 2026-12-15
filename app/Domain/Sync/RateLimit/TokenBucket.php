<?php

namespace App\Domain\Sync\RateLimit;

use Illuminate\Support\Facades\Redis;

/**
 * Token bucket shared by every worker, kept in Redis and changed only by Lua scripts (atomic).
 * Amazon usage plans and TikTok QPS limits are plain buckets with cost 1. Shopify's GraphQL limit is the same bucket
 * measured in query-cost points: take the requested cost first, then correct it from the response.
 */
final class TokenBucket
{
    // KEYS[1] bucket. ARGV: capacity, refill per second, cost. Returns {granted 0|1, wait ms when not granted}.
    private const TAKE = <<<'LUA'
local capacity = tonumber(ARGV[1])
local rate = tonumber(ARGV[2])
local cost = tonumber(ARGV[3])
local t = redis.call('TIME')
local now = t[1] * 1000 + math.floor(t[2] / 1000)
local state = redis.call('HMGET', KEYS[1], 'tokens', 'at')
local tokens = tonumber(state[1]) or capacity
local at = tonumber(state[2]) or now
tokens = math.min(capacity, tokens + (now - at) * rate / 1000)
local granted = 0
local wait = 0
if tokens >= cost then
  tokens = tokens - cost
  granted = 1
else
  wait = math.ceil((cost - tokens) * 1000 / rate)
end
redis.call('HSET', KEYS[1], 'tokens', tokens, 'at', now)
redis.call('PEXPIRE', KEYS[1], math.ceil(capacity * 1000 / rate) + 60000)
return {granted, wait}
LUA;

    // Set the level the provider reports (Shopify throttleStatus.currentlyAvailable): the server is the truth.
    private const SET = <<<'LUA'
local t = redis.call('TIME')
local now = t[1] * 1000 + math.floor(t[2] / 1000)
redis.call('HSET', KEYS[1], 'tokens', math.min(tonumber(ARGV[1]), tonumber(ARGV[2])), 'at', now)
redis.call('PEXPIRE', KEYS[1], tonumber(ARGV[3]))
return 1
LUA;

    public function __construct(
        public readonly string $key,
        public readonly float $capacity,
        public readonly float $refillPerSecond,
    ) {}

    /** Take $cost tokens if available. Returns 0 when granted, otherwise milliseconds until they will be. */
    public function take(float $cost = 1): int
    {
        if ($cost > $this->capacity) {
            throw new \InvalidArgumentException("cost {$cost} can never fit in a bucket of {$this->capacity}");
        }
        [$granted, $wait] = Redis::eval(self::TAKE, 1, $this->redisKey(), $this->capacity, $this->refillPerSecond, $cost);

        return (int) $granted === 1 ? 0 : (int) $wait;
    }

    /** Overwrite the level with what the provider says is left. */
    public function setAvailable(float $available): void
    {
        $ttlMs = (int) ceil($this->capacity * 1000 / $this->refillPerSecond) + 60000;
        Redis::eval(self::SET, 1, $this->redisKey(), $available, $this->capacity, $ttlMs);
    }

    public function level(): float
    {
        $tokens = Redis::hget($this->redisKey(), 'tokens');

        return is_numeric($tokens) ? (float) $tokens : $this->capacity;   // missing field: hget returns false, not null
    }

    private function redisKey(): string
    {
        return 'ratelimit:'.$this->key;
    }
}
