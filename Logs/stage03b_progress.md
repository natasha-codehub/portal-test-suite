# Sentinel · Stage 03b — MFTF custom-entity grounding

**Status:** DONE
**Updated:** 2026-07-08T15:23:04
**Backend:** Claude Code subscription (`claude_code`) · Model: `claude-sonnet-4-6`
**Grounding:** real portal `.phtml` templates from `portal-app/`

| metric | value |
|---|---|
| entities built | 30 / 30 (100%) |
| sections | 25 |
| action groups | 5 |
| low-confidence (<0.5) | 25 |
| errors (skipped) | 0 |
| rate-limit pauses | 0 |



## Latest built
- `AddSimpleProductToOrderActionGroup` (actionGroup) conf=0.15 [0/9 grounded] — The provided Venture7\NavOrderEntry source files (viewlogs.phtml, deli
- `ClickSubmitOrderActionGroup` (actionGroup) conf=0.25 [0/1 grounded] — None of the provided Venture7\NavOrderEntry admin source files relate 
- `NavigateToNewOrderPageExistingCustomerActionGroup` (actionGroup) conf=0.20 [0/5 grounded] — None of the supplied source files render the storefront 'New Order' pa
- `OpenOrderByIdActionGroup` (actionGroup) conf=0.25 [0/3 grounded] — None of the supplied Venture7\NavOrderEntry admin sources (SO change-l
- `PayNowBlackoutSection` (section) conf=0.75 [1/2 grounded] — blackoutOverlay is grounded directly on #paynow-processing-overlay (wi
- `PayNowPaymentSection` (section) conf=0.65 [3/4 grounded] — cardNumber/cardExpiry/cardCvv grounded via CSS selectors in payment.ph
- `PayNowConfirmationSection` (section) conf=0.35 [0/1 grounded] — payment.phtml defines #paynow-modal with .paynow-form/.payment-form (h
- `PayNowButtonSection` (section) conf=0.35 [1/4 grounded] — invoiceBalanceDue is grounded on the confirmed #my-orders-table id and

---
_Manifest: `portal-test-suite/outputs/03b_mftf_entities.json`; files under `portal-test-suite/tests/ui/{Section,ActionGroup}/`._
