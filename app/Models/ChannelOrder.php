<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $channel_id
 * @property string $external_id
 * @property string $state
 * @property string $channel_status
 * @property bool $oversold
 * @property Carbon|null $placed_at
 * @property Carbon|null $channel_updated_at
 * @property-read Channel $channel
 */
class ChannelOrder extends Model
{
    protected $guarded = [];

    protected $casts = ['oversold' => 'boolean', 'placed_at' => 'datetime', 'channel_updated_at' => 'datetime'];

    /** @return BelongsTo<Channel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /** @return HasMany<ChannelOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ChannelOrderLine::class);
    }
}
