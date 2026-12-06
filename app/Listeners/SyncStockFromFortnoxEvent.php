<?php

namespace App\Listeners;

use App\Events\FortnoxEventReceived;
use App\Models\ProductSku;
use App\Services\Inventory\InventorySyncRequester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Real-time stock: when Fortnox reports a stock change (or a change to the article, which can
 * change sellable stock too), that one product's stock sync is queued at once.
 *
 * Bursts are cheap: InventorySyncRequester merges requests for a product that already has a
 * pending sync. Articles that aren't linked to a product here are ignored.
 */
class SyncStockFromFortnoxEvent
{
    public const STOCK_EVENT = 'warehouse-stockbalance-changed-v1';

    public const ARTICLE_EVENTS = ['article-created-v1', 'article-updated-v1'];

    public function __construct(private readonly InventorySyncRequester $requester) {}

    public function handle(FortnoxEventReceived $received): void
    {
        $event = $received->event;
        if ($event->type !== self::STOCK_EVENT && ! in_array($event->type, self::ARTICLE_EVENTS, true)) {
            return;
        }

        $sku = $this->findProduct(self::candidates($event->entityId, $event->extra));
        if ($sku === null) {
            Log::info('Fortnox stock event for an article not linked to a product', ['type' => $event->type, 'entity' => $event->entityId]);

            return;
        }
        if (! $sku->is_active || $sku->woo_product_id === null) {
            return;
        }

        $this->requester->request($sku, ['source' => 'fortnox-event', 'fortnox_event' => $event->type]);
    }

    /**
     * Article numbers the event may refer to. Fortnox doesn't document the entity id of stock
     * events: it may be the article number alone or combined with a stock point, so every part
     * is tried, plus article fields in the payload.
     *
     * @return list<string>
     */
    public static function candidates(string $entityId, array $extra = []): array
    {
        $candidates = [];
        foreach (['articleNumber', 'ArticleNumber', 'itemId', 'article'] as $field) {
            if (isset($extra[$field]) && is_scalar($extra[$field])) {
                $candidates[] = (string) $extra[$field];
            }
        }
        $candidates[] = $entityId;
        foreach (preg_split('/[:|;,\/]/', $entityId) as $part) {
            $candidates[] = $part;
        }

        return array_values(array_unique(array_filter(array_map('trim', $candidates), fn ($c) => $c !== '')));
    }

    /** @param list<string> $candidates in order of preference */
    private function findProduct(array $candidates): ?ProductSku
    {
        if ($candidates === []) {
            return null;
        }

        $upper = array_map('mb_strtoupper', $candidates);
        $found = ProductSku::query()
            ->whereIn(DB::raw('upper(fortnox_article_number)'), $upper)
            ->get()
            ->keyBy(fn (ProductSku $s) => mb_strtoupper($s->fortnox_article_number));

        foreach ($upper as $number) {
            if ($found->has($number)) {
                return $found->get($number);
            }
        }

        return null;
    }
}
