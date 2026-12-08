<?php

namespace App\Erp;

use App\Models\OrderLog;

/**
 * What the sync pipeline needs from an ERP. One implementation per system (Fortnox first);
 * the rest of the app only talks to this interface.
 */
interface ErpAdapter
{
    /** Short id shown in logs and the dashboard, e.g. "fortnox". */
    public function name(): string;

    /**
     * Create the (already priced) order in the ERP.
     *
     * @return string the ERP's document number for the new order
     *
     * @throws ErpException
     */
    public function pushOrder(OrderLog $order): string;

    /**
     * The ERP document number of this order if it was already created there (e.g. a previous
     * attempt crashed after the ERP accepted it), otherwise null.
     *
     * @throws ErpException
     */
    public function findOrder(OrderLog $order): ?string;

    /**
     * All customers in the ERP.
     *
     * @return iterable<ErpCustomer>
     *
     * @throws ErpException
     */
    public function pullCustomers(): iterable;

    /**
     * All articles in the ERP, so products can be linked to them.
     *
     * @return iterable<ErpArticle>
     *
     * @throws ErpException
     */
    public function pullArticles(): iterable;

    /**
     * One article by its exact number, or null when the ERP has no such article. Used to link a
     * new product straight away, without reading the whole article register.
     */
    public function findArticle(string $number): ?ErpArticle;

    /**
     * Sellable stock per article, as the ERP sees it. Articles the ERP does not stock-manage
     * are left out; an empty result means "no ERP stock data, keep what you have".
     *
     * @param  list<string>  $articleNumbers
     * @return array<string, int> article number => quantity
     *
     * @throws ErpException
     */
    public function stockLevels(array $articleNumbers): array;
}
