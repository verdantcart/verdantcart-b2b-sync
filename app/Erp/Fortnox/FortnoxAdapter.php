<?php

namespace App\Erp\Fortnox;

use App\Erp\ErpAdapter;
use App\Erp\ErpArticle;
use App\Erp\ErpCustomer;
use App\Erp\ErpException;
use App\Models\OrderLog;
use Illuminate\Support\Carbon;

class FortnoxAdapter implements ErpAdapter
{
    /** Fortnox's "no such article" error codes (it may answer 400 or 404). */
    private const ARTICLE_NOT_FOUND = [2000428, 2000433];

    public function __construct(private readonly FortnoxClient $client) {}

    public function name(): string
    {
        return 'fortnox';
    }

    /**
     * POST /3/orders. Prices are sent as the final B2B unit price (no row discount), in the
     * shop's VAT mode: VATIncluded follows how the shop entered its prices for this order, so
     * Fortnox's totals match the shop's; the tier is noted in the order remarks.
     */
    public function pushOrder(OrderLog $order): string
    {
        $customerNumber = $order->customer?->fortnox_customer_number;
        if (! $customerNumber) {
            throw new ErpException('The customer is not linked to a Fortnox customer. Set the Fortnox customer number on their customer page, or import customers on the setup page, then retry.');
        }

        $rows = collect($order->priced_lines ?? [])->map(function (array $line) {
            if (empty($line['fortnox_article_number'])) {
                throw new ErpException("SKU {$line['sku']} has no Fortnox article number. Link it on the setup page (Bring in your products), then retry.");
            }

            return [
                'ArticleNumber' => $line['fortnox_article_number'],
                'Description' => mb_substr((string) $line['name'], 0, 50),
                'OrderedQuantity' => (string) $line['quantity'],
                'DeliveredQuantity' => (string) $line['quantity'],
                'Price' => $line['unit_price'],
            ];
        })->values()->all();

        if ($rows === []) {
            throw new ErpException('Order has no priced lines.');
        }

        $shipping = $order->woo_payload['shipping'] ?? [];
        $tiers = collect($order->priced_lines)->pluck('tier')->filter()->unique()->implode(', ');
        $fixed = collect($order->priced_lines)->where('rule', 'fixed')->pluck('sku')->unique()->implode(', ');

        $response = $this->client->post('orders', ['Order' => array_filter([
            'CustomerNumber' => $customerNumber,
            'OrderDate' => Carbon::parse($order->received_at ?? now())->timezone('Europe/Stockholm')->toDateString(),
            'Currency' => $order->currency,
            'VATIncluded' => $order->pricesIncludeVat(),
            'YourOrderNumber' => (string) $order->woo_order_id,
            'ExternalInvoiceReference1' => self::reference($order),
            'Remarks' => mb_substr('Imported by VerdantCart B2B Sync'.($tiers ? ". Price tier: {$tiers}" : '').($fixed ? ". Agreed price: {$fixed}" : ''), 0, 1024),
            'DeliveryName' => trim(($shipping['company'] ?? '') ?: trim(($shipping['first_name'] ?? '').' '.($shipping['last_name'] ?? ''))) ?: null,
            'DeliveryAddress1' => $shipping['address_1'] ?? null,
            'DeliveryZipCode' => $shipping['postcode'] ?? null,
            'DeliveryCity' => $shipping['city'] ?? null,
            'OrderRows' => $rows,
        ], fn ($v) => $v !== null && $v !== '')]);

        $documentNumber = $response['Order']['DocumentNumber'] ?? null;
        if (! $documentNumber) {
            throw new ErpException('Fortnox accepted the order but returned no document number.');
        }

        return (string) $documentNumber;
    }

    /**
     * GET /3/orders?externalinvoicereference1=Woo #n. Search may be a "contains" match
     * (Woo #2 vs Woo #28), so every candidate is checked exactly before it counts.
     */
    public function findOrder(OrderLog $order): ?string
    {
        $reference = self::reference($order);
        $candidates = $this->client->get('orders', ['externalinvoicereference1' => $reference])['Orders'] ?? [];

        foreach ($candidates as $candidate) {
            if (isset($candidate['ExternalInvoiceReference1']) && $candidate['ExternalInvoiceReference1'] !== $reference) {
                continue;
            }
            $full = $this->client->get('orders/'.rawurlencode((string) $candidate['DocumentNumber']))['Order'] ?? [];
            if ((string) ($full['YourOrderNumber'] ?? '') === (string) $order->woo_order_id
                && ! ($full['Cancelled'] ?? false)) {
                return (string) $full['DocumentNumber'];
            }
        }

        return null;
    }

    public static function reference(OrderLog $order): string
    {
        return 'Woo #'.$order->woo_order_id;
    }

    /** GET /3/customers, all pages. */
    public function pullCustomers(): iterable
    {
        $page = 1;
        do {
            $response = $this->client->get('customers', ['limit' => 500, 'page' => $page]);
            foreach ($response['Customers'] ?? [] as $c) {
                yield new ErpCustomer(
                    customerNumber: (string) $c['CustomerNumber'],
                    name: (string) ($c['Name'] ?? ''),
                    organisationNumber: $c['OrganisationNumber'] ?? null ?: null,
                    email: $c['Email'] ?? null ?: null,
                    vatNumber: $c['VATNumber'] ?? null ?: null,
                    countryCode: $c['CountryCode'] ?? null ?: null,
                    currency: $c['Currency'] ?? null ?: null,
                    active: (bool) ($c['Active'] ?? true),
                );
            }
            $totalPages = (int) ($response['MetaInformation']['@TotalPages'] ?? 1);
        } while ($page++ < $totalPages);
    }

    /** GET /3/articles, all pages. */
    public function pullArticles(): iterable
    {
        $page = 1;
        do {
            $response = $this->client->get('articles', ['limit' => 500, 'page' => $page]);
            foreach ($response['Articles'] ?? [] as $a) {
                yield new ErpArticle(
                    number: (string) $a['ArticleNumber'],
                    description: (string) ($a['Description'] ?? ''),
                    ean: ($a['EAN'] ?? null) ?: null,
                    active: ! ($a['Expired'] ?? false),
                );
            }
            $totalPages = (int) ($response['MetaInformation']['@TotalPages'] ?? 1);
        } while ($page++ < $totalPages);
    }

    /** GET /3/articles/{n}; null when Fortnox has no article with that number. */
    public function findArticle(string $number): ?ErpArticle
    {
        try {
            $a = $this->client->get('articles/'.rawurlencode($number))['Article'] ?? null;
        } catch (ErpException $e) {
            if ($e->status === 404 || in_array($e->errorCode, self::ARTICLE_NOT_FOUND, true)) {
                return null;
            }
            throw $e;
        }

        return $a ? new ErpArticle(
            number: (string) $a['ArticleNumber'],
            description: (string) ($a['Description'] ?? ''),
            ean: ($a['EAN'] ?? null) ?: null,
            active: ! ($a['Expired'] ?? false),
        ) : null;
    }

    /**
     * GET /3/articles/{n}. Uses DisposableQuantity (stock minus what Fortnox orders already
     * reserve): orders we have pushed are reserved there, so we must not count them again.
     */
    public function stockLevels(array $articleNumbers): array
    {
        $levels = [];
        foreach (array_unique(array_filter($articleNumbers)) as $number) {
            $article = $this->client->get('articles/'.rawurlencode($number))['Article'] ?? [];
            if (! ($article['StockGoods'] ?? false)) {
                continue; // not stock-managed in Fortnox
            }
            $levels[$number] = (int) floor((float) ($article['DisposableQuantity'] ?? $article['QuantityInStock'] ?? 0));
        }

        return $levels;
    }
}
