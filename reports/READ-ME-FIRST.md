# Sentinel — regression report for the EspriGas portal

## How to open it

Click **`sentinel-app.html`** → if SharePoint offers **Download**, take it, then open the
downloaded file in any browser.

SharePoint usually downloads `.html` files rather than displaying them — that's a tenant
security setting, not a problem with the file. The report is a **single self-contained page**:
no server, no login, no internet connection needed. Once downloaded it works offline and keeps
working forever.

Nothing to install. Any browser. It also prints cleanly to PDF (Ctrl+P) if you need to paste
sections into a deck — the dark theme drops out automatically and expanded detail stays visible.

## What's in it

Tabs across the top:

| Tab | What it answers |
|---|---|
| **Overview** | How many tests, how much log evidence, how many regressions |
| **Regressions** | **Start here.** The bugs found, grouped by root cause |
| **What changed** | What's new since the previous run — read this if you saw the last one |
| **All intents** | Every test case, filterable |
| **Log failures** | Every CRITICAL/ERROR in the logs — the underlying evidence |
| **Change impact** | Which tests a code change affects |

**Read the Regressions tab first**, and specifically the **Root causes** table at the top. A
regression here means *the specification is right and the system is behaving wrong*. The
generated test asserts the **correct** behaviour, so it is **supposed to fail** until the bug is
fixed — a failing test is the finding, not a broken test.

Root causes matters because 68 regressions are not 68 bugs. A handful of log clusters explain
most of them, ranked by how many failing tests each one accounts for. Fixing the top row clears
the most tests.

Click any row to expand it: the log evidence with timestamps and occurrence counts, what the
spec expected, what the system actually did, and the test that guards it.

## Reading the labels

- **regressed** — spec right, system wrong. A real defect.
- **no observation** — the logs say nothing about this case either way. Not a pass; just unproven.
- **agree** — spec and observed behaviour match.
- **PASS / WARN / REVIEW / FAIL** — how good the *generated test* is, not whether the feature
  works. `ui` tests are capped lower on purpose: they can't be executed in this environment, so
  their selectors still need checking against a live page.

## Caveats worth knowing

- `ui` (browser) tests are **structural skeletons**. They have not been run and their selectors
  need verifying against a running instance.
- **Confidence** is shown per regression. Anything below 0.7 deserves a human look before it is
  treated as confirmed.
- Log evidence covers **21–27 June and 30 July–6 August 2026**. A bug not appearing here may
  simply not have occurred in that window — absence is not proof of a fix.

## Circulation

Internal only. The report quotes production log lines, which include server file paths and a
few order numbers. No customer names, emails or addresses are included. Please don't post it
anywhere public.

---

Regenerated from the pipeline, not maintained by hand — `scripts/build_app.py`. The date it was
built is in the page footer. Questions → Natasha.
