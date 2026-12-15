<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChannelOrder extends Model
{
    protected $guarded = [];

    protected $casts = ['oversold' => 'boolean', 'placed_at' => 'datetime', 'channel_updated_at' => 'datetime'];

    public function channel(): BelongsTo { return $this->belongsTo(Channel::class); }

    public function lines(): HasMany { return $this->hasMany(ChannelOrderLine::class); }
}
