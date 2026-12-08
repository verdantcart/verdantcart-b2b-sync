<?php

namespace App\Jobs;

use App\Erp\ErpAdapter;
use App\Erp\ErpException;
use App\Models\ProductSku;
use App\Services\Catalogue\ArticleLinker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * A new or changed WooCommerce product isn't linked to a Fortnox article yet: look for one.
 * Queued from the product webhook so the webhook answers at once; a Fortnox outage is retried.
 */
class LinkProductToArticle implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $productSkuId)
    {
        $this->onQueue('default');
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ArticleLinker $linker, ErpAdapter $erp): void
    {
        $sku = ProductSku::find($this->productSkuId);
        if ($sku === null || $sku->fortnox_article_number !== null) {
            return;
        }

        try {
            $linker->linkProduct($sku, $erp);
        } catch (ErpException $e) {
            if ($e->retryable) {
                throw $e;
            }
            // Not connected to Fortnox yet, or a missing licence: the setup page lists the product.
            Log::info('Could not look for a Fortnox article for a new product', ['sku' => $sku->sku, 'reason' => $e->getMessage()]);
        }
    }
}
