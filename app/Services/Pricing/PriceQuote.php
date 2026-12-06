<?php

namespace App\Services\Pricing;

use App\Models\B2bPriceTier;
use App\Models\CustomerPrice;

/** The price one customer pays for one SKU, and why. Money is kept as decimal strings. */
final readonly class PriceQuote
{
    public function __construct(
        public string $sku,
        public string $currency,
        public string $basePrice,
        public string $unitPrice,
        public ?B2bPriceTier $tier,
        public ?CustomerPrice $fixed = null,
    ) {}

    /** Why this is the price: 'fixed' (agreed with the customer), 'tier' or 'list'. */
    public function rule(): string
    {
        return $this->fixed ? 'fixed' : ($this->tier ? 'tier' : 'list');
    }

    public function toArray(): array
    {
        return [
            'sku' => $this->sku,
            'currency' => $this->currency,
            'base_price' => $this->basePrice,
            'unit_price' => $this->unitPrice,
            'rule' => $this->rule(),
            'tier' => $this->tier ? [
                'slug' => $this->tier->slug,
                'name' => $this->tier->name,
                'discount_percent' => $this->tier->discount_percent,
            ] : null,
            'fixed_price' => $this->fixed ? [
                'valid_from' => $this->fixed->valid_from?->toIso8601String(),
                'valid_until' => $this->fixed->valid_until?->toIso8601String(),
            ] : null,
        ];
    }
}
