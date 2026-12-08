<?php

namespace App\Listeners;

use App\Events\FortnoxEventReceived;
use App\Jobs\LinkFortnoxArticle;
use App\Models\ProductSku;
use App\Services\Catalogue\ArticleMatcher;
use Illuminate\Support\Facades\DB;

/**
 * A new or changed Fortnox article may be the one a product in the shop is waiting for. Only
 * queued when some product is still unlinked and fits the number, so the listener does no
 * Fortnox calls of its own and ordinary article edits cost one database query.
 */
class LinkNewFortnoxArticle
{
    public function handle(FortnoxEventReceived $received): void
    {
        $event = $received->event;
        if (! in_array($event->type, SyncStockFromFortnoxEvent::ARTICLE_EVENTS, true)) {
            return;
        }

        $number = trim($event->entityId);
        if ($number === '' || ProductSku::where(DB::raw('upper(fortnox_article_number)'), mb_strtoupper($number))->exists()) {
            return; // already linked: the stock listener handles it
        }

        $normalised = ArticleMatcher::normalise($number);
        $fits = ProductSku::whereNull('fortnox_article_number')->pluck('sku')
            ->contains(fn (string $sku) => ArticleMatcher::normalise($sku) === $normalised);

        if ($fits) {
            LinkFortnoxArticle::dispatch($number);
        }
    }
}
