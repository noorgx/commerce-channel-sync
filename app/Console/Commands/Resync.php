<?php

namespace App\Console\Commands;

use App\Domain\Sync\PushScheduler;
use Illuminate\Console\Command;

/** Send every channel its full current stock, e.g. after connecting a channel or restoring a backup. */
final class Resync extends Command
{
    protected $signature = 'channels:resync';

    protected $description = 'Push the current quantity of every listing to its channel';

    public function handle(PushScheduler $pushes): int
    {
        $pushes->force();
        $this->info('all listings queued');

        return self::SUCCESS;
    }
}
