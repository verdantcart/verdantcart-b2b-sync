<?php

namespace App\Models;

use Database\Factories\CustomerPriceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A price agreed with one customer for one product, optionally only between two dates
 * (a campaign). It wins over the customer's tier discount while it is valid.
 */
#[Fillable(['b2b_customer_id', 'product_sku_id', 'price', 'valid_from', 'valid_until', 'note'])]
class CustomerPrice extends Model
{
    /** @use HasFactory<CustomerPriceFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'valid_from' => 'datetime',
            'valid_until' => 'datetime',
        ];
    }

    /** @return BelongsTo<B2bCustomer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(B2bCustomer::class, 'b2b_customer_id');
    }

    /** @return BelongsTo<ProductSku, $this> */
    public function sku(): BelongsTo
    {
        return $this->belongsTo(ProductSku::class, 'product_sku_id');
    }

    /** Valid at the given moment: from is inclusive, until is exclusive, like tier assignments. */
    public function scopeValidAt(Builder $query, Carbon $at): void
    {
        $query->where(fn (Builder $q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $at))
            ->where(fn (Builder $q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', $at));
    }
}
