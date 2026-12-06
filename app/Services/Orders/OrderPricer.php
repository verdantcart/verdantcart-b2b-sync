<?php

namespace App\Services\Orders;

use App\Models\OrderLog;
use App\Models\ProductSku;
use App\Services\Pricing\PriceResolver;
use Illuminate\Support\Carbon;

/**
 * Prices the line items of a received WooCommerce order with PriceResolver's rule: the
 * customer's fixed price for the product, else their tier, else list price.
 *
 * - Fixed prices and tiers are the ones valid when the order was placed (received_at), not
 *   "now", so re-running an old order after a campaign ended gives the same result.
 * - Unknown customers (guest checkout, not in b2b_customers) pay list price.
 * - Every line must match a known SKU; otherwise the whole order is unpriceable.
 * - Woo's own charged price is kept next to ours, so differences are visible.
 * - Prices are in the shop's own VAT mode: base prices come from WooCommerce as entered, so
 *   when the shop enters prices including VAT, every price here includes VAT too, and Woo's
 *   line (always stored excluding tax) is compared with its tax added back.
 */
class OrderPricer
{
    public function __construct(private readonly PriceResolver $prices) {}

    /**
     * @return array{lines: list<array<string, mixed>>, subtotal: string, difference: string, tier: ?string, prices_include_vat: bool}
     *
     * @throws UnpriceableOrderException
     */
    public function price(OrderLog $order): array
    {
        $items = $order->woo_payload['line_items'] ?? [];
        if ($items === []) {
            throw new UnpriceableOrderException('Order has no line items.');
        }

        $customer = $order->customer;
        $at = $order->received_at ?? Carbon::now();

        $skus = $this->matchSkus($items);
        $missing = collect($items)->reject(fn (array $item, int $i) => isset($skus[$i]))
            ->map(fn (array $item) => ($item['sku'] ?? '') !== '' ? $item['sku'] : "product #{$item['product_id']}")
            ->values();

        if ($missing->isNotEmpty()) {
            throw new UnpriceableOrderException('Unknown SKU: '.$missing->implode(', ').'. Add it to the catalogue (or update the product in WooCommerce) and retry.');
        }

        $quotes = $customer?->is_active ? $this->prices->quoteMany($customer, collect($skus)->unique('id')->values(), $at) : [];
        $includesVat = $order->pricesIncludeVat();
        $subtotalCents = 0;
        $differenceCents = 0;
        $lines = [];
        foreach ($items as $i => $item) {
            $sku = $skus[$i];
            $quantity = (int) $item['quantity'];
            $quote = $quotes[$sku->sku] ?? $this->prices->quoteForTier($sku, null);
            $baseCents = PriceResolver::toCents($quote->basePrice);
            $unitCents = PriceResolver::toCents($quote->unitPrice);
            $lineCents = $unitCents * $quantity;
            $subtotalCents += $lineCents;

            $wooLine = (float) ($item['subtotal'] ?? 0) + ($includesVat ? (float) ($item['subtotal_tax'] ?? 0) : 0);
            $wooLineCents = PriceResolver::toCents(number_format($wooLine, 2, '.', ''));
            $differenceCents += $lineCents - $wooLineCents;

            $lines[] = [
                'woo_line_id' => $item['id'] ?? null,
                'sku' => $sku->sku,
                'fortnox_article_number' => $sku->fortnox_article_number,
                'name' => $item['name'] ?? $sku->name,
                'quantity' => $quantity,
                'base_price' => PriceResolver::fromCents($baseCents),
                'rule' => $quote->rule(),
                'tier' => $quote->tier?->slug,
                'discount_percent' => $quote->tier ? (string) $quote->tier->discount_percent : '0.00',
                'unit_price' => PriceResolver::fromCents($unitCents),
                'line_total' => PriceResolver::fromCents($lineCents),
                'woo_line_total' => PriceResolver::fromCents($wooLineCents),
                'difference' => PriceResolver::fromCents($lineCents - $wooLineCents),
            ];
        }

        return [
            'lines' => $lines,
            'subtotal' => PriceResolver::fromCents($subtotalCents),
            'difference' => PriceResolver::fromCents($differenceCents),
            'tier' => collect($lines)->pluck('tier')->filter()->first(),
            'prices_include_vat' => $includesVat,
        ];
    }

    /**
     * SKU text first; fall back to the Woo product/variation id (e.g. SKU renamed in Woo).
     *
     * @return array<int, ProductSku> keyed by line index
     */
    private function matchSkus(array $items): array
    {
        $bySku = ProductSku::whereIn('sku', collect($items)->pluck('sku')->filter()->all())->get()->keyBy('sku');

        $matched = [];
        foreach ($items as $i => $item) {
            $sku = $bySku[$item['sku'] ?? ''] ?? null;

            if ($sku === null && ! empty($item['product_id'])) {
                $variationId = (int) ($item['variation_id'] ?? 0) ?: null;
                $sku = ProductSku::where('woo_product_id', $item['product_id'])
                    ->where(fn ($q) => $variationId ? $q->where('woo_variation_id', $variationId) : $q->whereNull('woo_variation_id'))
                    ->first();
            }

            if ($sku !== null) {
                $matched[$i] = $sku;
            }
        }

        return $matched;
    }
}
