<?php

namespace Tests\Feature;

use App\Erp\ErpAdapter;
use App\Erp\ErpArticle;
use App\Erp\ErpCustomer;
use App\Erp\FakeErpAdapter;
use App\Jobs\CheckReadiness;
use App\Models\ProductSku;
use App\Services\Setup\ImportStatus;
use App\Services\Setup\ReadinessCheck;
use App\Services\WooCommerce\WooCommerceClient;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class ReadinessCheckTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        app()->detectEnvironment(fn () => 'local');
        $this->withoutMiddleware(PreventRequestForgery::class);
        config([
            'erp.driver' => 'fake',
            'services.woocommerce.base_url' => 'https://shop.acme.test',
            'services.woocommerce.consumer_key' => 'ck',
            'services.woocommerce.consumer_secret' => 'cs',
        ]);
        $this->app->forgetInstance(WooCommerceClient::class);
    }

    /** A shop with one product without SKU, one SKU used twice, and a variable product. */
    private function fakeShop(?string $comingSoon = 'no', string $homepage = '<html>shop</html>'): void
    {
        Http::swap(new Factory); // start from no fakes, so a later call replaces an earlier one
        $this->app->forgetInstance(WooCommerceClient::class);
        Http::preventStrayRequests();
        Http::fake([
            'shop.acme.test/wp-json/wc/v3/products/20/variations*' => Http::response([
                ['id' => 21, 'sku' => 'MUG-RED', 'attributes' => [['option' => 'Red']]],
                ['id' => 22, 'sku' => 'tea-100', 'attributes' => [['option' => 'Blue']]], // same SKU as product 10, other case
            ], 200, ['X-WP-TotalPages' => '1']),
            'shop.acme.test/wp-json/wc/v3/products*' => Http::response([
                ['id' => 10, 'type' => 'simple', 'sku' => 'TEA-100', 'name' => 'Green tea'],
                ['id' => 20, 'type' => 'variable', 'sku' => 'MUG', 'name' => 'Mug'],
                ['id' => 30, 'type' => 'simple', 'sku' => '', 'name' => 'Gift wrap'],
                ['id' => 40, 'type' => 'simple', 'sku' => 'VC-KAF-4735', 'name' => 'Coffee'],
                ['id' => 50, 'type' => 'simple', 'sku' => 'HONEY-1', 'name' => 'Honey'],
            ], 200, ['X-WP-TotalPages' => '1']),
            'shop.acme.test/wp-json/wc/v3/settings/site-visibility*' => $comingSoon === null
                ? Http::response(['code' => 'rest_setting_setting_group_invalid', 'message' => 'Invalid setting group.'], 404)
                : Http::response([['id' => 'woocommerce_coming_soon', 'value' => $comingSoon]]),
            'shop.acme.test/' => Http::response($homepage),
        ]);
    }

    private function fakeErp(): void
    {
        $this->app->instance(ErpAdapter::class, new class extends FakeErpAdapter
        {
            public function __construct() {}

            public function pullArticles(): iterable
            {
                return [new ErpArticle('TEA-100'), new ErpArticle('MUGRED'), new ErpArticle('KAF4735')];
            }

            public function pullCustomers(): iterable
            {
                return [
                    new ErpCustomer('1001', 'Nordic Tea AB', email: 'inkop@nordictea.se'),
                    new ErpCustomer('1002', 'No Mail AB'),
                    new ErpCustomer('1003', 'Closed AB', active: false),
                ];
            }
        });
    }

    private function runCheck(): array
    {
        return app(ReadinessCheck::class)->run(app(WooCommerceClient::class), app(ErpAdapter::class));
    }

    public function test_it_finds_what_would_cause_trouble(): void
    {
        $this->fakeShop();
        $this->fakeErp();

        $result = $this->runCheck();
        $checks = $result['checks'];

        $this->assertSame(['products' => 6, 'articles' => 3, 'customers' => 3], $result['summary']);

        $this->assertSame([ReadinessCheck::PROBLEM, 1], [$checks['no_sku']['state'], $checks['no_sku']['count']]);
        $this->assertSame('https://shop.acme.test/wp-admin/post.php?post=30&action=edit', $checks['no_sku']['items'][0]['edit_url']);

        $this->assertSame(1, $checks['duplicate_sku']['count'], 'TEA-100 and tea-100 are the same SKU');
        $this->assertSame(['Green tea', 'Mug Blue'], array_column($checks['duplicate_sku']['items'][0]['products'], 'name'));
        $this->assertStringEndsWith('post=20&action=edit', $checks['duplicate_sku']['items'][0]['products'][1]['edit_url'], 'a variation links to its parent');

        $noArticle = $checks['no_article'];
        $this->assertSame([ReadinessCheck::WARNING, 2, 2, 1], [$noArticle['state'], $noArticle['count'], $noArticle['links_automatically'], $noArticle['suggested']]);
        $this->assertSame(['VC-KAF-4735' => 'KAF4735', 'HONEY-1' => null], array_column($noArticle['items'], 'suggestion', 'sku'));

        $this->assertSame([['number' => '1002', 'name' => 'No Mail AB']], $checks['customer_no_email']['items'], 'inactive customers are left out');
        $this->assertSame(ReadinessCheck::OK, $checks['coming_soon']['state']);
    }

    public function test_a_sku_already_linked_here_counts_as_linked(): void
    {
        $this->fakeShop();
        $this->fakeErp();
        ProductSku::factory()->create(['sku' => 'HONEY-1', 'fortnox_article_number' => 'H-OLD']);

        $noArticle = $this->runCheck()['checks']['no_article'];

        $this->assertSame(['VC-KAF-4735'], array_column($noArticle['items'], 'sku'));
        $this->assertSame(3, $noArticle['links_automatically']);
    }

    public function test_coming_soon_mode_is_found_in_the_settings_or_on_the_shop_itself(): void
    {
        $this->fakeErp();

        $this->fakeShop(comingSoon: 'yes');
        $this->assertSame(ReadinessCheck::PROBLEM, $this->runCheck()['checks']['coming_soon']['state']);

        $this->fakeShop(comingSoon: null, homepage: '<body class="woocommerce-coming-soon">');
        $this->assertSame(ReadinessCheck::PROBLEM, $this->runCheck()['checks']['coming_soon']['state'], 'older WooCommerce: the page itself');

        $this->fakeShop(comingSoon: null);
        $this->assertSame(ReadinessCheck::OK, $this->runCheck()['checks']['coming_soon']['state']);
    }

    public function test_a_clean_shop_has_nothing_to_fix(): void
    {
        Http::fake([
            'shop.acme.test/wp-json/wc/v3/products*' => Http::response([['id' => 10, 'type' => 'simple', 'sku' => 'TEA-100', 'name' => 'Green tea']], 200, ['X-WP-TotalPages' => '1']),
            'shop.acme.test/wp-json/wc/v3/settings/site-visibility*' => Http::response([['id' => 'woocommerce_coming_soon', 'value' => 'no']]),
        ]);
        $this->fakeErp();

        $states = collect($this->runCheck()['checks'])->except('customer_no_email')->pluck('state')->unique()->all();

        $this->assertSame([ReadinessCheck::OK], $states);
    }

    // --- The page --------------------------------------------------------------------------

    public function test_the_check_runs_on_the_queue_and_the_page_lists_the_problems(): void
    {
        $this->fakeShop();
        $this->fakeErp();
        Queue::fake([CheckReadiness::class]);

        $this->get('/setup/readiness')->assertOk()->assertSee('Run the check');
        $this->post('/setup/readiness')->assertRedirect('/setup/readiness');
        Queue::assertPushed(CheckReadiness::class);
        $this->get('/setup/readiness')->assertSee('Waiting for the queue worker');

        (new CheckReadiness)->handle(app(ReadinessCheck::class), app(WooCommerceClient::class), app(ErpAdapter::class));

        $this->get('/setup/readiness')
            ->assertSee('4 things to look at before importing')
            ->assertSee('Gift wrap')
            ->assertSee('suggestion: <code>KAF4735</code>', false)
            ->assertSee('1002 No Mail AB')
            ->assertSee('Check again');
    }

    public function test_a_failed_check_says_why(): void
    {
        Http::fake(['*' => Http::response(['code' => 'woocommerce_rest_cannot_view', 'message' => 'Sorry, you cannot list resources.'], 401)]);
        $this->fakeErp();

        (new CheckReadiness)->handle(app(ReadinessCheck::class), app(WooCommerceClient::class), app(ErpAdapter::class));

        $this->assertSame(ImportStatus::FAILED, ImportStatus::get(CheckReadiness::STATUS)['state']);
        $this->get('/setup/readiness')->assertSee('The check stopped');
    }

    public function test_the_setup_guide_points_to_the_check(): void
    {
        $this->get('/setup')->assertSee(route('setup.readiness'));
    }
}
