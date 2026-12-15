<?php

namespace App\Console\Commands;

use App\Domain\Channels\AmazonGateway;
use App\Domain\Orders\Mappers\AmazonOrderMapper;
use App\Domain\Orders\OrderIntake;
use App\Domain\Sync\RateLimit\Throttled;
use App\Models\Channel;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Amazon has no HTTP webhooks (notifications go to SQS or EventBridge), so orders are pulled with searchOrders.
 * The cursor overlaps by 5 minutes: orders written late are not missed, and repeats are harmless (intake is idempotent).
 */
final class PollAmazonOrders extends Command
{
    protected $signature = 'channels:poll-amazon';

    protected $description = 'Pull Amazon orders changed since the last poll';

    public function handle(AmazonGateway $amazon, OrderIntake $intake): int
    {
        $channel = Channel::where('code', 'amazon')->where('enabled', true)->first();
        if ($channel === null) {
            return self::SUCCESS;
        }
        $since = ($channel->poll_cursor ? Carbon::parse($channel->poll_cursor) : now()->subDay())->subMinutes(5);
        $newest = $channel->poll_cursor ? Carbon::parse($channel->poll_cursor) : null;
        $token = null;
        $count = 0;

        try {
            do {
                $page = $amazon->searchOrders($since, $token);
                foreach ($page['orders'] as $order) {
                    $data = AmazonOrderMapper::fromSearch($order);
                    $intake->apply($data);
                    $newest = $newest === null || $data->updatedAt->gt($newest) ? $data->updatedAt : $newest;
                    $count++;
                }
                $token = $page['next'];
            } while ($token !== null);
        } catch (Throttled $e) {
            $this->warn("stopped early: {$e->getMessage()}");   // the cursor keeps what was applied; next run continues
        }

        if ($newest !== null) {
            $channel->forceFill(['poll_cursor' => $newest->utc()->format('Y-m-d H:i:s')])->save();
        }
        $this->info("applied {$count} Amazon orders");

        return self::SUCCESS;
    }
}
