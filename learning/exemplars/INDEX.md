# Exemplars — externally-labelled cases only

_197 kept of 334 reconciliations · generated 2026-08-17T19:14:10_

**The rule: an exemplar must carry a label from outside the model's own judgement on that subject.** A human ran the test, or the defect's presence was established by reading real source, or two independent oracles agreed. Model confidence is not a label.

**Rejected as unlabelled: 137** — the majority, and that is the honest state of the evidence rather than a bug. Using them would teach the pipeline to imitate its own unverified output.

| label source | n |
|---|---|
| `human` | 170 |
| `code` | 26 |
| `two_oracles` | 1 |

| label | n |
|---|---|
| `human_pass` | 163 |
| `live` | 12 |
| `external_or_elsewhere` | 8 |
| `human_fail` | 7 |
| `dormant` | 3 |
| `fixed` | 3 |
| `confirmed_defect` | 1 |

## Cases

| subject | skill | decision | label | source |
|---|---|---|---|---|
| `TI-0001` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0002` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0003` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0004` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0005` | reconcile | `behavior_regressed` | `confirmed_defect` | two_oracles |
| `TI-0006` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0007` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0008` | reconcile | `agree` | `human_pass` | human |
| `TI-0009` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0010` | reconcile | `agree` | `human_pass` | human |
| `TI-0011` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0012` | reconcile | `agree` | `human_pass` | human |
| `TI-0013` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0014` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0015` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0016` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0017` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0018` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0019` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0020` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0021` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0022` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0023` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0024` | reconcile | `agree` | `human_pass` | human |
| `TI-0026` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0027` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0028` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0029` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0030` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0031` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0032` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0033` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0034` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0035` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0036` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0037` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0038` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0039` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0040` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0041` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0042` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0043` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0044` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0045` | reconcile | `behavior_regressed` | `external_or_elsewhere` | code |
| `TI-0046` | reconcile | `agree` | `human_pass` | human |
| `TI-0047` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0048` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0050` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0051` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0052` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0053` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0054` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0055` | reconcile | `agree` | `human_pass` | human |
| `TI-0056` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0057` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0058` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0059` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0060` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0061` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0062` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0063` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0064` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0065` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0067` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0068` | reconcile | `no_observation` | `human_fail` | human |
| `TI-0069` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0070` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0071` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0072` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0081` | reconcile | `behavior_regressed` | `dormant` | code |
| `TI-0086` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0087` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0088` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0089` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0091` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0092` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0093` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0094` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0095` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0096` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0097` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0098` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0099` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0100` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0101` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0102` | reconcile | `human_review` | `human_pass` | human |
| `TI-0103` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0104` | reconcile | `behavior_regressed` | `external_or_elsewhere` | code |
| `TI-0105` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0106` | reconcile | `behavior_regressed` | `external_or_elsewhere` | code |
| `TI-0107` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0108` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0109` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0110` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0111` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0112` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0113` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0114` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0115` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0116` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0117` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0118` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0119` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0120` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0121` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0126` | reconcile | `behavior_regressed` | `fixed` | code |
| `TI-0128` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0129` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0130` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0131` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0146` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0147` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0148` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0151` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0152` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0154` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0155` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0156` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0157` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0158` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0159` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0161` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0162` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0163` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0164` | reconcile | `behavior_regressed` | `dormant` | code |
| `TI-0165` | reconcile | `behavior_regressed` | `dormant` | code |
| `TI-0166` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0167` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0168` | reconcile | `behavior_regressed` | `fixed` | code |
| `TI-0169` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0170` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0171` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0172` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0173` | reconcile | `agree` | `human_pass` | human |
| `TI-0174` | reconcile | `agree` | `human_pass` | human |
| `TI-0175` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0176` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0179` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0181` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0182` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0183` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0186` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0187` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0188` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0189` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0190` | reconcile | `human_review` | `human_pass` | human |
| `TI-0191` | reconcile | `behavior_regressed` | `human_pass` | human |
| `TI-0200` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0202` | reconcile | `behavior_regressed` | `fixed` | code |
| `TI-0207` | reconcile | `behavior_regressed` | `external_or_elsewhere` | code |
| `TI-0218` | reconcile | `no_observation` | `external_or_elsewhere` | code |
| `TI-0219` | reconcile | `behavior_regressed` | `external_or_elsewhere` | code |
| `TI-0220` | reconcile | `human_review` | `external_or_elsewhere` | code |
| `TI-0224` | reconcile | `behavior_regressed` | `external_or_elsewhere` | code |
| `TI-0271` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0272` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0273` | reconcile | `no_observation` | `human_fail` | human |
| `TI-0274` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0275` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0276` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0277` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0278` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0279` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0280` | reconcile | `no_observation` | `human_fail` | human |
| `TI-0281` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0282` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0283` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0284` | reconcile | `no_observation` | `human_fail` | human |
| `TI-0285` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0286` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0287` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0288` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0289` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0290` | reconcile | `no_observation` | `human_fail` | human |
| `TI-0291` | reconcile | `no_observation` | `human_fail` | human |
| `TI-0292` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0293` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0294` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0295` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0296` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0297` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0298` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0299` | reconcile | `no_observation` | `human_fail` | human |
| `TI-0300` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0301` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0302` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0303` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0304` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0305` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0306` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0307` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0308` | reconcile | `no_observation` | `human_pass` | human |
| `TI-0330` | reconcile | `human_review` | `live` | code |
| `TI-0331` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0332` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0333` | reconcile | `behavior_regressed` | `live` | code |
| `TI-0334` | reconcile | `behavior_regressed` | `live` | code |
