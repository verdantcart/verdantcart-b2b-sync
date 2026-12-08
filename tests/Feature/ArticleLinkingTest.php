<?php

namespace Tests\Feature;

use App\Erp\ErpAdapter;
use App\Erp\ErpArticle;
use App\Erp\ErpException;
use App\Erp\FakeErpAdapter;
use App\Erp\Fortnox\Events\FortnoxEvent;
use App\Erp\Fortnox\FortnoxAdapter;
use App\Erp\Fortnox\FortnoxClient;
use App\Events\FortnoxEventReceived;
use App\Jobs\LinkFortnoxArticle;
use App\Jobs\LinkProductToArticle;
use App\Jobs\SyncInventory;
use App\Jobs\SyncOrderToErp;
use App\Models\B2bCustomer;
use App\Models\OrderLog;
use App\Models\ProductSku;
use App\Models\SyncJob;
use App\Services\Catalogue\ArticleLinker;
use App\Services\WooCommerce\Webhooks\OrderCreatedHandler;
use App\Services\WooCommerce\Webhooks\ProductUpdatedHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/** New products link themselves to Fortnox articles, from either side, without *Import again*. */
class ArticleLinkingTest extends TestCase
{
    use RefreshDatabase;

    /** A Fortnox with these articles, counting how often the whole register is read. */
    private function erp(array $numbers): FakeErpAdapter
    {
        $erp = new class extends FakeErpAdapter
        {
            /** @var list<ErpArticle> */
            public array $articles = [];

            public int $registerReads = 0;

            public array $pushed = [];

            public function __construct() {}

            public function pullArticles(): iterable
            {
                $this->registerReads++;

                return $this->articles;
            }

            public function findArticle(string $number): ?ErpArticle
            {
                foreach ($this->articles as $article) {
                    if (mb_strtoupper($article->number) === mb_strtoupper($number)) {
                        return $article;
                    }
                }

                return null;
            }

            public function pushOrder(OrderLog $order): string
            {
                $numbers = array_column($order->priced_lines, 'fortnox_article_number');
                if (in_array(null, $numbers, true)) {
                    throw new ErpException('A line has no Fortnox article number.'); // as Fortnox would
                }
                $this->pushed[] = $numbers;

                return '77';
            }
        };
        $erp->articles = array_map(fn ($n) => is_string($n) ? new ErpArticle($n) : $n, $numbers);
        $this->app->instance(ErpAdapter::class, $erp);

        return $erp;
    }

    /** A product as WooCommerce's product webhook sends it. */
    private function wooProduct(string $sku, int $id = 501): array
    {
        $product = json_decode(file_get_contents(base_path('tests/Fixtures/woocommerce/product-updated.json')), true);

        return array_merge($product, ['id' => $id, 'sku' => $sku, 'name' => "Product {$sku}", 'type' => 'simple', 'parent_id' => 0, 'status' => 'publish']);
    }

    // --- From WooCommerce -------------------------------------------------------------------

    public function test_a_new_product_with_the_article_number_as_sku_is_linked_and_its_stock_synced(): void
    {
        Queue::fake([SyncInventory::class]);
        $erp = $this->erp(['KAF5001']);

        app(ProductUpdatedHandler::class)->handle($this->wooProduct('kaf5001'));

        $sku = ProductSku::where('sku', 'kaf5001')->sole();
        $this->assertSame('KAF5001', $sku->fortnox_article_number);
        $this->assertSame(0, $erp->registerReads, 'an exact number needs one lookup, not the whole register');
        Queue::assertPushed(SyncInventory::class);
    }

    public function test_the_same_number_written_differently_is_linked_but_a_loose_match_is_left_to_a_person(): void
    {
        $erp = $this->erp(['VCKAF5002', 'KAF5003']);

        app(ProductUpdatedHandler::class)->handle($this->wooProduct('VC-KAF-5002', 501));
        app(ProductUpdatedHandler::class)->handle($this->wooProduct('VC-KAF-5003', 502));

        $this->assertSame('VCKAF5002', ProductSku::where('sku', 'VC-KAF-5002')->value('fortnox_article_number'));
        $this->assertNull(ProductSku::where('sku', 'VC-KAF-5003')->value('fortnox_article_number'), 'only a suggestion on the setup page');
        $this->assertSame(1, $erp->registerReads, 'the register is cached between products');
    }

    public function test_an_article_already_linked_to_another_product_is_not_used_twice(): void
    {
        $this->erp(['KAF5004']);
        ProductSku::factory()->create(['sku' => 'OLD-1', 'fortnox_article_number' => 'KAF5004']);

        app(ProductUpdatedHandler::class)->handle($this->wooProduct('KAF5004'));

        $this->assertNull(ProductSku::where('sku', 'KAF5004')->value('fortnox_article_number'));
    }

    public function test_an_updated_product_that_is_already_linked_is_left_alone(): void
    {
        Queue::fake([LinkProductToArticle::class, SyncInventory::class]);
        ProductSku::factory()->create(['sku' => 'KAF5005', 'woo_product_id' => 501, 'fortnox_article_number' => 'KAF5005']);

        app(ProductUpdatedHandler::class)->handle($this->wooProduct('KAF5005'));

        Queue::assertNotPushed(LinkProductToArticle::class);
    }

    public function test_fortnox_being_unreachable_is_retried_and_not_being_connected_is_not(): void
    {
        $sku = ProductSku::factory()->create(['sku' => 'KAF5006', 'fortnox_article_number' => null]);
        $erp = Mockery::mock(FakeErpAdapter::class)->makePartial();

        $erp->shouldReceive('findArticle')->once()->andThrow(new ErpException('Fortnox is not connected.'));
        (new LinkProductToArticle($sku->id))->handle(app(ArticleLinker::class), $erp);
        $this->assertNull($sku->fresh()->fortnox_article_number);

        $erp->shouldReceive('findArticle')->once()->andThrow(new ErpException('Fortnox answered 503.', retryable: true));
        $this->expectException(ErpException::class);
        (new LinkProductToArticle($sku->id))->handle(app(ArticleLinker::class), $erp);
    }

    // --- From Fortnox -----------------------------------------------------------------------

    private function articleEvent(string $number, string $type = 'article-created-v1'): void
    {
        FortnoxEventReceived::dispatch(new FortnoxEvent('articles', 'o1', $type, 4242, $number, now()));
    }

    public function test_a_new_fortnox_article_links_the_product_that_was_waiting_for_it(): void
    {
        Queue::fake([SyncInventory::class]);
        $sku = ProductSku::factory()->create(['sku' => 'VC-TEA-5010', 'fortnox_article_number' => null, 'woo_product_id' => 601, 'is_active' => true]);
        $this->erp([]);

        $this->articleEvent('VCTEA5010');
        $this->assertNull($sku->fresh()->fortnox_article_number, 'Fortnox no longer has it (deleted again): nothing to link');

        $this->erp(['VCTEA5010']);
        $this->articleEvent('VCTEA5010');

        $this->assertSame('VCTEA5010', $sku->fresh()->fortnox_article_number);
        Queue::assertPushed(SyncInventory::class);
    }

    public function test_article_events_that_fit_no_waiting_product_cost_no_fortnox_call(): void
    {
        Queue::fake([LinkFortnoxArticle::class, SyncInventory::class]);
        ProductSku::factory()->create(['sku' => 'KAF5011', 'fortnox_article_number' => 'KAF5011']);
        ProductSku::factory()->create(['sku' => 'KAF5012', 'fortnox_article_number' => null]);

        $this->articleEvent('KAF5011', 'article-updated-v1'); // already linked: the stock listener's job
        $this->articleEvent('TEA9999');                       // no product has it
        $this->articleEvent('KAF5012', 'article-deleted-v1'); // not a create or change

        Queue::assertNotPushed(LinkFortnoxArticle::class);

        $this->articleEvent('kaf-5012');
        Queue::assertPushed(LinkFortnoxArticle::class, fn ($job) => $job->articleNumber === 'kaf-5012');
    }

    // --- Orders -----------------------------------------------------------------------------

    public function test_an_order_for_a_product_linked_after_it_was_priced_reaches_fortnox_on_retry(): void
    {
        Queue::fake([SyncInventory::class, LinkProductToArticle::class]);
        ProductSku::factory()->create(['sku' => 'VC-KAF-4735', 'base_price' => '180.00', 'fortnox_article_number' => 'KAF4735']);
        ProductSku::factory()->create(['sku' => 'VC-TEA-1627', 'base_price' => '54.17', 'fortnox_article_number' => null]);
        B2bCustomer::factory()->create(['woo_customer_id' => 3, 'email' => 'inkop@mraz.se', 'is_active' => true, 'fortnox_customer_number' => '1042']);
        $order = json_decode(file_get_contents(base_path('tests/Fixtures/woocommerce/order-created.json')), true);

        // Fortnox doesn't have the tea yet: priced, but the push fails.
        $erp = $this->erp(['KAF4735']);
        $this->app->instance(ErpAdapter::class, $erp);
        $result = app(OrderCreatedHandler::class)->handle($order);
        app()->call([new SyncOrderToErp($result['sync_job_id']), 'handle']);
        $log = OrderLog::find($result['order_log_id']);
        $this->assertSame(OrderLog::STATUS_PRICED, $log->status);
        $this->assertSame([], $erp->pushed);

        // The article is created in Fortnox; the retry links it and sends the order as priced.
        $erp->articles[] = new ErpArticle('VC-TEA-1627');
        app(ArticleLinker::class)->forgetArticles();
        SyncJob::find($result['sync_job_id'])->update(['status' => SyncJob::STATUS_PENDING]);
        app()->call([new SyncOrderToErp($result['sync_job_id']), 'handle']);

        $this->assertSame(OrderLog::STATUS_SYNCED, $log->fresh()->status);
        $this->assertSame([['KAF4735', 'VC-TEA-1627']], $erp->pushed);
        $this->assertSame('VC-TEA-1627', ProductSku::where('sku', 'VC-TEA-1627')->value('fortnox_article_number'));
    }

    // --- Fortnox ------------------------------------------------------------------------------

    public function test_fortnox_says_no_such_article_with_404_or_its_own_code(): void
    {
        $client = Mockery::mock(FortnoxClient::class);
        $client->shouldReceive('get')->with('articles/KAF%2F1')->andReturn(['Article' => ['ArticleNumber' => 'KAF/1', 'Description' => 'Kaffe', 'EAN' => '', 'Expired' => false]]);
        $client->shouldReceive('get')->with('articles/NOPE')->andThrow(new ErpException('not found', status: 404));
        $client->shouldReceive('get')->with('articles/GONE')->andThrow(new ErpException('Kan inte hitta artikeln', status: 400, errorCode: 2000428));
        $client->shouldReceive('get')->with('articles/DOWN')->andThrow(new ErpException('down', retryable: true, status: 503));
        $fortnox = new FortnoxAdapter($client);

        $this->assertSame('KAF/1', $fortnox->findArticle('KAF/1')->number);
        $this->assertNull($fortnox->findArticle('NOPE'));
        $this->assertNull($fortnox->findArticle('GONE'));
        $this->expectException(ErpException::class);
        $fortnox->findArticle('DOWN');
    }
}
