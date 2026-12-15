<?php

namespace App\Models;

use Database\Factories\VariantFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $product_id
 * @property string $sku
 * @property string $title
 * @property-read StockLevel|null $stock
 * @property-read Product $product
 * @property-read Collection<int, ChannelListing> $listings
 */
class Variant extends Model
{
    /** @use HasFactory<VariantFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return HasOne<StockLevel, $this> */
    public function stock(): HasOne
    {
        return $this->hasOne(StockLevel::class);
    }

    /** @return HasMany<ChannelListing, $this> */
    public function listings(): HasMany
    {
        return $this->hasMany(ChannelListing::class);
    }
}
