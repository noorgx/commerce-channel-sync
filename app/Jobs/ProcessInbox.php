<?php

namespace App\Jobs;

use App\Domain\Inbound\InboxRouter;
use App\Domain\Sync\RateLimit\Throttled;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Process one stored webhook delivery. A delivery marked processed is never processed again. */
final class ProcessInbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 5;

    public function __construct(public readonly int $inboxId)
    {
        $this->onQueue('inbound');
    }

    public function handle(InboxRouter $router): void
    {
        $row = DB::table('inbox')->where('id', $this->inboxId)->first();
        if ($row === null || $row->processed_at !== null) {
            return;
        }
        try {
            $done = $router->route($row->topic, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
        } catch (Throttled $e) {
            $this->release((int) ceil($e->retryAfterMs / 1000) + 1);   // e.g. TikTok order detail fetch hit the QPS cap

            return;
        } catch (\Throwable $e) {
            DB::table('inbox')->where('id', $this->inboxId)->update(['error' => mb_substr($e->getMessage(), 0, 250)]);
            throw $e;
        }
        if ($done) {
            DB::table('inbox')->where('id', $this->inboxId)->update(['processed_at' => now(), 'error' => null]);
        }
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }
}
