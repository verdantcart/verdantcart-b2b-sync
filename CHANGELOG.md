# Changelog

## 1.1.0 (2026-12-26)

Real-time stock from Fortnox, shops with prices including VAT, a readiness check, and prices agreed per customer.

### Real time
- `php artisan fortnox:listen` keeps a connection to Fortnox's WebSocket events open and stores where it is, so it reconnects and continues after a restart. It renews the Fortnox login before it expires and stops with a clear error if the login has been revoked.
- **New products link themselves:** a WooCommerce product whose SKU is a Fortnox article number (ignoring case, dashes, spaces and dots) is linked as soon as it's created, and a new Fortnox article is linked to the product that was waiting for it. Its stock then follows Fortnox. No *Import again* needed; looser matches are still only suggested on the setup page.
- **Safety net:** the listener resumes from where it was after a restart (Fortnox replays 14 days), and with `--wait` (on Fly and in `local.ps1`) it waits out a lost login and resumes after the next one. A nightly `catalogue:catch-up` links products still waiting and re-syncs all stock, in case anything was missed.
- `scripts/local.ps1` opens the Fortnox listener in its own window when `ERP_DRIVER=fortnox`; on Fly it runs under supervisord next to Horizon.
- **Setup step 3 turns red** when the Fortnox login has expired or was revoked, or the listener stopped with an error, and shows when the listener last heard from Fortnox.
- An order priced before its product was linked now reaches Fortnox on *Retry* once the product is linked (it used to keep the missing article number).
- A stock change in Fortnox (topic `warehouse-stockbalances`) or a changed article updates that product's stock in WooCommerce within seconds, instead of waiting for a manual stock sync. Needs the `warehouse` scope and the Fortnox **Lager** licence.

### Prices
- **Agreed prices:** a fixed price per customer and product, optionally between two dates. It wins over the customer's tier discount while it's valid; the tier applies to everything else. Of several valid agreed prices, the one that started latest wins, so a campaign beats a standing agreement while it runs.
- One price rule everywhere: the shop (price API, which now also says `rule`: `fixed`, `tier` or `list`), orders, the price check and the customer page. Orders use the agreed price that was valid when they were placed.
- The customer page has an **Agreed prices** card: add or remove a price, **import a price list from CSV** and download the current list in the same format. The import reads Swedish Excel files (semicolons, decimal commas, Swedish headings), checks every row before saving anything, and importing the same file again changes nothing.
- The Fortnox order note names the products that had an agreed price.

### VAT
- **Shops that enter prices including VAT are supported.** Each order says itself whether its prices include VAT, and reaches Fortnox the same way (`VATIncluded`), so the totals match. The price check compares like with like. Setup step 1 shows which mode the shop uses instead of stopping it.

### Onboarding
- *Import again* switches off products that are no longer in the shop, so old or deleted products drop out of the dashboard and the stock syncs (their history is kept).
- Setup step 8 lists the plugin tokens with when each was last used, and old ones can be revoked.
- **Readiness check** at `/setup/readiness`, linked from the products step: before anything is imported it lists products without a SKU, the same SKU on several products, SKUs with no matching Fortnox article (with suggestions), Fortnox customers without an e-mail, and *Coming soon* mode, each with a link to where it's fixed. It only reads.

### Tested live
Against the Fortnox sandbox and a local WooCommerce shop: a Fortnox article change updates the shop's stock within seconds; a new product (`TEST-100`) linked itself to a new Fortnox article (`TEST100`) within seconds; an order with an agreed price and a tier price reached Fortnox with both prices; an order from a shop with prices including VAT had the same total in Fortnox (999,00 = 999,00).

### Plugin
- No change: VerdantCart B2B Prices 1.0.0 works with 1.1 as it is.

## 1.0.0 (2026-11-19)

Ready for a first customer: a shop and its Fortnox company can be connected, priced and checked without the terminal.

### Prices in the shop
- **VerdantCart B2B Prices**, a WordPress plugin (now 1.0.0): logged-in wholesale customers see their tier price on product pages, in listings, the cart and the checkout, marked *Your price*. Guests and consumers keep the normal price.
- Storefront price API: `GET /api/woo-customers/{id}/prices`, up to 100 SKUs per call, read-only token. It uses the same price rules as order sync, so the shop and Fortnox always agree.
- The plugin caches prices for 5 minutes and never stops the shop: if B2B Sync doesn't answer, the normal price is shown and the order is still priced correctly when it syncs.
- The plugin leaves the WooCommerce REST API alone, so integrations (B2B Sync among them) always see the shop's own prices.

### Reliability
- **Price check:** every order compares the shop's price with the B2B price. Differences over 1 kr are flagged on the dashboard and e-mailed; Fortnox always gets the B2B price.
- **Alert e-mails** when an order or stock sync gives up, with de-duplication and at most 20 per hour.
- `erp:status` and the setup guide name the Fortnox licence a company is missing.

### One installation per customer
- `customer:provision` creates a customer's own Fly app, database connection and secrets in one command, with a dry run.
- **Setup guide** at `/setup`, in eight steps: WooCommerce (with a VAT check), webhooks, Fortnox login and licences, stock buffer, product import with article matching and suggestions, customer import, price tiers, and the plugin token.
- **Pages for price tiers and customers:** create and edit tiers, search and filter customers, link them to WooCommerce (*Find in WooCommerce*) and Fortnox, campaign tiers with dates, and each customer's prices and recent orders.
- The dashboard and every admin page need the admin login; only the public demo may open the dashboard without it.

### For people running it
- [Getting started](docs/getting-started.md) for the shop, and [operations](docs/operations.md) for whoever runs the installations.
- `scripts/local.ps1` starts the server, worker and scheduler on Windows, and runs a second installation side by side for testing from zero.
- Tested from an empty installation to an order in a Fortnox sandbox, with the same price in the shop, on the order and in Fortnox.

### Changed
- Setup step 1 stops a shop whose prices are entered including VAT: Fortnox orders are sent excluding VAT and would otherwise be 25 % too high.
- Error messages point to the page where the problem is fixed instead of to terminal commands.

## 0.1.0 (2026-11)

The 15-day sprint: WooCommerce webhooks, customer price tiers, order sync to Fortnox (OAuth with token rotation), buffered stock sync, retries with backoff, the dashboard, Horizon, and CI on SQLite and PostgreSQL.
