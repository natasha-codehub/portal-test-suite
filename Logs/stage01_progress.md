# Sentinel · Stage 01 — Test Intent Ingestion (multi-source)

**Status:** DONE
**Updated:** 2026-06-30T20:35:28
**Backend:** Claude Code subscription (`claude_code`)
**Sources:** Regression test bed.xlsx (5 sheets) + regression_suite.xlsx (7 sheets), deduped

| metric | value |
|---|---|
| candidates classified | 349 / 349 (100%) |
| test intents produced | 334 |
| section headers / noise | 8 / 7 |
| errors (skipped) | 0 |
| rate-limit pauses | 9 |



## Latest intents
- `TI-0327` salesforce — Complete the portal onboarding form and trigger submission so that all
- `TI-0328` salesforce — Attempt to place an order as a newly onboarded but not-yet-active user
- `TI-0329` salesforce — Submit a Rush or Standard Delivery order as an active user and simulat
- `TI-0330` account-services — Submit the account closure form from Account Services and verify that 
- `TI-0331` account-services — Submit the delivery address change form from Account Services and veri
- `TI-0332` account-services — Submit the Delivery Days update form via the Account Services portal f
- `TI-0333` account-services — Complete all 4 steps of the 'New Location' wizard in Account Services 
- `TI-0334` account-services — Submit a Contact Us request form from the Account Services portal sect

---
_Output: `portal-test-suite/outputs/01_test_intents.json` — checkpointed every row, safe to resume._
