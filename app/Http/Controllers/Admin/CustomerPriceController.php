<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\B2bCustomer;
use App\Models\CustomerPrice;
use App\Models\ProductSku;
use App\Services\Pricing\PriceList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Agreed (fixed) prices on the customer page: add one, remove one, import a price list from
 * CSV, and download the current list in the same format. A fixed price wins over the tier.
 */
class CustomerPriceController extends Controller
{
    public function __construct(private readonly PriceList $prices) {}

    public function store(Request $request, B2bCustomer $customer): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'sku' => ['required', 'string', 'max:100'],
            'price' => ['required', 'string', 'max:20'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:valid_from', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'valid_until.after_or_equal' => 'The last day must be on or after the first day, and not in the past.',
        ]);
        $validator->after(function ($validator) use ($request) {
            if ($request->filled('price') && PriceList::price((string) $request->input('price')) === null) {
                $validator->errors()->add('price', 'Write the price as a number, like 149.50 or 149,50.');
            }
            if ($request->filled('sku') && ! $this->findSku((string) $request->input('sku'))) {
                $validator->errors()->add('sku', 'No product with that SKU. Import the products on the setup page first.');
            }
        });
        $data = $validator->validateWithBag('price');

        $tz = config('app.display_timezone');
        $sku = $this->findSku($data['sku']);
        [, $result] = $this->prices->save(
            $customer,
            $sku,
            PriceList::price($data['price']),
            isset($data['valid_from']) ? Carbon::parse($data['valid_from'], $tz) : null,
            isset($data['valid_until']) ? Carbon::parse($data['valid_until'], $tz) : null,
            $data['note'] ?? null,
        );

        return redirect()->route('customers.show', $customer)->withFragment('prices')
            ->with('status', $result === 'added' ? "Agreed price for {$sku->sku} added." : "Agreed price for {$sku->sku} updated.");
    }

    public function destroy(B2bCustomer $customer, CustomerPrice $price): RedirectResponse
    {
        abort_unless($price->b2b_customer_id === $customer->id, 404);
        $sku = $price->sku?->sku;
        $price->delete();

        return redirect()->route('customers.show', $customer)->withFragment('prices')
            ->with('status', "Agreed price for {$sku} removed. The tier price applies again.");
    }

    public function import(Request $request, B2bCustomer $customer): RedirectResponse
    {
        $request->validateWithBag('import', [
            'file' => ['required', 'file', 'max:2048', 'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel,text/tab-separated-values'],
        ], [
            'file.mimetypes' => 'Choose a CSV file. In Excel: File → Save As → CSV UTF-8.',
        ]);

        $parsed = $this->prices->parse((string) file_get_contents($request->file('file')->getRealPath()));
        if ($parsed['errors'] !== []) {
            return redirect()->route('customers.show', $customer)->withFragment('prices')
                ->with('import_errors', $parsed['errors']);
        }

        $counts = $this->prices->import($customer, $parsed['rows'], $request->boolean('replace'));
        $summary = collect(['added' => 'added', 'updated' => 'updated', 'unchanged' => 'already up to date', 'removed' => 'removed'])
            ->filter(fn ($label, $key) => $counts[$key] > 0)
            ->map(fn ($label, $key) => "{$counts[$key]} {$label}")
            ->implode(', ');

        return redirect()->route('customers.show', $customer)->withFragment('prices')
            ->with('status', 'Price list imported: '.($summary ?: 'nothing to change').'.');
    }

    /** The customer's agreed prices as CSV, in the format the import reads. */
    public function export(B2bCustomer $customer): StreamedResponse
    {
        $tz = config('app.display_timezone');
        $prices = $customer->customerPrices()->with('sku')->get()->sortBy(fn (CustomerPrice $p) => [$p->sku?->sku, $p->valid_from?->getTimestamp() ?? 0]);
        $name = 'agreed-prices-'.str($customer->company_name)->slug().'.csv';

        return response()->streamDownload(function () use ($prices, $tz) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens it as UTF-8
            fputcsv($out, PriceList::COLUMNS, ';', '"', '');
            foreach ($prices as $price) {
                fputcsv($out, [
                    $price->sku?->sku,
                    $price->price,
                    $price->valid_from?->timezone($tz)->format('Y-m-d'),
                    $price->valid_until?->timezone($tz)->subSecond()->format('Y-m-d'),
                    $price->note,
                ], ';', '"', '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function findSku(string $sku): ?ProductSku
    {
        return ProductSku::where(DB::raw('lower(sku)'), mb_strtolower(trim($sku)))->first();
    }
}
