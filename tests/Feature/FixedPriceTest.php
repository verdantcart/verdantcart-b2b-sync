<?php

namespace Tests\Feature;

use App\Erp\ErpAdapter;
use App\Erp\Fortnox\FortnoxAdapter;
use App\Erp\Fortnox\FortnoxClient;
use App\Jobs\SyncOrderToErp;
use App\Models\B2bCustomer;
use App\Models\B2bPriceTier;
use App\Models\CustomerPrice;
use App\Models\OrderLog;
use App\Models\ProductSku;
use App\Models\User;
use App\Services\Orders\OrderPricer;
use App\Services\Pricing\PriceResolver;
use App\Services\WooCommerce\Webhooks\OrderCreatedHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/** A price agreed with one customer for one product wins over their tier discount. */
class FixedPriceTest extends TestCase
{
    use RefreshDatabase;

    private B2bCustomer $customer;

    private ProductSku $kaffe;

    private ProductSku $te;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kaffe = ProductSku::factory()->create(['sku' => 'VC-KAF-4735', 'base_price' => '180.00', 'fortnox_article_number' => 'KAF4735']);
        $this->te = ProductSku::factory()->create(['sku' => 'VC-TEA-1627', 'base_price' => '54.17', 'fortnox_article_number' => 'TEA1627']);

        $this->customer = B2bCustomer::factory()->create([
            'woo_customer_id' => 3, 'email' => 'inkop@mraz.se', 'is_active' => true, 'fortnox_customer_number' => '1042',
        ]);
        $this->customer->priceTiers()->attach(B2bPriceTier::factory()->create(['slug' => 'gold', 'discount_percent' => '10.00']));
    }

    private function fixed(string $price, ?string $from = null, ?string $until = null, ?ProductSku $sku = null): CustomerPrice
    {
        return CustomerPrice::factory()->create([
            'b2b_customer_id' => $this->customer->id,
            'product_sku_id' => ($sku ?? $this->kaffe)->id,
            'price' => $price, 'valid_from' => $from, 'valid_until' => $until,
        ]);
    }

    private function price(ProductSku $sku, string $at = '2026-12-06 12:00'): string
    {
        return app(PriceResolver::class)->quote($this->customer->fresh(), $sku, Carbon::parse($at))->unitPrice;
    }

    public function test_a_fixed_price_wins_over_the_tier_even_when_the_tier_is_cheaper(): void
    {
        $this->fixed('165.00'); // the tier would give 162.00

        $quote = app(PriceResolver::class)->quote($this->customer, $this->kaffe);

        $this->assertSame(['165.00', 'fixed', null], [$quote->unitPrice, $quote->rule(), $quote->tier]);
        $this->assertSame('48.75', $this->price($this->te), 'other products keep the tier price');
        $this->assertSame('tier', app(PriceResolver::class)->quote($this->customer, $this->te)->rule());
    }

    public function test_a_fixed_price_applies_without_a_tier_but_not_to_an_inactive_customer(): void
    {
        $this->customer->priceTiers()->detach();
        $this->fixed('150.00');
        $this->assertSame('150.00', $this->price($this->kaffe));

        $this->customer->update(['is_active' => false]);
        $this->assertSame('180.00', $this->price($this->kaffe), 'inactive customers pay list price');
    }

    public function test_campaign_dates_from_inclusive_until_exclusive(): void
    {
        $this->fixed('150.00', from: '2026-12-01 00:00', until: '2027-01-01 00:00');

        $this->assertSame('162.00', $this->price($this->kaffe, '2026-11-30 23:59'), 'before: tier');
        $this->assertSame('150.00', $this->price($this->kaffe, '2026-12-01 00:00'), 'first moment: fixed');
        $this->assertSame('150.00', $this->price($this->kaffe, '2026-12-31 23:59'));
        $this->assertSame('162.00', $this->price($this->kaffe, '2027-01-01 00:00'), 'ended: back to the tier');
    }

    public function test_a_campaign_beats_the_standing_agreement_while_it_runs(): void
    {
        $this->fixed('170.00');                                                   // standing agreement
        $this->fixed('155.00', from: '2026-12-01 00:00', until: '2027-01-01 00:00'); // December campaign
        $this->fixed('160.00', from: '2026-11-01 00:00');                         // newer agreement since November

        $this->assertSame('170.00', $this->price($this->kaffe, '2026-10-15'));
        $this->assertSame('160.00', $this->price($this->kaffe, '2026-11-15'), 'the latest start wins');
        $this->assertSame('155.00', $this->price($this->kaffe, '2026-12-15'));
        $this->assertSame('160.00', $this->price($this->kaffe, '2027-01-15'));
    }

    public function test_the_shop_gets_the_fixed_price_from_the_price_api(): void
    {
        $this->fixed('165.00');
        Sanctum::actingAs(User::factory()->create(), ['prices:read']);

        $this->getJson('/api/woo-customers/3/prices?skus=VC-KAF-4735,VC-TEA-1627')
            ->assertOk()
            ->assertJsonPath('data.tier.slug', 'gold')
            ->assertJsonPath('data.prices.VC-KAF-4735.unit_price', '165.00')
            ->assertJsonPath('data.prices.VC-KAF-4735.rule', 'fixed')
            ->assertJsonPath('data.prices.VC-TEA-1627.unit_price', '48.75')
            ->assertJsonPath('data.prices.VC-TEA-1627.rule', 'tier');
    }

    // --- Orders ----------------------------------------------------------------------------

    /** The fixture order (24 × VC-KAF-4735, 12 × VC-TEA-1627), with what the shop charged per unit. */
    private function order(string $kaffe, string $te, string $placedAt = '2026-12-06T10:00:00'): array
    {
        $order = json_decode(file_get_contents(base_path('tests/Fixtures/woocommerce/order-created.json')), true);
        $order['date_created_gmt'] = $placedAt;
        $order['line_items'][0] = array_merge($order['line_items'][0], ['product_id' => $this->kaffe->woo_product_id ?? 15, 'subtotal' => number_format(24 * $kaffe, 2, '.', ''), 'price' => (float) $kaffe]);
        $order['line_items'][1] = array_merge($order['line_items'][1], ['product_id' => $this->te->woo_product_id ?? 17, 'subtotal' => number_format(12 * $te, 2, '.', ''), 'price' => (float) $te]);

        return $order;
    }

    private function receive(array $order, ?ErpAdapter $erp = null): OrderLog
    {
        Queue::fake();
        if ($erp) {
            $this->app->instance(ErpAdapter::class, $erp);
        }
        $result = app(OrderCreatedHandler::class)->handle($order);
        app()->call([new SyncOrderToErp($result['sync_job_id']), 'handle']);

        return OrderLog::find($result['order_log_id']);
    }

    public function test_an_order_uses_the_fixed_price_and_the_price_check_passes_when_the_shop_showed_it(): void
    {
        $this->fixed('165.00');

        $order = $this->receive($this->order(kaffe: '165.00', te: '48.75'));

        [$kaffe, $te] = $order->priced_lines;
        $this->assertSame(['165.00', 'fixed', null, '0.00'], [$kaffe['unit_price'], $kaffe['rule'], $kaffe['tier'], $kaffe['discount_percent']]);
        $this->assertSame(['48.75', 'tier', 'gold'], [$te['unit_price'], $te['rule'], $te['tier']]);
        $this->assertSame('4545.00', $order->subtotal, '24 × 165.00 + 12 × 48.75');
        $this->assertSame('0.00', $order->price_difference);
        $this->assertFalse($order->hasPriceDifference());
    }

    public function test_the_price_check_flags_a_shop_that_charged_the_tier_price_instead(): void
    {
        $this->fixed('165.00');

        $order = $this->receive($this->order(kaffe: '162.00', te: '48.75'));

        $this->assertSame('72.00', $order->price_difference, 'shop charged 3.00 less on 24 units');
        $this->assertTrue($order->hasPriceDifference());
    }

    public function test_an_order_is_priced_with_the_campaign_valid_when_it_was_placed(): void
    {
        $this->fixed('150.00', from: '2026-12-01 00:00', until: '2027-01-01 00:00');
        $order = $this->receive($this->order(kaffe: '150.00', te: '48.75', placedAt: '2026-12-31T22:00:00'));

        // Re-pricing after the campaign ended gives the same result: the order's own moment counts.
        $this->travelTo('2027-02-01');
        $again = app(OrderPricer::class)->price($order->fresh());

        $this->assertSame('150.00', $order->priced_lines[0]['unit_price']);
        $this->assertSame('150.00', $again['lines'][0]['unit_price']);
    }

    public function test_the_fortnox_order_gets_the_fixed_price_and_says_so(): void
    {
        $this->fixed('165.00');
        $client = Mockery::mock(FortnoxClient::class);
        $client->shouldReceive('get')->andReturn(['Orders' => []]);
        $client->shouldReceive('post')->once()->withArgs(fn (string $path, array $body) => $path === 'orders'
            && array_column($body['Order']['OrderRows'], 'Price') === ['165.00', '48.75']
            && str_contains($body['Order']['Remarks'], 'Price tier: gold')
            && str_contains($body['Order']['Remarks'], 'Agreed price: VC-KAF-4735'))
            ->andReturn(['Order' => ['DocumentNumber' => '16']]);

        $order = $this->receive($this->order(kaffe: '165.00', te: '48.75'), new FortnoxAdapter($client));

        $this->assertSame('16', $order->erp_document_number);
    }

    public function test_the_customer_page_marks_agreed_prices(): void
    {
        $this->fixed('165.00');
        app()->detectEnvironment(fn () => 'local'); // admin pages are open locally without a password

        $this->get("/customers/{$this->customer->id}")->assertOk()->assertSee('165.00')->assertSee('agreed');
    }
}
