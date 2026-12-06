<?php

namespace Tests\Feature;

use App\Erp\ErpAdapter;
use App\Erp\Fortnox\FortnoxAdapter;
use App\Erp\Fortnox\FortnoxClient;
use App\Jobs\SyncOrderToErp;
use App\Models\B2bCustomer;
use App\Models\B2bPriceTier;
use App\Models\OrderLog;
use App\Models\ProductSku;
use App\Services\WooCommerce\Webhooks\OrderCreatedHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * A shop that enters its prices including VAT: base prices, B2B prices and the Fortnox order
 * all include VAT, so the order total in Fortnox is the total the shop charged.
 */
class VatIncludedOrderTest extends TestCase
{
    use RefreshDatabase;

    private B2bCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        // Prices as the shop enters them: including 25 % VAT (180.00 and 54.00 excluding).
        ProductSku::factory()->create(['sku' => 'VC-KAF-4735', 'base_price' => '225.00', 'fortnox_article_number' => 'KAF4735']);
        ProductSku::factory()->create(['sku' => 'VC-TEA-1627', 'base_price' => '67.50', 'fortnox_article_number' => 'TEA1627']);

        $this->customer = B2bCustomer::factory()->create([
            'woo_customer_id' => 3, 'email' => 'inkop@mraz.se', 'is_active' => true, 'fortnox_customer_number' => '1042',
        ]);
    }

    /** The fixture order as WooCommerce sends it from a shop with prices including VAT. */
    private function order(): array
    {
        $order = json_decode(file_get_contents(base_path('tests/Fixtures/woocommerce/order-created.json')), true);
        $order['prices_include_tax'] = true;
        // WooCommerce stores line amounts excluding tax, with the tax beside them.
        $order['line_items'][0] = array_merge($order['line_items'][0], ['subtotal' => '4320.00', 'subtotal_tax' => '1080.00', 'total' => '4320.00', 'total_tax' => '1080.00', 'price' => 180]);
        $order['line_items'][1] = array_merge($order['line_items'][1], ['subtotal' => '648.00', 'subtotal_tax' => '162.00', 'total' => '648.00', 'total_tax' => '162.00', 'price' => 54]);

        return $order;
    }

    private function receiveAndPrice(array $order, ?ErpAdapter $erp = null): OrderLog
    {
        Queue::fake();
        if ($erp) {
            $this->app->instance(ErpAdapter::class, $erp);
        }
        $result = app(OrderCreatedHandler::class)->handle($order);
        app()->call([new SyncOrderToErp($result['sync_job_id']), 'handle']);

        return OrderLog::find($result['order_log_id']);
    }

    public function test_a_list_price_order_matches_the_shop_to_the_ore(): void
    {
        $order = $this->receiveAndPrice($this->order());

        $this->assertTrue($order->pricesIncludeVat());
        $this->assertSame('6210.00', $order->subtotal, '24 × 225.00 + 12 × 67.50, including VAT');
        $this->assertSame('0.00', $order->price_difference, 'compared with what the shop charged, VAT included');
        $this->assertSame(['5400.00', '810.00'], array_column($order->priced_lines, 'woo_line_total'));
    }

    public function test_the_tier_discount_applies_to_the_price_including_vat(): void
    {
        $tier = B2bPriceTier::factory()->create(['slug' => 'gold', 'discount_percent' => '10.00']);
        $this->customer->priceTiers()->attach($tier);

        $order = $this->receiveAndPrice($this->order());

        $this->assertSame(['202.50', '60.75'], array_column($order->priced_lines, 'unit_price'));
        $this->assertSame('5589.00', $order->subtotal);
        $this->assertSame('-621.00', $order->price_difference, '10 % below the shop total of 6210.00');
    }

    public function test_the_fortnox_order_says_its_prices_include_vat(): void
    {
        $client = Mockery::mock(FortnoxClient::class);
        $client->shouldReceive('post')->once()->withArgs(function (string $path, array $body) {
            $o = $body['Order'];

            return $path === 'orders'
                && $o['VATIncluded'] === true
                && array_column($o['OrderRows'], 'Price') === ['225.00', '67.50'];
        })->andReturn(['Order' => ['DocumentNumber' => '15']]);
        $client->shouldReceive('get')->andReturn(['Orders' => []]);

        $order = $this->receiveAndPrice($this->order(), new FortnoxAdapter($client));

        $this->assertSame(OrderLog::STATUS_SYNCED, $order->status);
        $this->assertSame('15', $order->erp_document_number);
    }

    public function test_an_order_keeps_the_vat_mode_it_was_placed_with(): void
    {
        $before = OrderLog::factory()->for($this->customer, 'customer')->create(['woo_payload' => ['prices_include_tax' => false]]);
        $after = OrderLog::factory()->for($this->customer, 'customer')->create(['woo_payload' => ['prices_include_tax' => true]]);
        $unknown = OrderLog::factory()->for($this->customer, 'customer')->create(['woo_payload' => []]);

        $this->assertSame([false, true, false], [$before->pricesIncludeVat(), $after->pricesIncludeVat(), $unknown->pricesIncludeVat()]);
    }
}
