<?php

namespace Tests\Feature;

use App\Erp\Fortnox\Events\FortnoxEvent;
use App\Events\FortnoxEventReceived;
use App\Jobs\SyncInventory;
use App\Listeners\SyncStockFromFortnoxEvent;
use App\Models\ProductSku;
use App\Models\SyncJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class StockEventTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([SyncInventory::class]);
    }

    private function receive(string $type, string $entityId, array $extra = []): void
    {
        FortnoxEventReceived::dispatch(new FortnoxEvent('warehouse-stockbalances', 'o1', $type, 4242, $entityId, now(), $extra));
    }

    private function product(string $article, array $attributes = []): ProductSku
    {
        return ProductSku::factory()->create($attributes + ['fortnox_article_number' => $article, 'is_active' => true, 'woo_product_id' => 10]);
    }

    public function test_a_stock_change_in_fortnox_queues_a_stock_sync_for_that_product_only(): void
    {
        $coffee = $this->product('KAF3363');
        $this->product('TEA1627');

        $this->receive('warehouse-stockbalance-changed-v1', 'KAF3363');

        Queue::assertPushed(SyncInventory::class, 1);
        $job = SyncJob::sole();
        $this->assertSame([$coffee->id, SyncJob::TYPE_INVENTORY_SYNC, 'fortnox-event'], [(int) $job->syncable_id, $job->type, $job->payload['source']]);
    }

    public function test_an_article_change_also_syncs_stock(): void
    {
        $this->product('KAF3363');

        FortnoxEventReceived::dispatch(new FortnoxEvent('articles', 'o1', 'article-updated-v1', 4242, 'KAF3363', now()));

        Queue::assertPushed(SyncInventory::class, 1);
    }

    public function test_a_burst_of_events_for_one_product_becomes_one_sync(): void
    {
        $this->product('KAF3363');

        foreach (range(1, 5) as $_) {
            $this->receive('warehouse-stockbalance-changed-v1', 'KAF3363');
        }

        Queue::assertPushed(SyncInventory::class, 1);
        $this->assertSame(4, SyncJob::sole()->payload['coalesced']);
    }

    public function test_the_article_is_found_whatever_form_the_entity_id_takes(): void
    {
        $this->product('KAF3363');

        foreach (['kaf3363', 'LAGER1:KAF3363', 'KAF3363|LAGER1', 'unknown'] as $i => $entityId) {
            SyncJob::query()->delete();
            $this->receive('warehouse-stockbalance-changed-v1', $entityId);
            $this->assertSame($entityId === 'unknown' ? 0 : 1, SyncJob::count(), "entity id {$entityId}");
        }

        SyncJob::query()->delete();
        $this->receive('warehouse-stockbalance-changed-v1', 'a1b2c3', ['itemId' => 'KAF3363']);
        $this->assertSame(1, SyncJob::count(), 'article number in the payload');
    }

    public function test_unlinked_inactive_and_unrelated_events_do_nothing(): void
    {
        $this->product('OLD1', ['is_active' => false]);
        $this->product('NOWOO', ['woo_product_id' => null]);

        $this->receive('warehouse-stockbalance-changed-v1', 'NOT-LINKED');
        $this->receive('warehouse-stockbalance-changed-v1', 'OLD1');
        $this->receive('warehouse-stockbalance-changed-v1', 'NOWOO');
        FortnoxEventReceived::dispatch(new FortnoxEvent('customers', 'o1', 'customer-updated-v2', 4242, 'OLD1', now()));
        FortnoxEventReceived::dispatch(new FortnoxEvent('articles', 'o1', 'article-deleted-v1', 4242, 'OLD1', now()));

        Queue::assertNothingPushed();
        $this->assertSame(0, SyncJob::count());
    }

    public function test_candidates_cover_the_likely_entity_id_shapes(): void
    {
        $this->assertSame(['KAF1'], SyncStockFromFortnoxEvent::candidates('KAF1'));
        $this->assertSame(['LAGER:KAF1', 'LAGER', 'KAF1'], SyncStockFromFortnoxEvent::candidates('LAGER:KAF1'));
        $this->assertSame(['KAF9', 'x'], SyncStockFromFortnoxEvent::candidates('x', ['ArticleNumber' => 'KAF9']));
    }
}
