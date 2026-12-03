# Masal company-token integration

The default TOPUP protocol is `company_v1`. The encrypted server-side company credential is sent only to `https://masal-iq.com`, with `Authorization: Bearer` and JSON Accept headers. Cached legacy base configuration is migrated to this fixed approved host. Explicit `TOPUP_PROTOCOL=legacy` retains the prior adapter.

This rollout enables **read operations only**: `/api/v1/balance` reads `data.available` and `data.reserved`; `/api/v1/products` reads `data`, keeps every returned product type and preserves `id`, `amount`, `price`, and strict boolean `purchasable`. Only `recharge` is mapped to internal `topup`; other provider types remain distinct. Rows with missing/invalid prices remain visible but unavailable. Numbered pagination is collected from the same fixed endpoint; partial, inconsistent or oversized lists are rejected without replacing the existing catalog. Catalog `coverage` reports received/displayed/excluded counts, page count and original type counts. Unavailable rows cannot be activated for sale. Invalid/partial responses never replace a catalog.

Company-token orders are refused before creating a payment reservation. Company-token purchase and legacy eligibility endpoints are deliberately blocked before transport pending the agreed first recharge test and implementation of the provider's new durable external_id, Idempotency-Key, outcome and lookup workflow. No real recharge is part of this release.

Production DigitalProviders.php was compared with the checkout and matched before patching. DigitalSales.php has a narrow pre-payment guard applied onto its observed live version (preserving the existing cost policy changes). Deploy the updated DigitalProviders.php, CompanyTopupCatalog.php and new CompanyCatalogPages.php for the full-catalog change; preserve the production config, encrypted credential, data, and all unrelated newer code. Existing cached config without a protocol selects company_v1 safely.

Validation: PHP syntax and frontend source checks locally; PHPUnit contract assertions run in GitHub Actions because the workstation blocks the required PHP extension DLLs. Verify live balance/catalog using dashboard controls only; never copy credentials into a client or repository.


## Customer catalog visibility

Accepted company catalogs with coverage metadata are also projected into the shared customer catalog under Telecom / Asiacell. All unmanaged source entries are browsable, including unavailable ones. Existing explicitly published or hidden identities remain governed by their publication records. The projection creates no inventory, publication, payment or order records. Public fields omit supplier costs, raw identities, private metadata and encrypted source. Unpriced services use a null public price, stay unavailable, and cannot start checkout. Published retail prices keep their existing behavior.

The customer PWA and web store use the same projection. Current production rollout verifies 58 entries (10 topups, 48 bundles). Frontend changes preserve null prices and prevent unavailable draft services from opening a payment sheet. Deploy CustomerCatalog.php and CompanyCatalogDisplay.php; scripts/prepare-company-catalog-display-release.mjs narrowly patches the current live shared runtime and its service-worker precache revision while retaining the newer production features.
