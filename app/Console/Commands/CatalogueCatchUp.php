<?php

namespace App\Console\Commands;

use App\Erp\ErpAdapter;
use App\Erp\ErpException;
use App\Models\AppSetting;
use App\Models\ProductSku;
use App\Services\Catalogue\ArticleLinker;
use App\Services\Inventory\InventorySyncRequester;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The nightly safety net behind real-time events: whatever the listener missed (it was stopped
 * for more than Fortnox's 14 days of replay, the login was lost, a webhook never arrived) is
 * caught up here. Unlinked products are matched to articles once more, and every linked
 * product's stock is synced again. Stock syncs merge with any already waiting, so running it
 * twice is harmless.
 */
#[Signature('catalogue:catch-up')]
#[Description('Link new products and re-sync all stock from the ERP (runs every night)')]
class CatalogueCatchUp extends Command
{
    public const LAST_RUN = 'catalogue.catch_up';

    public function handle(ArticleLinker $linker, ErpAdapter $erp, InventorySyncRequester $inventory): int
    {
        $linked = 0;
        try {
            $linker->forgetArticles(); // read the register fresh once
            ProductSku::whereNull('fortnox_article_number')->where('is_active', true)->orderBy('id')
                ->each(function (ProductSku $sku) use ($linker, $erp, &$linked) {
                    $linked += $linker->linkProduct($sku, $erp) ? 1 : 0;
                });
        } catch (ErpException $e) {
            // Not connected, or the login is lost: setup step 3 says so. Stock syncs would fail too.
            $this->components->error($e->getMessage());
            Log::warning('Nightly catch-up could not reach the ERP', ['error' => $e->getMessage()]);
            AppSetting::write(self::LAST_RUN, ['at' => now()->toIso8601String(), 'error' => $e->getMessage()]);

            return self::FAILURE;
        }

        $synced = 0;
        ProductSku::whereNotNull('fortnox_article_number')->where('is_active', true)->whereNotNull('woo_product_id')
            ->chunkById(200, function ($skus) use ($inventory, &$synced) {
                foreach ($skus as $sku) {
                    $inventory->request($sku, ['source' => 'catch-up']);
                    $synced++;
                }
            });

        AppSetting::write(self::LAST_RUN, ['at' => now()->toIso8601String(), 'linked' => $linked, 'stock_syncs' => $synced, 'error' => null]);
        $this->components->info("{$linked} ".str('product')->plural($linked)." linked, {$synced} stock ".str('sync')->plural($synced).' queued.');

        return self::SUCCESS;
    }
}
