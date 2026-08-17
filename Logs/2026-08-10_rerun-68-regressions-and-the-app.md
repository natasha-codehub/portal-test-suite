# Sentinel · 2026-08-10 — Reconciliation re-run: 33 → 68 regressions, and the shareable app

**Status:** DONE — stage 02 re-run complete (334/334, 0 errors), app built and sharing wired
**Related:** [[Sentinel-Portal]] · [[stage02_regressions]] · [[2026-08-07_steady-state-05-06]]

---

## The headline

Reconciling against the full log corpus (Jun 21–27 **plus** Jul 30–Aug 6) **doubled the regression count**.

| | previous | now |
|---|---|---|
| behavior_regressed | 33 | **68** |
| no_observation | 283 | 251 |
| agree | 18 | 11 |
| human_review | 0 | 4 |
| spec_outdated | 0 | 0 |

**40 newly flagged · 5 no longer regressed · 5 other decision moves.** The previous output is kept at `02_reconciliation.json.bak-pre-aug07-rerun`, and the app diffs against it automatically.

By feature area: checkout 20 · onboarding 12 · orders 12 · account-services 7 · wallet 5 · nav-integration 5 · location 2 · salesforce 2 · users/dashboard/profile 1 each.

## 68 regressions are not 68 bugs

Roughly **14 log clusters explain all of them**. That's the number that actually matters:

| cluster | tests | what |
|---|---|---|
| `OBS-0012` | 19 | `saveOrderImportLog` `date()` argument bug |
| `OBS-0015` | 16 | Stripe: reading property `last4` on null |
| **`OBS-4137`** 🆕 | 16 | **`Undefined array key "region_code"`** in `Venture7\BusinessAccount\Model\CaseLookup.php` |
| **`OBS-4134`** 🆕 | 16 | **`Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()`** |
| `OBS-0005` | 16 | `Invoice\Item::setOrderItem()` TypeError |
| `OBS-0002` | 11 | `Undefined array key "exp_month"` |
| `OBS-0010` / `OBS-0037` | 9 each | `NoSuchEntityException: No such entity with addressId` |
| `OBS-0004` | 6 | `DeleteOrphanedLocation`: parent id mismatch |

**Two of the top five are new**, straight from the August logs — and both look like genuine code defects rather than environment noise. Those are where I'd start.

## Two caveats that matter

**1. Confidence dropped sharply.** Average is **0.67**, and **39 of the 68 sit below 0.7** — against 0.77 average with only 6 below on the first run. More evidence produced more *tentative* matches, not just more confident ones. The sub-0.7 majority should be read as "worth a human eyeball", not as confirmed defects.

**2. Card declines are probably over-flagged.** Several regressions cite clusters like `OBS-4132` / `OBS-0013` / `OBS-0007` — *"Your card was declined"*, *"insufficient funds"*. For test cards that is **correct** Stripe behaviour, not a bug. The four new `human_review` rows (TI-0102, TI-0190, TI-0220, TI-0330) flag this themselves, which is the reconciler being appropriately honest. Before the next run, `prompts/02_reconciliation.md` should say: treat a decline as expected behaviour unless the intent is specifically about decline handling.

## Still outstanding

**Stages 03/04 reflect the OLD reconciliation.** The 40 newly-regressed intents have tests generated against their *previous* verdict, so they may not assert the corrected behaviour. The fix is a **targeted** stage-03 re-run over just the changed intents — not all 334.

## The app

Regression results now live in a proper interface, built to match the original prototype's information architecture (read from `ui/src/`, since the Vercel URL is a client-side SPA that serves only a shell).

It's a **generator**, not a hand-kept page: `scripts/build_app.py`, deterministic, no LLM. Re-run it after any pipeline pass. Six chapters — Overview · **Regressions** · **What changed** · All intents · Log failures · Change impact — same dark palette and tab structure as the prototype, so it reads as the same product.

Two views earn their place:

- **Root causes** — regressions grouped by the cluster behind them, ranked by how many failing tests each explains. Fixing the top row clears the most tests.
- **What changed** — new vs resolved vs moved, against the previous run. This is the one that makes a *recurring* activity tolerable: nobody re-reads 68 rows to find the 40 that are new.

### Sharing it outside Claude

The claude.ai artifact link needs a Claude account, so it's no use to the wider team. The build therefore emits **two** files:

- `reports/sentinel-app.html` — a complete standalone document (doctype, `charset=utf-8`, print stylesheet). **This is the one to share.**
- `reports/sentinel-app.artifact.html` — the same body as a bare fragment, only for the Artifact publisher, which supplies its own wrapper.

That split isn't fussiness. Sharing the fragment would mean quirks mode and **mojibake on every em dash, arrow and emoji**, because nothing would declare the encoding.

`--publish-to <folder>` drops the standalone page, a dated snapshot, and a reader's guide into a folder — intended to be a synced SharePoint library. Verified: **0 external requests**, so it works offline forever once downloaded.

Expectation to set with the team: **SharePoint will most likely download the file rather than render it** — a tenant security setting, not a fault. It opens fine from the download, which is why `READ-ME-FIRST.md` leads with exactly that.

Circulation note: no customer names, emails or addresses (the PII scrubbing holds), but it does quote internal server paths and a few order numbers. Internal only.
