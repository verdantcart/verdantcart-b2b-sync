<?php

namespace App\Services\Setup;

use App\Erp\ErpAdapter;
use App\Models\ProductSku;
use App\Services\Catalogue\ArticleMatcher;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Looks at the shop and Fortnox before anything is synced, and lists what will cause trouble:
 * products without a SKU, the same SKU twice, SKUs no Fortnox article matches, Fortnox
 * customers without an e-mail, and a shop in Coming soon mode. Reads only; changes nothing.
 */
class ReadinessCheck
{
    /** How many items each problem lists by name. */
    public const LIST_LIMIT = 25;

    public const OK = 'ok';

    public const WARNING = 'warning';

    public const PROBLEM = 'problem';

    /**
     * @param  null|callable(string): void  $progress
     * @return array{checked_at: string, summary: array{products: int, articles: int, customers: int}, checks: array<string, array{state: string, count: int, items: list<array>}>}
     */
    public function run(WooCommerceClient $woo, ErpAdapter $erp, ?callable $progress = null): array
    {
        $progress ??= fn () => null;
        $store = rtrim($woo->baseUrl(), '/');

        $progress('Reading products from WooCommerce');
        $products = $this->products($woo);

        $progress('Reading articles from Fortnox');
        $articles = iterator_to_array($erp->pullArticles(), false);

        $progress('Reading customers from Fortnox');
        $customers = iterator_to_array($erp->pullCustomers(), false);

        $progress('Checking the shop');
        $comingSoon = $this->comingSoon($woo, $store);

        return [
            'checked_at' => now()->toIso8601String(),
            'summary' => ['products' => count($products), 'articles' => count($articles), 'customers' => count($customers)],
            'checks' => [
                'no_sku' => $this->withoutSku($products, $store),
                'duplicate_sku' => $this->duplicateSkus($products, $store),
                'no_article' => $this->withoutArticle($products, $articles, $store),
                'customer_no_email' => $this->customersWithoutEmail($customers),
                'coming_soon' => [
                    'state' => match ($comingSoon) {
                        true => self::PROBLEM, false => self::OK, null => self::WARNING
                    },
                    'count' => $comingSoon ? 1 : 0,
                    'items' => [],
                    'fix_url' => "{$store}/wp-admin/admin.php?page=wc-settings&tab=site-visibility",
                ],
            ],
        ];
    }

    /**
     * Every simple product and every variation, as the shop sells them.
     *
     * @return list<array{id: int, edit_id: int, sku: string, name: string}>
     */
    private function products(WooCommerceClient $woo): array
    {
        $rows = [];
        foreach ($woo->paginate('products', ['status' => 'publish']) as $product) {
            if (($product['type'] ?? null) === 'variable') {
                foreach ($woo->paginate("products/{$product['id']}/variations") as $variation) {
                    $rows[] = [
                        'id' => (int) $variation['id'],
                        'edit_id' => (int) $product['id'],
                        'sku' => trim((string) ($variation['sku'] ?? '')),
                        'name' => trim(($product['name'] ?? '').' '.collect($variation['attributes'] ?? [])->pluck('option')->implode(' ')),
                    ];
                }

                continue;
            }
            $rows[] = [
                'id' => (int) $product['id'],
                'edit_id' => (int) $product['id'],
                'sku' => trim((string) ($product['sku'] ?? '')),
                'name' => (string) ($product['name'] ?? ''),
            ];
        }

        return $rows;
    }

    private function withoutSku(array $products, string $store): array
    {
        $missing = array_values(array_filter($products, fn (array $p) => $p['sku'] === ''));

        return $this->result($missing, self::PROBLEM, fn (array $p) => [
            'name' => $p['name'], 'edit_url' => $this->editUrl($store, $p['edit_id']),
        ]);
    }

    private function duplicateSkus(array $products, string $store): array
    {
        $groups = collect($products)->filter(fn (array $p) => $p['sku'] !== '')
            ->groupBy(fn (array $p) => mb_strtoupper($p['sku']))
            ->filter(fn ($group) => $group->count() > 1)
            ->values();

        return $this->result($groups->all(), self::PROBLEM, fn ($group) => [
            'sku' => $group->first()['sku'],
            'products' => $group->map(fn (array $p) => ['name' => $p['name'], 'edit_url' => $this->editUrl($store, $p['edit_id'])])->values()->all(),
        ]);
    }

    /** SKUs that would not link to a Fortnox article on import; suggestions shown where there is one. */
    private function withoutArticle(array $products, array $articles, string $store): array
    {
        $withSku = array_values(array_filter($products, fn (array $p) => $p['sku'] !== ''));
        $alreadyLinked = ProductSku::whereNotNull('fortnox_article_number')->pluck('sku')->map(fn ($s) => mb_strtoupper($s))->flip();

        $candidates = collect($withSku)->reject(fn (array $p) => $alreadyLinked->has(mb_strtoupper($p['sku'])))
            ->unique(fn (array $p) => mb_strtoupper($p['sku']))
            ->values()
            ->map(function (array $p, int $i) {
                $sku = new ProductSku(['sku' => $p['sku']]);
                $sku->id = $i + 1;

                return [$sku, $p];
            });

        $match = ArticleMatcher::match($candidates->pluck(0), $articles);
        $unmatched = $candidates->reject(fn ($pair) => isset($match['linked'][$pair[0]->id]))->values();

        $result = $this->result($unmatched->all(), self::WARNING, fn ($pair) => [
            'sku' => $pair[1]['sku'], 'name' => $pair[1]['name'],
            'suggestion' => $match['suggested'][$pair[0]->id] ?? null,
            'edit_url' => $this->editUrl($store, $pair[1]['edit_id']),
        ]);
        $result['links_automatically'] = count($match['linked']) + $alreadyLinked->count();
        $result['suggested'] = $unmatched->filter(fn ($pair) => isset($match['suggested'][$pair[0]->id]))->count();

        return $result;
    }

    private function customersWithoutEmail(array $customers): array
    {
        $missing = array_values(array_filter($customers, fn ($c) => $c->active && trim((string) $c->email) === ''));

        return $this->result($missing, self::WARNING, fn ($c) => ['number' => $c->customerNumber, 'name' => $c->name]);
    }

    /**
     * True when the shop is in Coming soon mode, false when it is live, null when it can't tell.
     * WooCommerce 9.1+ keeps it in the site-visibility settings; older shops have no such mode.
     */
    private function comingSoon(WooCommerceClient $woo, string $store): ?bool
    {
        try {
            $setting = collect($woo->get('settings/site-visibility'))->firstWhere('id', 'woocommerce_coming_soon');
            if ($setting !== null) {
                return ($setting['value'] ?? null) === 'yes';
            }
        } catch (WooCommerceException) {
            // older WooCommerce, or a key that may not read this group: look at the shop instead
        }

        try {
            $html = Http::timeout(8)->withoutRedirecting()->get($store.'/')->body();

            return str_contains($html, 'woocommerce-coming-soon') || str_contains($html, 'coming-soon-page');
        } catch (Throwable) {
            return null;
        }
    }

    private function result(array $items, string $stateIfAny, callable $describe): array
    {
        return [
            'state' => $items === [] ? self::OK : $stateIfAny,
            'count' => count($items),
            'items' => array_map($describe, array_slice($items, 0, self::LIST_LIMIT)),
        ];
    }

    private function editUrl(string $store, int $productId): string
    {
        return "{$store}/wp-admin/post.php?post={$productId}&action=edit";
    }
}
