# ⚠️ These files came from a SYNTHETIC verification patch — do not merge them

The two updated tests currently in this folder were produced on 2026-08-07 while
verifying the stages 05/06 rewrite end to end. They respond to a **hand-written
patch that was never applied to the portal**:

- `venture7_invoice_log.bp_order_number` renamed to `bp_order_no`
- a new `retry_count` column added
- `OrderImportLogManagement::saveOrderImportLog()` no longer calling
  `date('Y-m-d H:i:s', strtotime($orderNumber))`

**None of that is true of the real codebase.** `bp_order_number` still exists and
`bp_order_no` does not, so copying these over
`portal-test-suite/tests/db/` would break two working tests.

The run is kept as a worked example of the pipeline behaving correctly: 10 tests
impacted, only 2 needing edits, and 8 correctly left alone because the patch
*fixed* the OBS-0012 bug they were written to catch. See `../06_pr_comment.md`.

Delete this folder's contents before the first real change comes through, or just
run stage 06 with `--fresh` — it will overwrite them.

Reproduce with:

```
uv run python agents/05_change_impact.py --diff <patch> --max-candidates 12 --fresh
uv run python agents/06_test_update.py --fresh
```
