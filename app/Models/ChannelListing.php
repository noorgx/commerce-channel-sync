<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelListing extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = ['last_pushed_at' => 'datetime'];

    public function channel(): BelongsTo { return $this->belongsTo(Channel::class); }

    public function variant(): BelongsTo { return $this->belongsTo(Variant::class); }

    /** What the channel should show now: our last value plus its own order changes since. Null before the first push. */
    public function expectedChannelQty(): ?int
    {
        return $this->last_known_channel_qty === null ? null : $this->last_known_channel_qty + $this->pending_channel_delta;
    }
}
