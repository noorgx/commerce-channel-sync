<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $channel_order_id
 * @property int|null $variant_id
 * @property string $sku
 * @property int $quantity
 * @property int $reserved_quantity
 */
class ChannelOrderLine extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    /** @return BelongsTo<ChannelOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ChannelOrder::class, 'channel_order_id');
    }
}
