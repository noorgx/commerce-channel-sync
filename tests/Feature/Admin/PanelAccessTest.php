<?php

use App\Domain\Sync\SyncEvents;
use App\Models\Channel;
use App\Models\ChannelOrder;
use App\Models\User;
use App\Models\Variant;

// Outside the local environment Filament lets in only users the model allows. Before this, the panel answered 403
// to everyone on the production image, the seeded admin included.
it('lets an admin into the panel', function () {
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($admin)->get('/admin')->assertOk();
});

it('keeps other users out of the panel', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/admin')->assertForbidden();
});

it('renders every admin page with data in it', function (string $path) {
    $this->seed();
    $channel = Channel::where('code', 'tiktok')->firstOrFail();
    $variant = Variant::firstOrFail();
    $order = ChannelOrder::create(['channel_id' => $channel->id, 'external_id' => 'T-1', 'state' => 'reserved', 'channel_status' => 'AWAITING_SHIPMENT']);
    $order->lines()->create(['variant_id' => $variant->id, 'sku' => $variant->sku, 'quantity' => 1, 'reserved_quantity' => 1]);
    app(SyncEvents::class)->record('drift', 'Shopify shows 7, expected 10', $channel->id, $variant->id, ['channel' => 7, 'expected' => 10]);

    $this->actingAs(User::where('is_admin', true)->firstOrFail())->get(str_replace('{channel}', (string) $channel->id, $path))->assertOk();
})->with(['/admin', '/admin/channels', '/admin/channels/{channel}/edit', '/admin/stocks', '/admin/orders', '/admin/sync-events', '/admin/failed-jobs']);

it('opens Horizon to admins only', function () {
    $this->actingAs(User::factory()->create(['is_admin' => true]))->get('/horizon/dashboard')->assertOk();
    $this->actingAs(User::factory()->create())->get('/horizon/dashboard')->assertForbidden();
});
