<?php

use App\Jobs\ProcessInbox;
use App\Models\Channel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

it('queues again any webhook delivery still unprocessed after two minutes, so a lost job cannot lose an order', function () {
    Queue::fake();
    $channel = Channel::factory()->create(['code' => 'tiktok']);
    $row = fn (string $id, $received, $processed = null) => DB::table('inbox')->insertGetId(['channel_id' => $channel->id, 'delivery_id' => $id,
        'topic' => 'tiktok:1', 'payload' => '{}', 'received_at' => $received, 'processed_at' => $processed]);
    $stale = $row('old', now()->subMinutes(5));
    $row('fresh', now()->subSeconds(20));                       // still within normal processing time
    $row('done', now()->subMinutes(5), now()->subMinutes(4));

    $this->artisan('channels:reconcile')->assertSuccessful();

    Queue::assertPushed(ProcessInbox::class, 1);
    Queue::assertPushed(ProcessInbox::class, fn ($job) => $job->inboxId === $stale);
});
