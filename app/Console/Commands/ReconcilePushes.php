<?php

namespace App\Console\Commands;

use App\Domain\Sync\PushScheduler;
use App\Jobs\ProcessInbox;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Safety net, every minute: listings still owing a push and webhook deliveries still unprocessed after two minutes
 * (a lost dispatch, a crashed worker) are queued again. Both handlers are idempotent, so a repeat is harmless.
 */
final class ReconcilePushes extends Command
{
    protected $signature = 'channels:reconcile';

    protected $description = 'Queue owed pushes and stuck webhook deliveries again';

    public function handle(PushScheduler $pushes): int
    {
        $stuck = DB::table('inbox')->whereNull('processed_at')->where('received_at', '<', now()->subMinutes(2))->limit(1000)->pluck('id');
        $stuck->each(fn (int $id) => ProcessInbox::dispatch($id));
        $this->info('queued '.$pushes->owed().' pushes and '.$stuck->count().' stuck deliveries');

        return self::SUCCESS;
    }
}
