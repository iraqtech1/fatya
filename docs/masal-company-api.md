# Masal company-token integration

The default TOPUP protocol is `company_v1`. The encrypted server-side company credential is sent only to `https://masal-iq.com`, with `Authorization: Bearer` and JSON Accept headers. Cached legacy base configuration is migrated to this fixed approved host. Explicit `TOPUP_PROTOCOL=legacy` retains the prior adapter.

This rollout enables **read operations only**: `/api/v1/balance` reads `data.available` and `data.reserved`; `/api/v1/products` reads `data`, selects `recharge` rows and preserves `id`, `amount`, `price`, and strict boolean `purchasable`. Internal `topup` is the existing UI service type. Unavailable rows cannot be activated for sale. Invalid/partial responses never replace a catalog.

Company-token orders are refused before creating a payment reservation. Company-token purchase and legacy eligibility endpoints are deliberately blocked before transport pending the agreed first recharge test and implementation of the provider's new durable external_id, Idempotency-Key, outcome and lookup workflow. No real recharge is part of this release.

Production DigitalProviders.php was compared with the checkout and matched before patching. DigitalSales.php has a narrow pre-payment guard applied onto its observed live version (preserving the existing cost policy changes). Deploy these three services; preserve the production config, encrypted credential, data, and all unrelated newer code. Existing cached config without a protocol selects company_v1 safely.

Validation: PHP syntax and frontend source checks locally; PHPUnit contract assertions run in GitHub Actions because the workstation blocks the required PHP extension DLLs. Verify live balance/catalog using dashboard controls only; never copy credentials into a client or repository.
