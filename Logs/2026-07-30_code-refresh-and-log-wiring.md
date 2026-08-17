# Sentinel · 2026-07-30 — Code refresh, live-log wiring, and an ID provenance fix

**Status:** structural work DONE · stages 05/06 rewrite PAUSED (resuming next session)
**Scope:** no LLM stages re-run — this was plumbing plus one real bug fix
**Related:** [[Sentinel-Portal]] · [[stage02_regressions]] · [[stage03_generation]] · [[stage04_progress]]

---

## 1. The "refreshed code" turned out to be a no-op

A fresh clone of the portal landed in `Portal_QA_APP/Magento%20Portal/`. Compared against the existing `portal-app/`:

| check | result |
|---|---|
| `app/code` files differing | **0**, across all 92 modules |
| modules added / removed | 0 / 0 |
| only delta | a stray `venture7_business_account.css.bkk` present in the **old** copy |
| new root files upstream | `grant-atlas-acl-resource.php`, `maintenance.html` |

**So all 334 generated tests remain correctly grounded** — nothing they assert against moved. Nothing needed regenerating.

**Decision:** `portal-app/` stays the single code root and gets refreshed in place; `paths.CODE_DIR` is unchanged. `Portal_QA_APP` is a redundant clone (git repo with zero commits). Its folder name contains a URL-encoded space (`%20`) — worth renaming if it's kept, since that reliably breaks path handling later.

## 2. Logs now read from the live app tree

Previously observations came only from the frozen `portal-inputs/Logs/` set (Jun 21–27). New logs are being dropped into the app's own `var/` folder, so `paths.py` gained a `log_sources()` helper: **frozen historical set first, then `portal-app/var/` and `portal-app/var/log/`**, skipping whatever doesn't exist.

`var/log/` doesn't exist yet — it is skipped cleanly and will be picked up automatically once created. Verified reading **14 files** (13 historical + `exception_30Jul26.log`).

**Decision:** keep both sources rather than switching to `var/` only — the Jun 21–27 history is what the 33 known regressions were derived from, and discarding it would orphan their evidence.

## 3. ⚠️ Found and fixed a latent provenance bug

This is the important part of the session.

**Observation IDs were positional.** Stage 1b sorted clusters by severity then frequency and numbered them `OBS-0001…OBS-4130` by position. That means *any* change to the log set renumbers everything.

Adding one 139-line log file:

- renumbered **4,119 of 4,130 clusters**
- silently repointed **30 of the 40 `OBS-` IDs cited by the completed Stage 02 output**
- `OBS-0012` — the single most-cited cluster, the AutoInvoice `saveOrderImportLog` date() bug backing 16 regressions — **became a credit-card decline**

No error, no warning. Every regression's evidence trail would have quietly started pointing at the wrong bug, and the reports built on top of it would have looked perfectly fine.

**Fix:** an append-only ID registry (`data/fixtures/obs_id_registry.json`). Each cluster's identity is keyed on level + exception type + sample message; the registry pins it to the ID it was first assigned, and only genuinely new clusters draw a fresh number. It self-seeds from an existing fixture on first run, so no historical IDs were lost.

**Verified after rebuild:** 0 IDs repointed · 0 baseline IDs lost · all 40 Stage-02 citations intact · 1 new ID appended.

> **Do not delete `obs_id_registry.json`.** Any future change to log clustering or message normalization must preserve it, or this bug comes straight back.

## 4. What the Jul 30 log actually shows

**Caveat first:** it is 139 lines of `exception.log` only — no `system.log`. A cluster *not* appearing is therefore **not** evidence it was fixed.

4,130 → 4,131 clusters; 38 → 39 CRITICAL/ERROR. Three clusters touched:

| id | level | area | what |
|---|---|---|---|
| `OBS-0018` | ERROR | product | GraphQL `Field "visibility" is not defined by type ProductAttributeFilterInput` — occ 3→4, **re-fired, still broken a month on** |
| `OBS-0019` | ERROR | — | `'search' or 'filter' input argument is required` — occ 3→4, **re-fired** |
| `OBS-4131` | CRITICAL | checkout | **NEW** — Stripe `CardException` "Your card was declined" ×1. Plausibly a legitimate test decline rather than a defect |

The large regression clusters (`OBS-0012` AutoInvoice, `OBS-0005`) did not appear — but see the caveat.

**Exactly one existing test is implicated:** `tests/api/ProductCatalogPriceIntegrityTest.php` (TI-0003 / GEN-0003, `behavior_regressed`, Stage-04 composite 63.4) cites `OBS-0018`, which just re-fired. That confirms the test is still correctly aimed at a live bug.

## 5. Next session — stages 05/06

Confirmed as the next real work item. **Nothing has been edited yet**, so there is no half-finished code to reconcile. Design exploration is done, and the findings below are what shape the build:

- **`grounded_in` is only half usable as a file index.** Of 103 distinct non-OBS refs, only **53 resolve to real files**; the rest are freeform prose ("TI-0016 preconditions: …", "sales_order (core Magento table)") or core `magento/module-*` paths that aren't vendored. **24 tests have no `grounded_in` at all.**
- **Coverage gap: only 27 of 92 modules have any grounding — 66 map to zero tests.** A diff touching those yields nothing from `grounded_in` alone, so the map needs `FEATURE_MODULE_HINTS` (feature area → module) and OBS → source module as additional indexes.
- Grounding is heavily concentrated: `Mageplaza/Osc` accounts for 166 refs, then Venture7 ContactPortalSalesforce (101), AutoInvoice (79), BusinessAccount (63).
- The map should be **multi-index**, not the demo's flat `Class::method → [ids]`: by file, module, symbol, table, config path, endpoint, and MFTF section — plus a per-test detail block. Test file headers conveniently carry `rec_id` / `intent_id` / `decision` / cited `OBS-` IDs as doc comments, usable as a cross-check.

**Order of work:** build the map → rewrite Stage 05 (+ its prompt) → rewrite Stage 06 (+ its prompt) → verify end-to-end with a synthetic diff.

Worth noting: with `app/code` unchanged, Stage 05 has nothing to react to right now. Its value arrives on the **next real code change** — this work is about being ready for it.
