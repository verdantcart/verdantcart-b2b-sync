<?php

namespace App\Services\Pricing;

use App\Models\B2bCustomer;
use App\Models\CustomerPrice;
use App\Models\ProductSku;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Agreed prices for one customer: adding one from the customer page, and importing a price
 * list from a CSV file (as saved by Excel, Google Sheets or Numbers).
 *
 * Dates are days in the shop's time zone. "Until" means up to and including that day, so it is
 * stored as the start of the next day, the same as tier assignments. An agreed price for the
 * same SKU and the same dates is updated rather than added twice, so importing the same list
 * again changes nothing.
 */
class PriceList
{
    public const MAX_ROWS = 5000;

    /** Columns in a price list, in this order when the file has no header row. */
    public const COLUMNS = ['sku', 'price', 'valid_from', 'valid_until', 'note'];

    /**
     * Parse a CSV price list. Everything is checked before anything is saved: one bad row
     * and nothing is imported, with every problem listed by row number.
     *
     * @return array{rows: list<array{sku: ProductSku, price: string, valid_from: ?Carbon, valid_until: ?Carbon, note: ?string, line: int}>, errors: list<string>}
     */
    public function parse(string $contents): array
    {
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents); // Excel's UTF-8 marker
        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252'); // Excel's "CSV" on Windows
        }

        $lines = preg_split('/\r\n|\r|\n/', trim($contents));
        if ($lines === [''] || $lines === false) {
            return ['rows' => [], 'errors' => ['The file is empty.']];
        }
        if (count($lines) > self::MAX_ROWS + 1) {
            return ['rows' => [], 'errors' => ['The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']];
        }

        $delimiter = self::delimiter($lines[0]);
        $columns = self::COLUMNS;
        $first = array_map(fn ($v) => mb_strtolower(trim($v)), str_getcsv($lines[0], $delimiter, '"', ''));
        $hasHeader = self::price($first[1] ?? '') === null;
        if ($hasHeader) {
            $columns = array_map(fn (string $name) => self::column($name), $first);
            if (! in_array('sku', $columns, true) || ! in_array('price', $columns, true)) {
                return ['rows' => [], 'errors' => ['The first row looks like headings, but there is no "sku" and "price" column. Use the columns: sku, price, valid_from, valid_until, note.']];
            }
            array_shift($lines);
        }

        $parsed = [];
        $errors = [];
        foreach ($lines as $i => $line) {
            $number = $i + 1 + ($hasHeader ? 1 : 0);
            if (trim($line, " \t{$delimiter}") === '') {
                continue;
            }
            $values = str_getcsv($line, $delimiter, '"', '');
            $row = [];
            foreach ($columns as $index => $name) {
                if ($name !== null) {
                    $row[$name] = trim((string) ($values[$index] ?? ''));
                }
            }
            $parsed[] = ['line' => $number] + $row + array_fill_keys(self::COLUMNS, '');
        }

        if ($parsed === []) {
            return ['rows' => [], 'errors' => ['The file has no prices.']];
        }

        $skus = ProductSku::query()
            ->whereIn(DB::raw('lower(sku)'), collect($parsed)->pluck('sku')->filter()->map(fn ($s) => mb_strtolower($s))->unique()->all())
            ->get()
            ->keyBy(fn (ProductSku $sku) => mb_strtolower($sku->sku));

        $rows = [];
        $seen = [];
        foreach ($parsed as $row) {
            $problems = [];
            $sku = $skus[mb_strtolower($row['sku'])] ?? null;
            if ($row['sku'] === '') {
                $problems[] = 'no SKU';
            } elseif ($sku === null) {
                $problems[] = "unknown SKU {$row['sku']}";
            }
            $price = self::price($row['price']);
            if ($price === null) {
                $problems[] = $row['price'] === '' ? 'no price' : "\"{$row['price']}\" is not a price";
            }
            $from = self::day($row['valid_from'], $problems, 'start date');
            $until = self::day($row['valid_until'], $problems, 'end date');
            if ($from && $until && $until->lt($from)) {
                $problems[] = 'the end date is before the start date';
            }

            $key = $sku?->id.'|'.$from?->toDateString().'|'.$until?->toDateString();
            if ($sku && isset($seen[$key])) {
                $problems[] = "{$sku->sku} with the same dates is already on row {$seen[$key]}";
            }

            if ($problems !== []) {
                $errors[] = "Row {$row['line']}: ".implode(', ', $problems).'.';

                continue;
            }

            $seen[$key] = $row['line'];
            $rows[] = [
                'sku' => $sku,
                'price' => $price,
                'valid_from' => $from,
                'valid_until' => $until,
                'note' => $row['note'] !== '' ? mb_substr($row['note'], 0, 200) : null,
                'line' => $row['line'],
            ];
        }

        return ['rows' => $errors === [] ? $rows : [], 'errors' => array_slice($errors, 0, 50)];
    }

    /**
     * Save parsed rows for a customer. With $replace, agreed prices not in the list are removed,
     * so the customer's prices become exactly the file.
     *
     * @param  list<array{sku: ProductSku, price: string, valid_from: ?Carbon, valid_until: ?Carbon, note: ?string}>  $rows
     * @return array{added: int, updated: int, unchanged: int, removed: int}
     */
    public function import(B2bCustomer $customer, array $rows, bool $replace = false): array
    {
        return DB::transaction(function () use ($customer, $rows, $replace) {
            $counts = ['added' => 0, 'updated' => 0, 'unchanged' => 0, 'removed' => 0];
            $kept = [];
            foreach ($rows as $row) {
                [$price, $result] = $this->save($customer, $row['sku'], $row['price'], $row['valid_from'], $row['valid_until'], $row['note']);
                $counts[$result]++;
                $kept[] = $price->id;
            }
            if ($replace) {
                $counts['removed'] = $customer->customerPrices()->whereNotIn('id', $kept)->delete();
            }

            return $counts;
        });
    }

    /**
     * Add an agreed price, or update the one for the same SKU and the same days.
     *
     * @param  ?Carbon  $from  first day, or null
     * @param  ?Carbon  $until  last day (inclusive), or null
     * @return array{0: CustomerPrice, 1: 'added'|'updated'|'unchanged'}
     */
    public function save(B2bCustomer $customer, ProductSku $sku, string $price, ?Carbon $from, ?Carbon $until, ?string $note = null): array
    {
        $tz = config('app.display_timezone');
        $validFrom = $from ? Carbon::parse($from->toDateString(), $tz)->startOfDay()->utc() : null;
        $validUntil = $until ? Carbon::parse($until->toDateString(), $tz)->addDay()->startOfDay()->utc() : null;

        $existing = $customer->customerPrices()
            ->where('product_sku_id', $sku->id)
            ->when($validFrom, fn ($q) => $q->where('valid_from', $validFrom), fn ($q) => $q->whereNull('valid_from'))
            ->when($validUntil, fn ($q) => $q->where('valid_until', $validUntil), fn ($q) => $q->whereNull('valid_until'))
            ->first();

        if ($existing) {
            $existing->fill(['price' => $price, 'note' => $note]);
            $changed = $existing->isDirty();
            $existing->save();

            return [$existing, $changed ? 'updated' : 'unchanged'];
        }

        return [$customer->customerPrices()->create([
            'product_sku_id' => $sku->id,
            'price' => $price,
            'valid_from' => $validFrom,
            'valid_until' => $validUntil,
            'note' => $note,
        ]), 'added'];
    }

    /** Swedish Excel saves CSV with semicolons, others with commas; some exports use tabs. */
    private static function delimiter(string $firstLine): string
    {
        $counts = [';' => substr_count($firstLine, ';'), ',' => substr_count($firstLine, ','), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);

        return reset($counts) === 0 ? ',' : (string) array_key_first($counts);
    }

    /** Heading → column, in English or Swedish. Unknown headings are ignored. */
    private static function column(string $heading): ?string
    {
        return match (str_replace([' ', '-'], '_', $heading)) {
            'sku', 'artikelnummer', 'artikelnr', 'article', 'article_number' => 'sku',
            'price', 'pris', 'unit_price', 'a_pris', 'à_pris' => 'price',
            'valid_from', 'from', 'från', 'fran', 'start', 'giltig_från' => 'valid_from',
            'valid_until', 'until', 'to', 'till', 'end', 'giltig_till' => 'valid_until',
            'note', 'notes', 'comment', 'kommentar', 'anteckning' => 'note',
            default => null,
        };
    }

    /**
     * "1 241,24", "1241.24", "1,241.24", "99" → "1241.24" etc.; null when it isn't a price.
     * A lone comma is a decimal comma (Swedish); with both, the last one is the decimal mark.
     */
    public static function price(string $value): ?string
    {
        $value = str_replace([' ', "\u{00A0}", "\u{202F}", 'kr', 'SEK'], '', trim($value));
        if (str_contains($value, ',') && str_contains($value, '.')) {
            $value = strrpos($value, ',') > strrpos($value, '.')
                ? str_replace(['.', ','], ['', '.'], $value)
                : str_replace(',', '', $value);
        } else {
            $value = str_replace(',', '.', $value);
        }

        if (! preg_match('/^\d{1,10}(\.\d{1,2})?$/', $value)) {
            return null;
        }

        return PriceResolver::fromCents(PriceResolver::toCents($value));
    }

    /** "2026-12-01" (or 2026/12/01) → that day; empty → null; anything else is a problem. */
    private static function day(string $value, array &$problems, string $what): ?Carbon
    {
        if ($value === '') {
            return null;
        }
        $normal = str_replace(['/', '.'], '-', $value);
        if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $normal, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0, config('app.display_timezone'));
        }
        $problems[] = "the {$what} \"{$value}\" is not a date like 2026-12-31";

        return null;
    }
}
