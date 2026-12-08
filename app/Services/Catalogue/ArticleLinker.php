<?php

namespace App\Services\Catalogue;

use App\Erp\ErpAdapter;
use App\Erp\ErpArticle;
use App\Models\ProductSku;
use App\Services\Inventory\InventorySyncRequester;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Links new products to Fortnox articles as they appear, so a product created after setup can be
 * ordered without pressing *Import again*. It works from both sides:
 *
 * - a new or changed WooCommerce product whose SKU is not linked yet (product webhook), and
 * - a new or changed Fortnox article (Fortnox event), matched to an unlinked product.
 *
 * The rules are the import's (ArticleMatcher): the same number ignoring case, or ignoring
 * dashes, spaces and dots. A looser match ("VC-KAF-4735" ~ "KAF4735") is only ever a suggestion
 * on the setup page, never linked here. An article already linked to a product is never used
 * twice. Once linked, the product's stock sync is queued, so its stock follows Fortnox.
 */
class ArticleLinker
{
    /** The article register is read at most this often for normalised matches. */
    public const ARTICLE_CACHE_SECONDS = 600;

    private const ARTICLE_CACHE_KEY = 'catalogue:erp-articles';

    public function __construct(private readonly InventorySyncRequester $inventory) {}

    /**
     * Link one product, if it isn't linked yet and an article fits.
     *
     * @return ?array{number: string, how: string} what it was linked to, or null
     */
    public function linkProduct(ProductSku $sku, ErpAdapter $erp): ?array
    {
        $sku->refresh();
        if ($sku->fortnox_article_number !== null || trim($sku->sku) === '') {
            return null;
        }

        // Exact number first: one cheap call, and it finds an article created a minute ago.
        $article = $erp->findArticle($sku->sku);
        $match = $article ? ArticleMatcher::match([$sku], [$article], [], $this->taken())['linked'][$sku->id] ?? null : null;

        // Then the same number written differently, against the (cached) article register.
        $match ??= ArticleMatcher::match([$sku], $this->articles($erp), [], $this->taken())['linked'][$sku->id] ?? null;

        return $match && $this->save($sku, $match['number'], $match['how'], 'product') ? $match : null;
    }

    /**
     * A Fortnox article was created or changed: link it to the one unlinked product it fits.
     * Nothing happens when a product already has it, or when it fits no product, or several.
     */
    public function linkArticle(string $number, ErpAdapter $erp): ?ProductSku
    {
        $number = trim($number);
        if ($number === '' || in_array(mb_strtoupper($number), $this->taken(upper: true), true)) {
            return null;
        }

        $normalised = ArticleMatcher::normalise($number);
        $candidates = ProductSku::whereNull('fortnox_article_number')->get()
            ->filter(fn (ProductSku $s) => ArticleMatcher::normalise($s->sku) === $normalised)
            ->values();
        if ($candidates->isEmpty()) {
            return null;
        }

        $article = $erp->findArticle($number);
        if ($article === null) {
            return null;
        }
        $this->forgetArticles(); // the register has a new or changed article

        foreach (ArticleMatcher::match($candidates, [$article], [], $this->taken())['linked'] as $id => $match) {
            $sku = $candidates->firstWhere('id', $id);

            return $this->save($sku, $match['number'], $match['how'], 'article') ? $sku->refresh() : null;
        }

        return null;
    }

    public function forgetArticles(): void
    {
        Cache::forget(self::ARTICLE_CACHE_KEY);
    }

    /** Only if still unlinked and the article still unused: two signals may race. */
    private function save(ProductSku $sku, string $number, string $how, string $from): bool
    {
        $saved = DB::transaction(function () use ($sku, $number) {
            if (ProductSku::whereRaw('upper(fortnox_article_number) = ?', [mb_strtoupper($number)])->lockForUpdate()->exists()) {
                return false;
            }

            return ProductSku::whereKey($sku->id)->whereNull('fortnox_article_number')->update(['fortnox_article_number' => $number]) === 1;
        });
        if (! $saved) {
            return false;
        }

        $sku->refresh();
        Log::info('Product linked to a Fortnox article automatically', ['sku' => $sku->sku, 'article' => $number, 'how' => $how, 'from' => $from]);
        if ($sku->is_active && $sku->woo_product_id !== null) {
            $this->inventory->request($sku, ['source' => 'auto-link', 'fortnox_article_number' => $number]);
        }

        return true;
    }

    /** @return list<string> article numbers already linked to a product */
    private function taken(bool $upper = false): array
    {
        $numbers = ProductSku::whereNotNull('fortnox_article_number')->pluck('fortnox_article_number');

        return ($upper ? $numbers->map(fn ($n) => mb_strtoupper($n)) : $numbers)->values()->all();
    }

    /** @return list<ErpArticle> */
    private function articles(ErpAdapter $erp): array
    {
        return array_map(
            fn (array $a) => new ErpArticle(...$a),
            Cache::remember(self::ARTICLE_CACHE_KEY, self::ARTICLE_CACHE_SECONDS, fn () => array_map(
                fn (ErpArticle $a) => ['number' => $a->number, 'description' => $a->description, 'ean' => $a->ean, 'active' => $a->active],
                [...$erp->pullArticles()],
            )),
        );
    }
}
