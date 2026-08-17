# Sentinel · Stage 04 — Evaluation (quality gate)

**Status:** DONE
**Updated:** 2026-08-17T18:17:01
**Backend:** Claude Code subscription (`claude_code`) · Model: `claude-sonnet-4-6`
**Grades:** stage-3 tests vs the reconciled expected behavior + real portal source

| metric | value |
|---|---|
| tests scored | 334 / 334 (100%) |
| avg composite | 66.3 / 100 |
| PASS (≥85) | 2 |
| WARN (70–84) | 116 |
| REVIEW (50–69) | 214 |
| FAIL (<50) | 2 |
| errors (skipped) | 0 |
| rate-limit pauses | 0 |



## Latest scored
- `EVAL-0122` **ui** [WARN 80] (no_observation) — The test asserts the exact reconciled error message and avoids hallucinating cus
- `EVAL-0125` **ui** [REVIEW 68] (no_observation) — The test delays a secondary, manually-triggered customer-data AJAX reload rather
- `EVAL-0134` **ui** [WARN 77] (no_observation) — The test correctly stages the full CTA visibility → click-to-checkout → logout/r
- `EVAL-0155` **ui** [FAIL 44] (no_observation) — Nearly every custom selector attribute (e.g. selector="{{"//a[normalize-space(te
- `EVAL-0211` **api** [WARN 79] (no_observation) — The test asserts the response contract and DB deletion precisely and grounds its
- `EVAL-0260` **ui** [REVIEW 50] (no_observation) — The test honestly documents that the core reconciled behavior (device-level scre
- `EVAL-0261` **ui** [REVIEW 52] (no_observation) — The test is an honest engineering workaround for an untestable OS-level intent, 
- `EVAL-0310` **ui** [REVIEW 58] (no_observation) — The test cannot actually create or verify the IE11 precondition it's meant to te

---
_Scores: `portal-test-suite/outputs/04_eval_scores.json`. Checkpointed every row, safe to resume._
_Note: `ui` (MFTF) tests are scored statically — not executed here (no `vendor/`, no live instance); selectors need live-DOM verification._
