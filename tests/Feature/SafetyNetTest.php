<?php

namespace Tests\Feature;

use App\Erp\ErpAdapter;
use App\Erp\ErpArticle;
use App\Erp\ErpException;
use App\Erp\FakeErpAdapter;
use App\Erp\Fortnox\Events\ListenerStatus;
use App\Erp\Fortnox\FortnoxClient;
use App\Jobs\SyncInventory;
use App\Models\AppSetting;
use App\Models\ErpConnection;
use App\Models\ProductSku;
use App\Models\User;
use App\Services\Catalogue\CatalogueImporter;
use App\Services\Setup\SetupGuide;
use App\Services\WooCommerce\WooCommerceClient;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

/**
 * Day 4, the safety net behind real-time events: a lost Fortnox login and a stopped listener
 * show on the setup page, the listener waits instead of dying on a server, a nightly catch-up
 * covers anything missed, products gone from the shop are switched off, and old plugin tokens
 * can be revoked.
 */
class SafetyNetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        app()->detectEnvironment(fn () => 'local'); // admin pages are open locally without a password
        $this->withoutMiddleware(PreventRequestForgery::class);
        config([
            'erp.driver' => 'fortnox',
            'erp.fortnox.client_id' => 'client-123',
            'erp.fortnox.client_secret' => 'secret-456',
        ]);
        $this->app->forgetInstance(FortnoxClient::class);
    }

    private function connectFortnox(): void
    {
        ErpConnection::create([
            'driver' => 'fortnox', 'access_token' => 'access-1', 'refresh_token' => 'refresh-1',
            'expires_at' => now()->subMinute(), 'connected_at' => now()->subDays(3),
        ]);
    }

    private function fortnoxStep(): array
    {
        return collect($this->get('/setup')->assertOk()->viewData('steps'))->firstWhere('key', 'fortnox');
    }

    // --- Lost login -------------------------------------------------------------------------

    public function test_a_lost_fortnox_login_turns_setup_step_3_red_until_someone_logs_in_again(): void
    {
        $this->connectFortnox();
        Http::fake(['apps.fortnox.se/oauth-v1/token' => Http::sequence()
            ->push(['error' => 'invalid_grant', 'error_description' => 'Invalid refresh token'], 400)
            ->push(['access_token' => 'a2', 'refresh_token' => 'r2', 'expires_in' => 3600, 'scope' => 'order'])]);

        try {
            app(FortnoxClient::class)->refresh();
            $this->fail('the refresh should fail');
        } catch (ErpException $e) {
            $this->assertStringContainsString('log in to Fortnox again', $e->getMessage());
        }

        $this->assertNotNull(FortnoxClient::loginLost());
        $this->assertSame('problem', $this->fortnoxStep()['state']);
        $this->get('/setup')->assertSee('The Fortnox login has expired or was revoked');

        app(FortnoxClient::class)->connect('new-code');

        $this->assertNull(FortnoxClient::loginLost());
        $this->get('/setup')->assertDontSee('The Fortnox login has expired or was revoked');
    }

    public function test_a_network_error_does_not_count_as_a_lost_login(): void
    {
        $this->connectFortnox();
        Http::fake(['apps.fortnox.se/oauth-v1/token' => Http::response('Bad gateway', 502)]);

        rescue(fn () => app(FortnoxClient::class)->refresh(), report: false);

        $this->assertNull(FortnoxClient::loginLost());
    }

    // --- Listener on the setup page -----------------------------------------------------------

    public function test_the_setup_page_says_whether_the_listener_runs(): void
    {
        $this->connectFortnox();

        ListenerStatus::connected(4242, ['articles', 'warehouse-stockbalances']);
        $this->get('/setup')->assertSee('Listening to articles, warehouse-stockbalances');

        $this->travel(10)->minutes(); // killed without a word: no heartbeat
        $this->get('/setup')->assertSee('Not running. Stock still catches up every night');

        ListenerStatus::failed('The Fortnox event stream refused the topics.');
        $this->get('/setup')->assertSee('Stopped')->assertSee('refused the topics');
        $this->assertSame('problem', $this->fortnoxStep()['state']);
    }

    public function test_on_a_server_the_listener_waits_for_a_new_login_instead_of_stopping(): void
    {
        $slept = [];
        Sleep::whenFakingSleep(function ($duration) use (&$slept) {
            $slept[] = $duration->totalSeconds;
            throw new RuntimeException('stop the test here');
        });

        try {
            $this->artisan('fortnox:listen', ['--wait' => true])->run();
        } catch (RuntimeException) {
        }

        $this->assertSame([300.0], $slept, 'not connected: tries again in 5 minutes');
        $this->assertSame(ListenerStatus::FAILED, ListenerStatus::get()['state']);

        $this->artisan('fortnox:listen')->assertFailed(); // without --wait it stops, as before
    }

    public function test_without_fortnox_the_server_listener_exits_quietly(): void
    {
        config(['erp.driver' => 'fake']);

        $this->artisan('fortnox:listen', ['--wait' => true])->expectsOutputToContain('no events to listen to')->assertSuccessful();
    }

    // --- Nightly catch-up -------------------------------------------------------------------

    public function test_the_nightly_catch_up_links_what_is_waiting_and_resyncs_all_stock(): void
    {
        Queue::fake([SyncInventory::class]);
        $this->app->instance(ErpAdapter::class, new class extends FakeErpAdapter
        {
            public function __construct() {}

            public function pullArticles(): iterable
            {
                return [new ErpArticle('KAF4735'), new ErpArticle('TEA1627')];
            }

            public function findArticle(string $number): ?ErpArticle
            {
                return null;
            }
        });
        ProductSku::factory()->create(['sku' => 'KAF4735', 'fortnox_article_number' => 'KAF4735', 'woo_product_id' => 1, 'is_active' => true]);
        $waiting = ProductSku::factory()->create(['sku' => 'TEA-1627', 'fortnox_article_number' => null, 'woo_product_id' => 2, 'is_active' => true]);
        ProductSku::factory()->create(['sku' => 'OLD-1', 'fortnox_article_number' => 'OLD1', 'woo_product_id' => 3, 'is_active' => false]);

        $this->artisan('catalogue:catch-up')->expectsOutputToContain('1 product linked, 2 stock syncs queued.')->assertSuccessful();

        $this->assertSame('TEA1627', $waiting->fresh()->fortnox_article_number);
        Queue::assertPushed(SyncInventory::class, 2);
        $this->assertSame(2, AppSetting::read('catalogue.catch_up')['stock_syncs']);

        $scheduled = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->implode("\n");
        $this->assertStringContainsString('catalogue:catch-up', $scheduled);
    }

    public function test_the_catch_up_stops_cleanly_when_fortnox_cant_be_reached(): void
    {
        $this->app->instance(ErpAdapter::class, new class extends FakeErpAdapter
        {
            public function __construct() {}

            public function findArticle(string $number): ?ErpArticle
            {
                throw new ErpException('Fortnox token request failed: the login has expired or was revoked.');
            }
        });
        ProductSku::factory()->create(['sku' => 'TEA-1627', 'fortnox_article_number' => null, 'is_active' => true]);

        $this->artisan('catalogue:catch-up')->assertFailed();

        $this->assertStringContainsString('expired', AppSetting::read('catalogue.catch_up')['error']);
    }

    // --- Products gone from the shop ----------------------------------------------------------

    private function shop(array $products): void
    {
        config(['services.woocommerce.base_url' => 'https://shop.acme.test', 'services.woocommerce.consumer_key' => 'ck', 'services.woocommerce.consumer_secret' => 'cs']);
        $this->app->forgetInstance(WooCommerceClient::class);
        Http::fake(['shop.acme.test/wp-json/wc/v3/products*' => Http::response($products, 200, ['X-WP-TotalPages' => '1'])]);
    }

    public function test_importing_again_switches_off_products_that_are_no_longer_in_the_shop(): void
    {
        Queue::fake([SyncInventory::class]);
        ProductSku::factory()->create(['sku' => 'VC-HUD-1116', 'woo_product_id' => 900, 'is_active' => true]); // old test data
        $this->shop([['id' => 10, 'type' => 'simple', 'sku' => 'TEA-100', 'name' => 'Tea', 'regular_price' => '200.00', 'status' => 'publish']]);

        $result = app(CatalogueImporter::class)->run(app(WooCommerceClient::class), new FakeErpAdapter);

        $this->assertSame(1, $result['removed']);
        $this->assertFalse(ProductSku::where('sku', 'VC-HUD-1116')->value('is_active'));
        $this->assertTrue(ProductSku::where('sku', 'TEA-100')->value('is_active'));
    }

    public function test_an_empty_answer_from_the_shop_switches_nothing_off(): void
    {
        ProductSku::factory()->create(['sku' => 'TEA-100', 'woo_product_id' => 10, 'is_active' => true]);
        $this->shop([]);

        $result = app(CatalogueImporter::class)->run(app(WooCommerceClient::class), new FakeErpAdapter);

        $this->assertSame(0, $result['removed']);
        $this->assertTrue(ProductSku::where('sku', 'TEA-100')->value('is_active'));
    }

    // --- Plugin tokens ----------------------------------------------------------------------

    public function test_old_plugin_tokens_are_listed_and_can_be_revoked(): void
    {
        $this->post('/setup/token');
        $this->post('/setup/token');
        $other = User::factory()->create()->createToken('someone else', ['tiers:write'])->accessToken;
        [$newest, $oldest] = app(SetupGuide::class)->storefrontTokenList()->all();

        $this->get('/setup')->assertSee('#'.$oldest->id)->assertSee('#'.$newest->id)->assertSee('Revoke');

        $this->delete("/setup/token/{$oldest->id}")->assertRedirect(route('setup').'#token');
        $this->assertSame([$newest->id], app(SetupGuide::class)->storefrontTokenList()->pluck('id')->all());

        $this->delete("/setup/token/{$other->id}")->assertNotFound(); // only price-reading plugin tokens
    }
}
