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
 * the durable queue: claimed for 2 minutes with SKIP LOCKED, marked processed only when their order is applied.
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
        // Claim up to 50 rows in a short transaction. Orders are then applied one transaction each: holding 50 orders'
        // stock locks in one transaction deadlocked with single-order intake under load.
        $rows = DB::transaction(function () {
            $rows = DB::table('inbox')->whereIn('topic', ['tiktok:1', 'tiktok:11'])->whereNull('processed_at')
                ->where(fn ($q) => $q->whereNull('claimed_until')->orWhere('claimed_until', '<', now()))
                ->orderBy('id')->limit(self::BATCH)->lock('for update skip locked')->get(['id', 'payload']);
            DB::table('inbox')->whereIn('id', $rows->pluck('id'))->update(['claimed_until' => now()->addMinutes(2)]);

            return $rows;
        });
        if ($rows->isEmpty()) {
            return;
        }
        $byOrder = $rows->groupBy(fn ($r) => (string) json_decode($r->payload, true)['data']['order_id']);
        try {
            $orders = $tiktok->orderDetails($byOrder->keys()->all());
        } catch (Throttled $e) {
            DB::table('inbox')->whereIn('id', $rows->pluck('id'))->update(['claimed_until' => null]);
            $this->release((int) ceil($e->retryAfterMs / 1000) + 1);

            return;
        }
        foreach ($orders as $order) {
            $intake->apply(TiktokOrderMapper::fromOrderDetail($order));
            DB::table('inbox')->whereIn('id', $byOrder[(string) $order['id']]->pluck('id'))->update(['processed_at' => now(), 'error' => null]);
        }
        $more = $rows->count() === self::BATCH;
        if ($more) {
            self::dispatch();   // a full batch: there may be more waiting
        }
    }
}
