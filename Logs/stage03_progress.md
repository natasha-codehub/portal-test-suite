# Sentinel · Stage 03 — Generation (Magento-native tests)

**Status:** DONE
**Updated:** 2026-07-07T20:30:44
**Backend:** Claude Code subscription (`claude_code`) · Model: `claude-sonnet-4-6`
**Grounding:** real portal source/schema/config from `portal-app/`

| metric | value |
|---|---|
| tests generated | 334 / 334 (100%) |
| ui (MFTF) | 196 |
| api (PHPUnit+Guzzle) | 64 |
| db (PHPUnit+PDO) | 62 |
| config (PHPUnit+PDO) | 12 |
| unit (PHPUnit) | 0 |
| errors (skipped) | 0 |
| rate-limit pauses | 0 |



## Latest generated
- `GEN-0330` **db** (no_observation) → `db/AccountClosureCaseCreationTest.php` — Asserts that the venture7_account_closure_request table exposes the co
- `GEN-0331` **db** (no_observation) → `db/DeliveryAddressChangeRequestSalesforceCaseTest.php` — Asserts the venture7_location_request table declares the location_name
- `GEN-0332` **ui** (no_observation) → `ui/StorefrontAccountServicesDeliveryDaysUpdateSalesforceCaseTest.xml` — After submitting the Delivery Days update form with specific values th
- `GEN-0333` **ui** (no_observation) → `ui/AccountServicesNewLocationWizardAllStepsSalesforceCaseTest.xml` — After completing and submitting all 4 steps of the New Location wizard
- `GEN-0334` **ui** (no_observation) → `ui/StorefrontAccountServicesContactUsSubmissionTest.xml` — After a logged-in portal customer submits the Account Services Contact
- `GEN-0209` **api** (no_observation) → `api/AtlasLocationDeletionInvalidIdTest_0209.php` — Asserts that POSTing an Atlas-relayed deletion request with a non-exis
- `GEN-0255` **ui** (no_observation) → `ui/StorefrontCheckoutInvalidPoNumberFormatValidationTest_0255.xml` — Entering PO number '123-ABC1' (which exceeds the configured ###-XXX ma
- `GEN-0275` **ui** (no_observation) → `ui/StorefrontProductTabLoadsWithinThreeSecondsTest.xml` — Asserts that after clicking the Product tab on the EspriGas storefront

---
_Manifest: `portal-test-suite/outputs/03_generation.json`; files under `portal-test-suite/tests/<level>/`. Checkpointed every row, safe to resume._
