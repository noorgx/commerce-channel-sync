<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockLevel extends Model
{
    protected $primaryKey = 'variant_id';

    public $incrementing = false;

    const CREATED_AT = null;

    protected $guarded = [];

    protected $casts = ['on_hand' => 'integer', 'reserved' => 'integer', 'version' => 'integer'];

    public function variant(): BelongsTo { return $this->belongsTo(Variant::class); }

    public function available(): int { return $this->on_hand - $this->reserved; }
}
