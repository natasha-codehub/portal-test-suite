# Sentinel · Calibration — does the pipeline's confidence predict anything?

**Run:** 2026-08-17T18:17:47  
**Evidence:** 66 of 68 regression calls have independent evidence — 48 corroborated, 18 contradicted, 2 uninformative.  
**Global precision:** **72.7%**

Evidence is the code verdict `prescribe` produced for each cited cluster: `LIVE`/`DORMANT` corroborates the regression call, `FIXED`/`EXTERNAL_OR_ELSEWHERE` contradicts it, and `UNKNOWN`/`NOT_LOCATED` counts as neither. This is the best evidence available, **not** ground truth — an execution oracle would supersede it.

## ⚠ Flat scopes — measured and found to carry no signal

These are reported rather than mined, because emitting deltas from a flat scope manufactures precision that isn't there:

- `confidence_band` — precision spread 76.9%

## `feature_area`

| value | n | corroborated | contradicted | precision | delta | support |
|---|---|---|---|---|---|---|
| `checkout` | 20 | 16 | 4 | 80% | +0.016 | ok |
| `onboarding` | 12 | 8 | 4 | 67% | -0.012 | ok |
| `orders` | 12 | 12 | 0 | 100% | +0.053 | ok |
| `account-services` | 7 | 7 | 0 | 100% | +0.044 | ok |
| `wallet` | 5 | 0 | 5 | 0% | -0.100 | ok |
| `nav-integration` | 4 | 4 | 0 | 100% | +0.000 | insufficient_evidence |
| `salesforce` | 2 | 0 | 2 | 0% | +0.000 | insufficient_evidence |
| `users` | 1 | 0 | 1 | 0% | +0.000 | insufficient_evidence |
| `dashboard` | 1 | 0 | 1 | 0% | +0.000 | insufficient_evidence |
| `profile` | 1 | 1 | 0 | 100% | +0.000 | insufficient_evidence |
| `location` | 1 | 0 | 1 | 0% | +0.000 | insufficient_evidence |

## `confidence_band`  — FLAT

| value | n | corroborated | contradicted | precision | delta | support |
|---|---|---|---|---|---|---|
| `0.60-0.69` | 27 | 20 | 7 | 74% | +0.000 | flat_no_signal |
| `0.70-0.79` | 26 | 20 | 6 | 77% | +0.000 | flat_no_signal |
| `<0.60` | 11 | 8 | 3 | 73% | +0.000 | flat_no_signal |
| `>=0.80` | 2 | 0 | 2 | 0% | +0.000 | flat_no_signal |

## `cited_origin`

| value | n | corroborated | contradicted | precision | delta | support |
|---|---|---|---|---|---|---|
| `app_code_only` | 60 | 46 | 14 | 77% | +0.010 | ok |
| `external` | 6 | 2 | 4 | 33% | -0.059 | ok |

## `n_cited`

| value | n | corroborated | contradicted | precision | delta | support |
|---|---|---|---|---|---|---|
| `1` | 25 | 21 | 4 | 84% | +0.026 | ok |
| `2` | 24 | 16 | 8 | 67% | -0.014 | ok |
| `3+` | 16 | 10 | 6 | 62% | -0.021 | ok |
| `5+` | 1 | 1 | 0 | 100% | +0.000 | insufficient_evidence |

## `human`

| value | n | corroborated | contradicted | precision | delta | support |
|---|---|---|---|---|---|---|
| `PASS` | 41 | 32 | 9 | 78% | +0.013 | ok |
| `NONE` | 23 | 15 | 8 | 65% | -0.017 | ok |
| `FAIL` | 2 | 1 | 1 | 50% | +0.000 | insufficient_evidence |

## Applied adjustments

68 of 68 calls moved. **The model's own `confidence` is never overwritten** — `adjusted_confidence` sits beside it with the deltas that produced it, capped at ±0.2 so calibration can reorder triage but never flip a verdict.

| intent | confidence | adjusted | delta | why | evidence |
|---|---|---|---|---|---|
| `TI-0045` | 0.58 | 0.41 | -0.168 | cited_origin=external, n_cited=3+, feature_area=wallet, human=PASS | contradicted |
| `TI-0188` | 0.62 | 0.53 | -0.091 | cited_origin=app_code_only, n_cited=2, feature_area=wallet, human=PASS | contradicted |
| `TI-0189` | 0.62 | 0.53 | -0.091 | cited_origin=app_code_only, n_cited=2, feature_area=wallet, human=PASS | contradicted |
| `TI-0186` | 0.83 | 0.74 | -0.091 | cited_origin=app_code_only, n_cited=2, feature_area=wallet, human=PASS | contradicted |
| `TI-0187` | 0.90 | 0.81 | -0.091 | cited_origin=app_code_only, n_cited=2, feature_area=wallet, human=PASS | contradicted |
| `TI-0317` | 0.55 | 0.47 | -0.082 | cited_origin=external, n_cited=3+, feature_area=checkout, human=NONE | corroborated |
| `TI-0104` | 0.55 | 0.49 | -0.062 | cited_origin=external, n_cited=1, feature_area=onboarding, human=NONE | contradicted |
| `TI-0106` | 0.58 | 0.52 | -0.062 | cited_origin=external, n_cited=1, feature_area=onboarding, human=NONE | contradicted |
| `TI-0182` | 0.68 | 0.65 | -0.030 | cited_origin=external, feature_area=checkout, human=PASS | corroborated |
| `TI-0207` | 0.62 | 0.59 | -0.028 | cited_origin=app_code_only, n_cited=3+, human=NONE | contradicted |
| `TI-0219` | 0.72 | 0.69 | -0.028 | cited_origin=app_code_only, n_cited=3+, human=NONE | contradicted |
| `TI-0224` | 0.72 | 0.69 | -0.028 | cited_origin=app_code_only, n_cited=3+, human=NONE | contradicted |
| `TI-0005` | 0.72 | 0.70 | -0.023 | cited_origin=app_code_only, n_cited=3+, feature_area=onboarding | contradicted |
| `TI-0081` | 0.55 | 0.53 | -0.021 | cited_origin=app_code_only, n_cited=2, human=NONE | corroborated |
| `TI-0270` | 0.62 | 0.60 | -0.021 | cited_origin=app_code_only, n_cited=2, human=NONE | corroborated |
| `TI-0153` | 0.58 | 0.57 | -0.012 | cited_origin=app_code_only, n_cited=3+, feature_area=checkout, human=NONE | corroborated |
| `TI-0193` | 0.62 | 0.61 | -0.012 | cited_origin=app_code_only, n_cited=3+, feature_area=checkout, human=NONE | corroborated |
| `TI-0168` | 0.62 | 0.62 | -0.005 | cited_origin=app_code_only, n_cited=2, feature_area=checkout, human=NONE | contradicted |
| `TI-0202` | 0.72 | 0.72 | -0.005 | cited_origin=app_code_only, n_cited=2, feature_area=checkout, human=NONE | contradicted |
| `TI-0191` | 0.78 | 0.78 | -0.004 | cited_origin=external, n_cited=1, feature_area=checkout, human=PASS | contradicted |
| `TI-0002` | 0.78 | 0.78 | -0.003 | cited_origin=app_code_only, n_cited=2, feature_area=onboarding, human=PASS | contradicted |
| `TI-0034` | 0.62 | 0.62 | +0.002 | cited_origin=app_code_only, n_cited=3+, human=PASS | contradicted |
| `TI-0098` | 0.58 | 0.59 | +0.007 | cited_origin=app_code_only, n_cited=1, feature_area=onboarding, human=NONE | corroborated |
| `TI-0096` | 0.72 | 0.73 | +0.007 | cited_origin=app_code_only, n_cited=1, feature_area=onboarding, human=NONE | corroborated |
| `TI-0056` | 0.72 | 0.73 | +0.009 | cited_origin=app_code_only, n_cited=2, human=PASS | corroborated |
| `TI-0061` | 0.72 | 0.73 | +0.009 | cited_origin=app_code_only, n_cited=2, human=PASS | corroborated |
| `TI-0159` | 0.72 | 0.73 | +0.009 | cited_origin=app_code_only, n_cited=2, human=PASS | uninformative |
| `TI-0331` | 0.62 | 0.64 | +0.015 | cited_origin=app_code_only, n_cited=3+, feature_area=account-services, human=NONE | corroborated |
| `TI-0333` | 0.72 | 0.74 | +0.015 | cited_origin=app_code_only, n_cited=3+, feature_area=account-services, human=NONE | corroborated |
| `TI-0147` | 0.68 | 0.70 | +0.018 | cited_origin=app_code_only, n_cited=3+, feature_area=checkout, human=PASS | corroborated |
| `TI-0040` | 0.72 | 0.74 | +0.018 | cited_origin=app_code_only, n_cited=3+, feature_area=checkout, human=PASS | corroborated |
| `TI-0082` | 0.62 | 0.64 | +0.019 | cited_origin=app_code_only, n_cited=1, human=NONE | uninformative |
| `TI-0126` | 0.62 | 0.64 | +0.019 | cited_origin=app_code_only, n_cited=1, human=NONE | contradicted |
| `TI-0039` | 0.62 | 0.65 | +0.025 | cited_origin=app_code_only, n_cited=2, feature_area=checkout, human=PASS | contradicted |
| `TI-0043` | 0.74 | 0.77 | +0.025 | cited_origin=app_code_only, n_cited=2, feature_area=checkout, human=PASS | corroborated |
| `TI-0165` | 0.68 | 0.71 | +0.032 | cited_origin=app_code_only, n_cited=2, feature_area=orders, human=NONE | corroborated |
| `TI-0164` | 0.72 | 0.75 | +0.032 | cited_origin=app_code_only, n_cited=2, feature_area=orders, human=NONE | corroborated |
| `TI-0179` | 0.68 | 0.71 | +0.035 | cited_origin=app_code_only, n_cited=1, feature_area=checkout, human=NONE | corroborated |
| `TI-0200` | 0.78 | 0.81 | +0.035 | cited_origin=app_code_only, n_cited=1, feature_area=checkout, human=NONE | corroborated |
| `TI-0157` | 0.72 | 0.76 | +0.036 | cited_origin=app_code_only, n_cited=1 | corroborated |

---
_`agents/calibrate.py` · 2026-08-17T18:17:47_
