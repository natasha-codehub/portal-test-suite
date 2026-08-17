# Sentinel · Run ledger

_2 run(s) recorded · generated 2026-08-17T19:27:41_

Every run is a scorecard. A metric is compared **only** when everything it depends on is unchanged — the intent set, the observation set, the code fingerprint, and the content fingerprint of each skill's script and prompt. Anything else is marked incomparable with the reason, because a per-suite average across a changed population is a definition change, not progress.

## Runs

| run | trigger | intents | regressed | tests | composite avg | precision |
|---|---|---|---|---|---|---|
| `2026-08-17T18:17:47` | critique loop pilot: 27 FAIL-gated tests regenerated + re-scored | 334 | 68 | 334 | 66.34 | 0.7273 |
| `2026-08-17T19:27:41` | P2 complete: lessons + exemplars + learning chapter; lesson #1 benched twice, not activated | 334 | 68 | 334 | 66.34 | 0.7273 |

## Diff — `2026-08-17T18:17:47` → `2026-08-17T19:27:41`

**Skills changed:** `reconcile` (6c77c1db5736 → cbcee92bca08)

| metric | before | after | comparable? |
|---|---|---|---|
| `counts.decisions` | agree 11 · behavior_regressed 68 · human_review 4 · no_observation 251 | agree 11 · behavior_regressed 68 · human_review 4 · no_observation 251 | ⚠️ no — changed: `skills.reconcile` |
| `quality.composite_avg` | 66.34 | 66.34 | ✅ yes |
| `quality.gates` | FAIL 2 · PASS 2 · REVIEW 214 · WARN 116 | FAIL 2 · PASS 2 · REVIEW 214 · WARN 116 | ✅ yes |
| `quality.by_level` | api 65.93 · config 64.1 · db 70.97 · ui 64.52 · unit 81.45 | api 65.93 · config 64.1 · db 70.97 · ui 64.52 · unit 81.45 | ✅ yes |
| `oracle.conclusions` | CONFIRMED_BY_BOTH 1 · LOG_CONFIRMED 46 · SILENT_NEEDS_CODE_CHECK 21 | CONFIRMED_BY_BOTH 1 · LOG_CONFIRMED 46 · SILENT_NEEDS_CODE_CHECK 21 | ⚠️ no — changed: `skills.reconcile` |
| `prescribe.recommendations` | needs_human 6 · not_a_code_defect 18 · propose_close_regression 2 · propose_fix 3 | needs_human 6 · not_a_code_defect 18 · propose_close_regression 2 · propose_fix 3 | ✅ yes |
| `calibration.global_precision` | 0.7273 | 0.7273 | ⚠️ no — changed: `skills.reconcile` |
