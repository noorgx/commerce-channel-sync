<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Variant extends Model
{
    use HasFactory;

    protected $guarded = [];

    public function product(): BelongsTo { return $this->belongsTo(Product::class); }

    public function stock(): HasOne { return $this->hasOne(StockLevel::class); }

    public function listings(): HasMany { return $this->hasMany(ChannelListing::class); }
}
