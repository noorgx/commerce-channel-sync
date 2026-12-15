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
}
