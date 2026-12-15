<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChannelOrderLine extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    public function order(): BelongsTo { return $this->belongsTo(ChannelOrder::class, 'channel_order_id'); }
}
