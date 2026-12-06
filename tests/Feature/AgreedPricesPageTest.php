<?php

namespace Tests\Feature;

use App\Models\B2bCustomer;
use App\Models\B2bPriceTier;
use App\Models\CustomerPrice;
use App\Models\ProductSku;
use App\Models\User;
use App\Services\Pricing\PriceList;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Agreed prices on the customer page: add, update, remove, CSV import and download. */
class AgreedPricesPageTest extends TestCase
{
    use RefreshDatabase;

    private B2bCustomer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        app()->detectEnvironment(fn () => 'local'); // admin pages are open locally without a password
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->travelTo('2026-12-06 12:00');

        ProductSku::factory()->create(['sku' => 'VC-KAF-4735', 'base_price' => '180.00']);
        ProductSku::factory()->create(['sku' => 'VC-TEA-1627', 'base_price' => '54.17']);
        ProductSku::factory()->create(['sku' => 'VC-TXT-5432', 'base_price' => '1241.24']);

        $this->customer = B2bCustomer::factory()->create(['woo_customer_id' => 3, 'is_active' => true]);
        $this->customer->priceTiers()->attach(B2bPriceTier::factory()->create(['slug' => 'gold', 'discount_percent' => '10.00']));
    }

    private function page(): string
    {
        return "/customers/{$this->customer->id}";
    }

    private function csv(string $contents): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('prices.csv', $contents);
    }

    /** @return array<string, string> SKU => price, for the agreed prices of the customer */
    private function agreed(): array
    {
        return $this->customer->customerPrices()->with('sku')->get()->mapWithKeys(fn ($p) => [$p->sku->sku => $p->price])->sortKeys()->all();
    }

    public function test_an_agreed_price_is_added_in_the_browser_and_wins_over_the_tier(): void
    {
        $this->post($this->page().'/prices', ['sku' => 'vc-kaf-4735', 'price' => '165,00', 'note' => 'Agreement 2026'])
            ->assertRedirect($this->page().'#prices');

        $this->get($this->page())
            ->assertSee('Agreed price for VC-KAF-4735 added.')
            ->assertSee('Agreement 2026')
            ->assertSee('165.00')
            ->assertSee('agreed');

        // …and the shop gets it from the price API.
        Sanctum::actingAs(User::factory()->create(), ['prices:read']);
        $this->getJson('/api/woo-customers/3/prices?skus=VC-KAF-4735')
            ->assertJsonPath('data.prices.VC-KAF-4735.unit_price', '165.00')
            ->assertJsonPath('data.prices.VC-KAF-4735.rule', 'fixed');
    }

    public function test_the_same_sku_and_dates_updates_the_price_instead_of_adding_another(): void
    {
        $this->post($this->page().'/prices', ['sku' => 'VC-KAF-4735', 'price' => '165']);
        $this->post($this->page().'/prices', ['sku' => 'VC-KAF-4735', 'price' => '160'])->assertSessionHas('status', 'Agreed price for VC-KAF-4735 updated.');
        $this->post($this->page().'/prices', ['sku' => 'VC-KAF-4735', 'price' => '150', 'valid_from' => '2026-12-10', 'valid_until' => '2026-12-24']);

        $prices = $this->customer->customerPrices()->orderBy('id')->get();
        $this->assertSame(['160.00', '150.00'], $prices->pluck('price')->all());
        $this->assertSame('2026-12-24T23:00:00+00:00', $prices[1]->valid_until->toIso8601String(), 'until = up to and including the day, Stockholm time');
    }

    public function test_bad_input_is_explained(): void
    {
        $this->from($this->page())->post($this->page().'/prices', ['sku' => 'NOPE', 'price' => 'cheap', 'valid_until' => '2026-01-01'])
            ->assertSessionHasErrorsIn('price', ['sku', 'price', 'valid_until']);

        $this->from($this->page())->followingRedirects()->post($this->page().'/prices', ['sku' => 'NOPE', 'price' => 'cheap'])
            ->assertSee('No product with that SKU')
            ->assertSee('Write the price as a number');
        $this->assertSame(0, CustomerPrice::count());
    }

    public function test_an_agreed_price_is_removed_and_the_tier_applies_again(): void
    {
        $this->post($this->page().'/prices', ['sku' => 'VC-KAF-4735', 'price' => '165']);
        $price = CustomerPrice::sole();

        $this->delete($this->page()."/prices/{$price->id}")->assertSessionHas('status', 'Agreed price for VC-KAF-4735 removed. The tier price applies again.');
        $this->assertSame(0, CustomerPrice::count());

        $other = B2bCustomer::factory()->create();
        $theirs = CustomerPrice::factory()->create(['b2b_customer_id' => $other->id]);
        $this->delete($this->page()."/prices/{$theirs->id}")->assertNotFound();
    }

    // --- CSV ----------------------------------------------------------------------------------

    public function test_a_swedish_excel_price_list_is_imported(): void
    {
        $file = "\xEF\xBB\xBFArtikelnummer;Pris;Från;Till;Kommentar\r\n"
            ."VC-KAF-4735;165,00;;;Avtal 2026\r\n"
            ."VC-TXT-5432;1 150,50;2026-12-01;2026-12-31;Julkampanj\r\n"
            ."\r\n";

        $this->post($this->page().'/prices/import', ['file' => $this->csv($file)])
            ->assertSessionHas('status', 'Price list imported: 2 added.');

        $this->assertSame(['VC-KAF-4735' => '165.00', 'VC-TXT-5432' => '1150.50'], $this->agreed());
        $this->assertSame('Julkampanj', CustomerPrice::where('price', '1150.50')->value('note'));
    }

    public function test_a_list_without_headings_and_with_commas_is_imported_and_importing_again_changes_nothing(): void
    {
        $file = "VC-KAF-4735,165.00\nVC-TEA-1627,45\n";

        $this->post($this->page().'/prices/import', ['file' => $this->csv($file)])->assertSessionHas('status', 'Price list imported: 2 added.');
        $this->post($this->page().'/prices/import', ['file' => $this->csv($file)])->assertSessionHas('status', 'Price list imported: 2 already up to date.');
        $this->post($this->page().'/prices/import', ['file' => $this->csv("VC-KAF-4735,160.00\nVC-TEA-1627,45\n")])->assertSessionHas('status', 'Price list imported: 1 updated, 1 already up to date.');

        $this->assertSame(['VC-KAF-4735' => '160.00', 'VC-TEA-1627' => '45.00'], $this->agreed());
    }

    public function test_one_bad_row_and_nothing_is_imported(): void
    {
        $file = "sku;price;valid_from;valid_until\n"
            ."VC-KAF-4735;165;;\n"
            ."VC-NOPE-1;10;;\n"
            ."VC-TEA-1627;gratis;;\n"
            ."VC-TXT-5432;100;2026-12-31;2026-12-01\n"
            ."VC-KAF-4735;150;;\n";

        $this->followingRedirects()->post($this->page().'/prices/import', ['file' => $this->csv($file)])
            ->assertSee('Nothing was imported')
            ->assertSee('Row 3: unknown SKU VC-NOPE-1.')
            ->assertSee('Row 4: &quot;gratis&quot; is not a price.', false)
            ->assertSee('Row 5: the end date is before the start date.')
            ->assertSee('Row 6: VC-KAF-4735 with the same dates is already on row 2.');

        $this->assertSame(0, CustomerPrice::count());
    }

    public function test_replace_removes_agreed_prices_that_are_not_in_the_file(): void
    {
        $this->post($this->page().'/prices', ['sku' => 'VC-TXT-5432', 'price' => '999']);

        $this->post($this->page().'/prices/import', ['file' => $this->csv("sku;price\nVC-KAF-4735;165\n"), 'replace' => '1'])
            ->assertSessionHas('status', 'Price list imported: 1 added, 1 removed.');

        $this->assertSame(['VC-KAF-4735' => '165.00'], $this->agreed());
    }

    public function test_the_downloaded_list_can_be_imported_again(): void
    {
        $this->post($this->page().'/prices', ['sku' => 'VC-KAF-4735', 'price' => '165', 'note' => 'Avtal; 2026']);
        $this->post($this->page().'/prices', ['sku' => 'VC-TXT-5432', 'price' => '1150.50', 'valid_from' => '2026-12-01', 'valid_until' => '2026-12-31']);

        $csv = $this->get($this->page().'/prices.csv')->assertOk()->streamedContent();

        $this->assertStringContainsString("sku;price;valid_from;valid_until;note\n", $csv);
        $this->assertStringContainsString("VC-TXT-5432;1150.50;2026-12-01;2026-12-31;\n", $csv, 'the last day, as entered');

        $this->post($this->page().'/prices/import', ['file' => $this->csv($csv)])
            ->assertSessionHas('status', 'Price list imported: 2 already up to date.');
    }

    public function test_prices_are_read_the_way_people_write_them(): void
    {
        $this->assertSame(
            ['1241.24', '1241.24', '1241.24', '99.00', '0.50', null, null, null],
            array_map(PriceList::price(...), ['1 241,24', '1241.24', '1,241.24', '99 kr', '0,5', '-5', '12.345', 'abc']),
        );
    }
}
