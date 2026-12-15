<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncEvent extends Model
{
    const UPDATED_AT = null;

    protected $casts = ['context' => 'array'];

    public function channel(): BelongsTo { return $this->belongsTo(Channel::class); }

    public function variant(): BelongsTo { return $this->belongsTo(Variant::class); }
}
