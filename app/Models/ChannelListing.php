<?php

namespace App\Models;

use Database\Factories\ChannelListingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $channel_id
 * @property int $variant_id
 * @property string|null $external_product_id
 * @property string $external_variant_id
 * @property string|null $external_location_id
 * @property string|null $product_type
 * @property int|null $last_pushed_qty
 * @property int $pushed_version
 * @property int $dirty_version
 * @property int|null $last_known_channel_qty
 * @property int $pending_channel_delta
 * @property-read Channel $channel
 * @property-read Variant $variant
 */
class ChannelListing extends Model
{
    /** @use HasFactory<ChannelListingFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $casts = ['last_pushed_at' => 'datetime'];

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    /** What the channel should show now: our last value plus its own order changes since. Null before the first push. */
    public function expectedChannelQty(): ?int
    {
        return $this->last_known_channel_qty === null ? null : $this->last_known_channel_qty + $this->pending_channel_delta;
    }
}
