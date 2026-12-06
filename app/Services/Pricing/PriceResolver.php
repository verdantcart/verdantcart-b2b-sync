<?php

namespace App\Services\Pricing;

use App\Models\B2bCustomer;
use App\Models\B2bPriceTier;
use App\Models\CustomerPrice;
use App\Models\ProductSku;
use Illuminate\Support\Carbon;

/**
 * The one price rule, used by the shop (price API), orders and the admin pages:
 *
 * 1. A fixed price agreed with the customer for the product, valid at the moment, wins.
 *    Several valid ones: the one that started latest (undated counts as earliest).
 * 2. Otherwise base price × (1 − discount of the customer's best tier). "Best tier" = the
 *    active tier with the highest priority (ties: biggest discount) valid at the moment.
 * 3. Otherwise the base price. Inactive customers always get the base price.
 *
 * Maths is done in integer öre/cents with half-up rounding, never in floats.
 */
class PriceResolver
{
    public function quote(B2bCustomer $customer, ProductSku $sku, ?Carbon $at = null): PriceQuote
    {
        return $this->quoteMany($customer, [$sku], $at)[$sku->sku];
    }

    /**
     * Quote many SKUs for one customer with one tier lookup and one fixed-price lookup.
     *
     * @param  iterable<ProductSku>  $skus
     * @return array<string, PriceQuote> keyed by SKU
     */
    public function quoteMany(B2bCustomer $customer, iterable $skus, ?Carbon $at = null): array
    {
        $at ??= now();

        return $this->quoteManyWithTier($customer, $skus, $at, $customer->is_active ? $this->effectiveTier($customer, $at) : null);
    }

    /**
     * quoteMany() with the tier already looked up (callers that also show the tier).
     *
     * @param  iterable<ProductSku>  $skus
     * @return array<string, PriceQuote> keyed by SKU
     */
    public function quoteManyWithTier(B2bCustomer $customer, iterable $skus, Carbon $at, ?B2bPriceTier $tier): array
    {
        $skus = collect($skus);
        $tier = $customer->is_active ? $tier : null;
        $fixed = $customer->is_active ? $this->fixedPrices($customer, $skus->pluck('id')->all(), $at) : [];

        $quotes = [];
        foreach ($skus as $sku) {
            $quotes[$sku->sku] = $this->quoteForTier($sku, $tier, $fixed[$sku->id] ?? null);
        }

        return $quotes;
    }

    /** Price one SKU with an already-resolved tier and fixed price (null, null = list price). */
    public function quoteForTier(ProductSku $sku, ?B2bPriceTier $tier, ?CustomerPrice $fixed = null): PriceQuote
    {
        $baseCents = self::toCents($sku->base_price);

        $unitCents = match (true) {
            $fixed !== null => self::toCents($fixed->price),
            $tier !== null => self::applyDiscount($baseCents, (string) $tier->discount_percent),
            default => $baseCents,
        };

        return new PriceQuote(
            sku: $sku->sku,
            currency: $sku->currency,
            basePrice: self::fromCents($baseCents),
            unitPrice: self::fromCents($unitCents),
            tier: $fixed ? null : $tier,
            fixed: $fixed,
        );
    }

    /**
     * The fixed prices valid at the moment for these SKUs, one per SKU.
     *
     * @param  list<int>  $skuIds
     * @return array<int, CustomerPrice> keyed by product_sku_id
     */
    public function fixedPrices(B2bCustomer $customer, array $skuIds, Carbon $at): array
    {
        if ($skuIds === []) {
            return [];
        }

        return CustomerPrice::where('b2b_customer_id', $customer->id)
            ->whereIn('product_sku_id', $skuIds)
            ->validAt($at)
            ->get()
            ->sortBy([
                [fn (CustomerPrice $a, CustomerPrice $b) => ($b->valid_from?->getTimestamp() ?? PHP_INT_MIN) <=> ($a->valid_from?->getTimestamp() ?? PHP_INT_MIN)],
                ['id', 'desc'],
            ])
            ->unique('product_sku_id')
            ->keyBy('product_sku_id')
            ->all();
    }

    /**
     * The same rule as effectiveTier(), applied to tiers already loaded with their pivot
     * (customer lists show the tier for many customers without one query each).
     *
     * @param  iterable<B2bPriceTier>  $tiers  loaded through B2bCustomer::priceTiers()
     */
    public static function pickTier(iterable $tiers, Carbon $at): ?B2bPriceTier
    {
        return collect($tiers)
            ->filter(fn (B2bPriceTier $t) => $t->is_active
                && ($t->pivot->valid_from === null || Carbon::parse($t->pivot->valid_from)->lte($at))
                && ($t->pivot->valid_until === null || Carbon::parse($t->pivot->valid_until)->gt($at)))
            ->sortBy([['priority', 'desc'], [fn (B2bPriceTier $a, B2bPriceTier $b) => PriceResolver::toCents($b->discount_percent) <=> PriceResolver::toCents($a->discount_percent)]])
            ->first();
    }

    public function effectiveTier(B2bCustomer $customer, Carbon $at): ?B2bPriceTier
    {
        return $customer->priceTiers()
            ->where('b2b_price_tiers.is_active', true)
            ->where(fn ($q) => $q->whereNull('b2b_customer_tier_assignments.valid_from')
                ->orWhere('b2b_customer_tier_assignments.valid_from', '<=', $at))
            ->where(fn ($q) => $q->whereNull('b2b_customer_tier_assignments.valid_until')
                ->orWhere('b2b_customer_tier_assignments.valid_until', '>', $at))
            ->orderByDesc('b2b_price_tiers.priority')
            ->orderByDesc('b2b_price_tiers.discount_percent')
            ->first();
    }

    /** "1431.59" → 143159. Accepts up to 2 decimals, as stored in decimal(12,2). */
    public static function toCents(string|int|float $amount): int
    {
        [$whole, $fraction] = array_pad(explode('.', (string) $amount, 2), 2, '0');
        $sign = str_starts_with($whole, '-') ? -1 : 1;

        return $sign * (abs((int) $whole) * 100 + (int) str_pad(substr($fraction, 0, 2), 2, '0'));
    }

    public static function fromCents(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign.intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Discount "12.50" % = 1250 basis points; result rounded half-up to whole cents. */
    public static function applyDiscount(int $cents, string $discountPercent): int
    {
        $basisPoints = self::toCents($discountPercent); // same 2-decimal parsing

        return intdiv($cents * (10000 - $basisPoints) + 5000, 10000);
    }
}
