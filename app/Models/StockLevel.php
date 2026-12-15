<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $variant_id
 * @property int $on_hand
 * @property int $reserved
 * @property int $version
 * @property-read Variant $variant
 */
class StockLevel extends Model
{
    protected $primaryKey = 'variant_id';

    public $incrementing = false;

    const CREATED_AT = null;

    protected $guarded = [];

    protected $casts = ['on_hand' => 'integer', 'reserved' => 'integer', 'version' => 'integer'];

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    public function available(): int
    {
        return $this->on_hand - $this->reserved;
    }
}
