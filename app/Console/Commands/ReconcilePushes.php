<?php

namespace App\Console\Commands;

use App\Domain\Sync\PushScheduler;
use Illuminate\Console\Command;

/** Safety net: any listing still owing a push (a lost dispatch, a crashed worker) is queued again. */
final class ReconcilePushes extends Command
{
    protected $signature = 'channels:reconcile';

    protected $description = 'Queue a push for every listing whose stock version is ahead of what the channel has';

    public function handle(PushScheduler $pushes): int
    {
        $this->info('queued '.$pushes->owed().' pushes');

        return self::SUCCESS;
    }
}
