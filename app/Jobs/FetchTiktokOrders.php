<?php

namespace App\Jobs;

use App\Domain\Channels\TiktokGateway;
use App\Domain\Orders\Mappers\TiktokOrderMapper;
use App\Domain\Orders\OrderIntake;
use App\Domain\Sync\RateLimit\Throttled;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Applies waiting TikTok order webhooks 50 at a time: one Get Order Detail call (it takes up to 50 ids) instead of one
 * per order, which matters because order fetches and inventory pushes share TikTok's QPS budget. The inbox rows are
 * the durable queue: claimed with SKIP LOCKED, marked processed only when their order is applied.
 */
final class FetchTiktokOrders implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public const BATCH = 50;

    public int $tries = 0;

    public int $maxExceptions = 5;

    public int $uniqueFor = 60;

    public function __construct()
    {
        $this->onQueue('inbound');
    }

    public function handle(TiktokGateway $tiktok, OrderIntake $intake): void
    {
        try {
            $more = DB::transaction(function () use ($tiktok, $intake) {
                $rows = DB::table('inbox')->whereIn('topic', ['tiktok:1', 'tiktok:11'])->whereNull('processed_at')
                    ->orderBy('id')->limit(self::BATCH)->lock('for update skip locked')->get(['id', 'payload']);
                if ($rows->isEmpty()) {
                    return false;
                }
                $byOrder = $rows->groupBy(fn ($r) => (string) json_decode($r->payload, true)['data']['order_id']);
                foreach ($tiktok->orderDetails($byOrder->keys()->all()) as $order) {
                    $intake->apply(TiktokOrderMapper::fromOrderDetail($order));
                    $ids = $byOrder[(string) $order['id']]->pluck('id');
                    DB::table('inbox')->whereIn('id', $ids)->update(['processed_at' => now(), 'error' => null]);
                }

                return $rows->count() === self::BATCH;
            });
        } catch (Throttled $e) {
            $this->release((int) ceil($e->retryAfterMs / 1000) + 1);

            return;
        }
        if ($more) {
            self::dispatch();   // a full batch: there may be more waiting
        }
    }
}
