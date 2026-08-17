# Sentinel · Oracle Report

**Generated:** 2026-08-10T20:28:40 · deterministic, no LLM · **nothing under `portal-app` was written**

Latest collection window: **2026-07-30 .. 2026-08-06** (8 days, channels
`exception`, `system`) · 2 window(s) total.

## What the three oracles say

| signal | coverage |
|---|---|
| log recurrence (cited clusters) | 45 clusters judged |
| human test runs | 184 / 334 intents, 3 with a pass/fail transition |
| code sites located | 29 / 45 cited clusters |

Cluster log verdicts: **CONFIRMED_LIVE** 20, **LIKELY_RESOLVED** 19, **NEW_IN_LATEST** 6

## Regressions by conclusion

- **LOG_CONFIRMED** — 46
- **SILENT_NEEDS_CODE_CHECK** — 21
- **CONFIRMED_BY_BOTH** — 1

> `SILENT_NEEDS_CODE_CHECK` is **not** "fixed". A defect still in the code fires only when
> bad input arrives, so log silence is equally consistent with dormancy. Resolving it needs
> the `atlas` + `prescribe` skills (P1).

### Confirmed by both oracles — triage first
| intent | area | conf | log | human | transition | test |
|---|---|---|---|---|---|---|
| `TI-0005` | onboarding | 0.72 | CONFIRMED_LIVE | FAIL | PASS->FAIL@Sprint_71 | `db/OnboardingLogParentLocationTest.php` |

### Human FAIL but logs silent
_none_

## False negatives — a human saw it fail, the pipeline did not flag it

| intent | area | conf | log | human | transition | test |
|---|---|---|---|---|---|---|
| `TI-0068` | orders | 0.62 | NO_CITATION | FAIL | PASS->FAIL@Sprint_71 | `db/CreditMemoCsvImportTest.php` |
| `TI-0273` | onboarding | 0.9 | NO_CITATION | FAIL | — | `ui/RequestALoginHyperlinkOpensFormstackQuicklyTest.xml` |
| `TI-0280` | login | 0.9 | NO_CITATION | FAIL | — | `ui/StorefrontForgotPasswordPageLoadPerformanceTest.xml` |
| `TI-0284` | orders | 0.85 | NO_CITATION | FAIL | — | `ui/StorefrontStartMyNextOrderLoadPerformanceTest.xml` |
| `TI-0290` | users | 0.9 | NO_CITATION | FAIL | — | `ui/StorefrontInactivateSubUserWithinThresholdTest.xml` |
| `TI-0291` | users | 0.9 | NO_CITATION | FAIL | — | `ui/ActivateCompanyUserPerformanceTest.xml` |
| `TI-0299` | account-services | 0.85 | NO_CITATION | FAIL | — | `ui/StorefrontAccountServicesRedirectPerformanceTest.xml` |

## Cited clusters

| cluster | tests | log verdict | silence | occ | last seen | site located | summary |
|---|---|---|---|---|---|---|---|
| `OBS-0012` | 19 | LIKELY_RESOLVED | strong | 30 | 2026-06-26 | `app/code/Venture7/AutoInvoice/Model/OrderImportLogManagement.php` | Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLo |
| `OBS-4137` | 18 | NEW_IN_LATEST | — | 4 | 2026-08-05 | `app/code/Venture7/BusinessAccount/Model/CaseLookup.php` | Warning: Undefined array key "region_code" in /var/www/order.esprigas. |
| `OBS-0005` | 16 | LIKELY_RESOLVED | weak | 2 | 2026-06-25 | `app/code/Venture7/AutoInvoice/Model/InvoiceManagement.php` | TypeError: Magento\Sales\Model\Order\Invoice\Item::setOrderItem(): Arg |
| `OBS-0015` | 16 | CONFIRMED_LIVE | — | 14 | 2026-08-04 | `app/code/Venture7/Stripe/Helper/Card.php` | Magento2 v4.5.7: Warning: Attempt to read property "last4" on null in  |
| `OBS-4134` | 16 | NEW_IN_LATEST | — | 4 | 2026-08-03 | `app/code/Venture7/Stripe/Controller/Payment/Index.php` | Error: Call to undefined method Venture7\Stripe\Helper\Generic::saveQu |
| `OBS-0002` | 11 | LIKELY_RESOLVED | strong | 28 | 2026-06-26 | `app/code/Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml` | Exception: Warning: Undefined array key "exp_month" in /var/www/order. |
| `OBS-0010` | 10 | CONFIRMED_LIVE | — | 7 | 2026-07-29 | `app/code/Venture7/CorporateAccount/Model/LocationManagement.php` | Magento\Framework\Exception\NoSuchEntityException: Magento\Framework\E |
| `OBS-0037` | 9 | CONFIRMED_LIVE | — | 7 | 2026-07-29 | **no** | No such entity with addressId = |
| `OBS-0004` | 8 | CONFIRMED_LIVE | — | 6 | 2026-07-31 | `app/code/Venture7/AutoInvoice/Model/DeleteOrphanedLocation.php` | DeleteOrphanedLocation Error: Provided parent id (32389) is not aligne |
| `OBS-0013` | 7 | CONFIRMED_LIVE | — | 38 | 2026-08-05 | **no** | Magento2 v4.5.7: Your card was declined. |
| `OBS-4132` | 6 | NEW_IN_LATEST | — | 10 | 2026-08-05 | `app/code/StripeIntegration/Payments/Model/PaymentElement.php` | Stripe\\Exception\\CardException: Placing an Order failed (reason: You |
| `OBS-0016` | 5 | LIKELY_RESOLVED | moderate | 6 | 2026-06-23 | **no** | Expected response code "250" but got code "550", with message "550 The |
| `OBS-0007` | 4 | CONFIRMED_LIVE | — | 7 | 2026-08-03 | `app/code/StripeIntegration/Payments/Model/PaymentElement.php` | Stripe\\Exception\\CardException: Placing an Order failed (reason: You |
| `OBS-0017` | 4 | CONFIRMED_LIVE | — | 12 | 2026-08-03 | **no** | Magento2 v4.5.7: Your card has insufficient funds. |
| `OBS-0033` | 4 | LIKELY_RESOLVED | weak | 1 | 2026-06-24 | **no** | Magento2 v4.5.7: Your card has expired. |
| `OBS-0038` | 4 | CONFIRMED_LIVE | — | 2 | 2026-08-05 | **no** | Magento2 v4.5.7: The payment failed: The chosen PaymentMethod cannot b |
| `OBS-4149` | 4 | NEW_IN_LATEST | — | 1 | 2026-07-30 | **no** | Magento2 v4.5.7: Your card was declined. You can call your bank for de |
| `OBS-0020` | 3 | CONFIRMED_LIVE | — | 4 | 2026-08-04 | **no** | Magento2 v4.5.7: Your card does not support this type of purchase. |
| `OBS-0021` | 3 | LIKELY_RESOLVED | moderate | 3 | 2026-06-26 | **no** | Magento2 v4.5.7: Your card was declined for making repeated attempts t |
| `OBS-0022` | 3 | CONFIRMED_LIVE | — | 6 | 2026-08-02 | **no** | Magento2 v4.5.7: Your card number is incorrect. |
| `OBS-0034` | 3 | LIKELY_RESOLVED | weak | 1 | 2026-06-24 | **no** | Magento2 v4.5.7: The payment failed. |
| `OBS-0067` | 3 | CONFIRMED_LIVE | — | 16 | 2026-08-05 | `app/code/Venture7/NavOrderEntry/Model/NavEntryManagement.php` | Order Placed! Waiting for account approval |
| `OBS-4131` | 3 | NEW_IN_LATEST | — | 1 | 2026-07-30 | `app/code/StripeIntegration/Payments/Model/PaymentElement.php` | Stripe\\Exception\\CardException: Placing an Order failed (reason: You |
| `OBS-0006` | 2 | CONFIRMED_LIVE | — | 2 | 2026-08-04 | `app/code/StripeIntegration/Payments/Model/PaymentElement.php` | Stripe\\Exception\\CardException: Placing an Order failed (reason: You |
| `OBS-0040` | 2 | CONFIRMED_LIVE | — | 24212 | 2026-08-06 | **no** | BEV-2939: Fixing default location for customer: 13054 |
| `OBS-0043` | 2 | CONFIRMED_LIVE | — | 3492 | 2026-08-06 | `app/code/Venture7/CorporateCustomer/Block/Location/Dropdown.php` | Default location not fixed yet for customer: 13054 |
| `OBS-0044` | 2 | CONFIRMED_LIVE | — | 3137 | 2026-08-06 | **no** | BEV-2939: Skipping default reset – only 1 location for customer_id = 1 |
| `OBS-1865` | 2 | LIKELY_RESOLVED | weak | 1 | 2026-06-23 | `app/code/Venture7/ContactPortalSalesforce/Helper/AtlasApi.php` | No matching NAV ID found. Syncing new ACR. |
| `OBS-4138` | 2 | NEW_IN_LATEST | — | 3 | 2026-08-02 | `app/code/StripeIntegration/Payments/Model/PaymentElement.php` | Stripe\\Exception\\CardException: Placing an Order failed (reason: You |
| `OBS-0009` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-25 | `app/code/EspriModule/Custommodule/Block/Index/Index.php` | Exception: Warning: array_sum(): Addition is not supported on type str |
| `OBS-0024` | 1 | CONFIRMED_LIVE | — | 3 | 2026-07-29 | **no** | Magento2 v4.5.7: Invalid login or password. |
| `OBS-0025` | 1 | CONFIRMED_LIVE | — | 3 | 2026-07-29 | `app/code/Venture7/Stripe/Controller/Customer/PaymentMethods.php` | Magento2 v4.5.7: #0 /var/www/order.esprigas.com/app/code/Venture7/Stri |
| `OBS-0031` | 1 | CONFIRMED_LIVE | — | 2 | 2026-07-30 | **no** | The session has expired, please login again. |
| `OBS-0055` | 1 | CONFIRMED_LIVE | — | 31 | 2026-08-05 | **no** | diffrent card |
| `OBS-0682` | 1 | CONFIRMED_LIVE | — | 7 | 2026-08-04 | `app/code/Venture7/AutoInvoice/Model/DeleteOrphanedLocation.php` | Location Data for location_id = 69739 |
| `OBS-0748` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-21 | `app/code/Venture7/NavOrderEntry/Observer/CreateNavOrder.php` | Creating NAV order with BP Order Number: BP012691372 |
| `OBS-0749` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-21 | `app/code/Venture7/NavOrderEntry/Observer/CreateNavOrder.php` | Creating NAV order with BP Order Number: BP012691373 |
| `OBS-0750` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-21 | `app/code/Venture7/NavOrderEntry/Observer/CreateNavOrder.php` | Creating NAV order with BP Order Number: BP012691374 |
| `OBS-0751` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-21 | `app/code/Venture7/NavOrderEntry/Observer/CreateNavOrder.php` | Creating NAV order with BP Order Number: BP012691375 |
| `OBS-0752` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-21 | `app/code/Venture7/NavOrderEntry/Observer/CreateNavOrder.php` | Creating NAV order with BP Order Number: BP012691376 |
| `OBS-0830` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-22 | `app/code/Venture7/NavOrderEntry/Model/NavEntryManagement.php` | Updated Salesforce Case [500PC00000govFpYAI] priority to High. |
| `OBS-1221` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-22 | `app/code/Venture7/NavOrderEntry/Model/NavEntryManagement.php` | Updated Salesforce Case [500PC00000grmOBYAY] priority to Emergency. |
| `OBS-3329` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-25 | `app/code/Venture7/NavOrderEntry/Model/NavEntryManagement.php` | Updated Salesforce Case [500PC00000h2uVPYAY] priority to High. |
| `OBS-3340` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-25 | `app/code/Venture7/NavOrderEntry/Model/NavEntryManagement.php` | Updated Salesforce Case [500PC00000h3GNfYAM] priority to Emergency. |
| `OBS-3855` | 1 | LIKELY_RESOLVED | weak | 1 | 2026-06-26 | `app/code/Venture7/NavOrderEntry/Model/NavEntryManagement.php` | Updated Salesforce Case [5008a00001omWuSAAU] priority to High. |

---
_Machine-readable: `outputs/oracle_verdicts.json` · append-only history: `learning/verdicts.jsonl`_
