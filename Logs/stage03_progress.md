# Sentinel · Stage 03 — Generation (Magento-native tests)

**Status:** DONE
**Updated:** 2026-08-17T17:07:27
**Backend:** Claude Code subscription (`claude_code`) · Model: `claude-sonnet-4-6`
**Grounding:** real portal source/schema/config from `portal-app/`

| metric | value |
|---|---|
| tests generated | 334 / 27 (1237%) |
| ui (MFTF) | 172 |
| api (PHPUnit+Guzzle) | 75 |
| db (PHPUnit+PDO) | 71 |
| config (PHPUnit+PDO) | 13 |
| unit (PHPUnit) | 3 |
| errors (skipped) | 0 |
| rate-limit pauses | 0 |



## Latest generated
- `GEN-0170` **ui** (behavior_regressed) → `ui/CheckoutStripePaymentFormRendersAndCompletesTest.xml` — Asserts that (1) after selecting the Stripe payment method on the chec
- `GEN-0191` **db** (behavior_regressed) → `db/StripeOrderConfirmationEmailDispatchTest.php` — For the most recent Stripe order placed by the registered test custome
- `GEN-0211` **api** (no_observation) → `api/AtlasDeletionRequestApiTest.php` — Asserts (1) the Atlas deletion-ingestion endpoint returns HTTP 200 wit
- `GEN-0225` **db** (no_observation) → `db/NavOrderEntryHoldCodeGroundingTest.php` — Asserts that venture7_nav_so_change_log and venture7_nav_invoice_downl
- `GEN-0250` **api** (no_observation) → `api/CheckoutSubmitOrderLocationParentTogglesOffTest.php` — Asserts that submitting a checkout via the standard Magento core REST 
- `GEN-0260` **ui** (no_observation) → `ui/StorefrontCardEntryScreenRecordingBlackoutTest.xml` — Asserts the concrete, DOM-observable precondition for the reconciled b
- `GEN-0261` **ui** (no_observation) → `ui/VerifyVoiceRecordingMutedDuringCreditCardEntryTest.xml` — Asserts that the real, unmodified navigator.mediaDevices.getUserMedia 
- `GEN-0310` **ui** (no_observation) → `ui/StorefrontIe11UnsupportedBrowserMessageTest.xml` — When the storefront home page is loaded under a WebDriver session whos

---
_Manifest: `portal-test-suite/outputs/03_generation.json`; files under `portal-test-suite/tests/<level>/`. Checkpointed every row, safe to resume._
