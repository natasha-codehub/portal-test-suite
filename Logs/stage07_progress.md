# Sentinel · Stage 07 — Prescribe (fix proposals)

**Status:** DONE
**Updated:** 2026-08-11T15:19:02
**Backend:** Claude Code subscription (`claude_code`) · Model: `claude-sonnet-4-6`
**Read-only:** nothing under `portal-app` is written; proposals are suggestions only.

| metric | value |
|---|---|
| clusters judged | 29 / 17 |
| propose_fix | 3 |
| propose_close_regression | 2 |
| not_a_code_defect | 18 |
| needs_human | 6 |
| errors (skipped) | 0 |
| rate-limit pauses | 0 |



## Latest judged
- `OBS-0017` **not_a_code_defect** [EXTERNAL_OR_ELSEWHERE] 1 tests — External origin (gateway_response); not a defect in this codebase.
- `OBS-0020` **not_a_code_defect** [EXTERNAL_OR_ELSEWHERE] 1 tests — External origin (gateway_response); not a defect in this codebase.
- `OBS-0021` **not_a_code_defect** [EXTERNAL_OR_ELSEWHERE] 1 tests — External origin (gateway_response); not a defect in this codebase.
- `OBS-0022` **not_a_code_defect** [EXTERNAL_OR_ELSEWHERE] 1 tests — External origin (gateway_response); not a defect in this codebase.
- `OBS-0033` **not_a_code_defect** [EXTERNAL_OR_ELSEWHERE] 1 tests — External origin (gateway_response); not a defect in this codebase.
- `OBS-0034` **not_a_code_defect** [EXTERNAL_OR_ELSEWHERE] 1 tests — External origin (gateway_response); not a defect in this codebase.
- `OBS-0055` **needs_human** [NOT_LOCATED] 1 tests — No located defect site, so no fix can responsibly be proposed.
- `OBS-4149` **not_a_code_defect** [EXTERNAL_OR_ELSEWHERE] 1 tests — External origin (gateway_response); not a defect in this codebase.

---
_Proposals: `portal-test-suite/outputs/07_fix_proposals/` · machine-readable
`outputs/07_prescriptions.json`. Checkpointed every cluster, safe to resume._
