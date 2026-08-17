---
benched: 2026-08-17
slug: external-service-message-is-not-a-defect
skill: reconcile
status: draft
created: 2026-08-17
origin: prescribe (2026-08-11) judged 29 cited clusters against the real portal source and returned not_a_code_defect for 18 of them, every one an external-service or infrastructure message with no defect site in app/code. calibrate (2026-08-17) then measured the cost: regressions citing an external-origin cluster are corroborated only 33% of the time versus 77% for app-code-only citations - a 44-point precision gap, the widest of any scope measured.
evidence_precision_external: 0.33
evidence_precision_app_code: 0.77
bench_target: TI-0045, TI-0104, TI-0106, TI-0191
bench_control: TI-0004, TI-0040, TI-0051, TI-0056, TI-0113, TI-0186, TI-0207, TI-0331
bench_notes: Attempt 1 broke TI-0207 and TI-0331; an explicit non-application clause fixed TI-0331. Attempt 2 still breaks TI-0207, whose trial answer (agree) is arguably CORRECT - its spec says Atlas should log the parent-id mismatch and withhold deletion, so OBS-0004 firing is expected - but it reached that answer by DROPPING citations, which is the over-generalisation the clause exists to prevent. Not activated. Two known bench flaws: (a) targets were derived as "no corroborating code verdict", which wrongly included TI-0045 whose OBS-0015 is our own Card.php bug rated UNKNOWN; (b) controls were derived from code verdicts, so TI-0207 (a negative-path test where the logged error IS the pass condition) should probably never have been a control. Do NOT fix this by relaxing the gate - rebuild the control set from human-verified subjects, or forbid citation-dropping in the lesson text.
bench_result: fail (2 attempts): 1 control(s) also changed — cannot separate the lesson from noise, or the lesson is too broad
---
A message produced by an **external service** is that service reporting its own state, not a defect in
this codebase. Do not raise `behavior_regressed` on such a cluster unless the intent is specifically
about how our code *handles* that response. Four families seen here:

- **Gateway responses** — "card was declined", "insufficient funds", "card has expired", "the payment
  failed". Stripe rejecting a test card. These recur forever, so recurrence proves nothing.
- **Mail/SMTP** — "550 … does not match a verified Sender Identity". Fixed in config, not PHP.
- **Deploy/permissions** — `generated/code` interceptor failures, "directory is not writable".
- **Scanner probes** — "path is not allowed: media/…" for `wp-admin`, `.env`, `.kube/config`.

The discriminator is **where the message is produced**, not how often it appears.

**This lesson does NOT apply to anything our own code emits.** A message from `Venture7/*`,
`EspriModule/*`, `StripeIntegration/*` or any other `app/code` class — a PHP warning, a TypeError, an
undefined array key, a custom `Error:` log line — is OUR defect and must still be flagged
`behavior_regressed` exactly as before. Do not use this lesson to drop such a cluster, to decide a
logged failure is "routine", or to reduce the observations you cite. It narrows one specific
false-positive; it changes nothing else about how you judge evidence.
