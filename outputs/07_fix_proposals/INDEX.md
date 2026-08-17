# Fix proposals — ranked

_Generated 2026-08-11T15:19:02 · atlas `bf34dcc4fe24d0c9` · oracle run `2026-08-10T20:28:40`_

**Suggestions for the development team. Nothing in the portal codebase has been changed, and no proposal here has been executed** (no `vendor/`, no live instance).

68 regressions rest on 29 log clusters. Ranked by tests explained × oracle status × site quality.

| recommendation | n |
|---|---|
| `not_a_code_defect` | 18 |
| `needs_human` | 6 |
| `propose_fix` | 3 |
| `propose_close_regression` | 2 |

| code presence | n |
|---|---|
| `EXTERNAL_OR_ELSEWHERE` | 18 |
| `UNKNOWN` | 3 |
| `LIVE` | 2 |
| `FIXED` | 2 |
| `NOT_LOCATED` | 2 |
| `DORMANT` | 1 |
| `CONFLICT_FIRING_BUT_ABSENT` | 1 |

Ordered by what a reviewer can act on: proposed fixes, then regressions that can be closed, then what still needs a person, then signals that were never code defects.

| # | cluster | tests | log | code | recommendation | conf | site |
|---|---|---|---|---|---|---|---|
| 1 | [OBS-0012](OBS-0012.md) | 19 | `LIKELY_RESOLVED` | `DORMANT` | `propose_fix` | 0.85 | `OrderImportLogManagement.php`:46 |
| 2 | [OBS-4137](OBS-4137.md) | 16 | `NEW_IN_LATEST` | `LIVE` | `propose_fix` | 0.85 | `CaseLookup.php`:179 |
| 3 | [OBS-4134](OBS-4134.md) | 16 | `NEW_IN_LATEST` | `LIVE` | `propose_fix` | 0.68 | `Index.php`:79 |
| 4 | [OBS-0002](OBS-0002.md) | 11 | `LIKELY_RESOLVED` | `FIXED` | `propose_close_regression` | 0.82 | `payment_methods.phtml`:126 |
| 5 | [OBS-0009](OBS-0009.md) | 1 | `LIKELY_RESOLVED` | `FIXED` | `propose_close_regression` | 0.55 | `Index.php`:442 |
| 6 | [OBS-0015](OBS-0015.md) | 16 | `CONFIRMED_LIVE` | `UNKNOWN` | `needs_human` | 0.30 | `Card.php`:494 |
| 7 | [OBS-0005](OBS-0005.md) | 16 | `LIKELY_RESOLVED` | `UNKNOWN` | `needs_human` | 0.25 | `InvoiceManagement.php` |
| 8 | [OBS-0010](OBS-0010.md) | 9 | `CONFIRMED_LIVE` | `UNKNOWN` | `needs_human` | 0.20 | `LocationManagement.php` |
| 9 | [OBS-0037](OBS-0037.md) | 9 | `CONFIRMED_LIVE` | `NOT_LOCATED` | `needs_human` | 0.00 | — |
| 10 | [OBS-0682](OBS-0682.md) | 1 | `CONFIRMED_LIVE` | `CONFLICT_FIRING_BUT_ABSENT` | `needs_human` | 0.80 | `DeleteOrphanedLocation.php`:62 |
| 11 | [OBS-0055](OBS-0055.md) | 1 | `CONFIRMED_LIVE` | `NOT_LOCATED` | `needs_human` | 0.00 | — |
| 12 | [OBS-0004](OBS-0004.md) | 6 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.68 | `DeleteOrphanedLocation.php`:100 |
| 13 | [OBS-0016](OBS-0016.md) | 3 | `LIKELY_RESOLVED` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 14 | [OBS-0013](OBS-0013.md) | 2 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 15 | [OBS-0038](OBS-0038.md) | 2 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 16 | [OBS-0007](OBS-0007.md) | 2 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.55 | `PaymentElement.php` |
| 17 | [OBS-4132](OBS-4132.md) | 2 | `NEW_IN_LATEST` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.55 | `PaymentElement.php` |
| 18 | [OBS-0017](OBS-0017.md) | 1 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 19 | [OBS-0020](OBS-0020.md) | 1 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 20 | [OBS-0021](OBS-0021.md) | 1 | `LIKELY_RESOLVED` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 21 | [OBS-0022](OBS-0022.md) | 1 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 22 | [OBS-0033](OBS-0033.md) | 1 | `LIKELY_RESOLVED` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 23 | [OBS-0034](OBS-0034.md) | 1 | `LIKELY_RESOLVED` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 24 | [OBS-4149](OBS-4149.md) | 1 | `NEW_IN_LATEST` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.80 | — |
| 25 | [OBS-4131](OBS-4131.md) | 1 | `NEW_IN_LATEST` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.62 | `PaymentElement.php` |
| 26 | [OBS-4138](OBS-4138.md) | 1 | `NEW_IN_LATEST` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.62 | `PaymentElement.php` |
| 27 | [OBS-0067](OBS-0067.md) | 1 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.60 | `NavEntryManagement.php`:432 |
| 28 | [OBS-0006](OBS-0006.md) | 1 | `CONFIRMED_LIVE` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.55 | `PaymentElement.php` |
| 29 | [OBS-1865](OBS-1865.md) | 1 | `LIKELY_RESOLVED` | `EXTERNAL_OR_ELSEWHERE` | `not_a_code_defect` | 0.30 | `AtlasApi.php`:219 |

## Summaries

- **OBS-0012** (19 tests) — The unguarded `date('Y-m-d', strtotime(...))` pattern at lines 56 and 59 is still present and unfixed; strtotime()'s false return on a malformed date string is fed straight into date()'s typed ?int parameter, producing the exact TypeError in the log. The surrounding `catch (\Throwable)` at line 75 swallows it and returns null, so the log going silent only reflects that no malformed dates have arrived recently, not that the bug was fixed. Minimal fix: check strtotime's result for false and fall back to null before calling date(), contained entirely inside the method (no signature change, given 93 call sites). Recommend also flagging — as a separate, unbundled follow-up — that the broad \Throwable catch here hides all failures behind a silent null return, but that change needs a caller audit before touching, given the blast radius.
- **OBS-4137** (16 tests) — The warning is real and reproducible from the code shown: CaseLookup.php:179 accesses `$data['region_code']` without checking the key exists, and the surrounding `!empty($data)` check at line 178 does not guarantee that key's presence. Because this is a PHP warning rather than a thrown exception, the try/catch does not hide it, but the method silently proceeds with `$regionCode = null` and still returns success status 200. Minimal fix: null-coalesce the array access. Blast radius is a single caller, so keep the fix inside the method; a status-code change for the missing-key case should be proposed separately if desired.
- **OBS-4134** (16 tests) — The controller still contains the exact unguarded call (`Index.php:79`) that matches the logged fatal error verbatim, with no surrounding try/catch — this is a live, present defect (a call to a method that PHP reports does not exist on the injected helper), not a dormant/log-only issue. Minimal safe fix is a `method_exists` guard inside the method (no signature change, effectively no real blast radius); a second, separately-labelled change should surface the now-silent loss of the quote's inactive-state persistence, since hiding it changes caller-visible behaviour.
- **OBS-0002** (11 tests) — The undefined-array-key warning at payment_methods.phtml:126 is already guarded by `?? ''` for both exp_month and exp_year (consistent with guards on the surrounding keys in the same loop). The code in front of me shows the fault fixed, and the log has gone silent — both point the same way here, so I recommend closing the regression, with the caveat that a reviewer should first confirm this guarded version was actually deployed before/during the log window (not merely committed since) and that $method is never a non-array object in this render path.
- **OBS-0009** (1 tests) — The two array_sum() calls visible in getChartData (lines 440-441, 469-470) only ever sum arrays whose elements were explicitly cast to float at push time (432, 434, 461, 463), under a comment block referencing a prior fix ticket (BEV-2555). The specific line the log cites, 442, is now blank in the shown source — the risky statement that once triggered this warning appears to have already been removed or relocated. Absent visibility into the truncated tail of the method (where $invoicedGrandTotel is presumably computed), I judge the defect absent at the located site and recommend closing the regression, contingent on a reviewer confirming the untruncated remainder is equally protected.
- **OBS-0015** (16 tests) — The log points to Card.php:494 inside setDefaultCardStripeLocation, but the quoted code at that exact line is a method call with no property dereference of 'last4' anywhere in it — the actual null-property-read must occur either in the 90 omitted lines building $cardData or inside the called EmailExceedLocations::sendEmail(), neither of which was shown. I cannot confirm presence or absence of the defect from this excerpt and recommend pulling the omitted lines and the sendEmail() implementation before proposing any fix.
- **OBS-0005** (16 tests) — The excerpt given (InvoiceManagement.php:1-70) contains only the constructor and the opening lines of updateInvoiceStatus(); it does not reach the code that actually builds and saves an Invoice\Item, which is where a null OrderItem would have to originate per the stack trace pointing at vendor Relation.php:54. I cannot judge presence or absence of the defect from constructor/import lines alone — the method index confirms unshown methods (invoiceStatusProcess at 97, rest of updateInvoiceStatus past 70) that are the actual candidates. Recommend a human pull those method bodies before any fix is proposed; log silence (LIKELY_RESOLVED, weak) and mixed human verdicts (PASS ×12 / NONE ×4) do not resolve this without seeing the code.
- **OBS-0010** (9 tests) — The located file is plausible (address/location management with several methods touching customer/company addresses), and LOG shows the cluster is still firing (CONFIRMED_LIVE, 7 occurrences through 2026-07-29), with mixed human verdicts (1 FAIL, 3 PASS, 5 NONE) suggesting inconsistent reproduction — consistent with a defect triggered only when addressId is empty/missing on certain flows. However, the actual source excerpt supplied stops at line 70 (imports/properties) and otherwise only lists a method index; none of the candidate methods that would call the address repository by ID are shown with real code. I cannot verify from what's in front of me whether the NoSuchEntityException is guarded, caught, or unguarded, so I cannot judge defect_present as present/absent — this needs the specific method body (likely one of getCustomerLocation, createCustomerAddress, saveCustomerAddress, saveShippingAddress, or saveBillingAddress) before a fix can be proposed.
- **OBS-0037** (9 tests) — No located defect site, so no fix can responsibly be proposed.
- **OBS-0682** (1 tests) — The located line is a normal INFO diagnostic log on the success path of DeleteOrphanedLocation::execute, not an error or exception. LOG being CONFIRMED_LIVE simply reflects that this info log continues to fire on every qualifying request, which is expected, not evidence of a live bug. No code defect is present at this site; recommend closing/reworking the resting regression test rather than proposing a fix, after a reviewer confirms these occurrences aren't consistently paired with the critical error path at lines 99-106.
- **OBS-0055** (1 tests) — No located defect site, so no fix can responsibly be proposed.
- **OBS-0004** (6 tests) — Lines 68-70 and 99-106 show the code intentionally validating parent/location alignment and reporting a controlled failure — this is correct defensive behavior, not a bug. The recurring CRITICAL log is business-rule rejection of mismatched caller-supplied ids, not a code fault in DeleteOrphanedLocation::execute; the mismatch's root cause lies outside this file (caller-supplied stale data). Recommend investigating the upstream source of BevPortalParentId rather than modifying this method; optionally downgrade the log level for LocalizedException validation failures as a separate observability change.
- **OBS-0016** (3 tests) — External origin (mail_infrastructure); not a defect in this codebase.
- **OBS-0013** (2 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-0038** (2 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-0007** (2 tests) — The message 'CardException: ... insufficient funds' is Stripe reporting a legitimate card decline — an external gateway response, not inherently a code defect. However, the code excerpt actually resolved and quoted here is only the PaymentElement constructor (lines 1-70): it contains no logic that processes, catches, or reacts to a Stripe CardException, so I cannot confirm from this excerpt whether the surrounding order-placement code correctly surfaces the decline to the customer or mishandles it. Given the canonical nature of card declines (expected Stripe behavior) and the total absence of any mishandling logic in the shown lines, I classify this as not_in_shown_code / not_a_code_defect, but flag that the real handling code should be located and reviewed before fully closing this out.
- **OBS-4132** (2 tests) — CardException 'Your card was declined' is Stripe's normal decline response from the card issuer — an external-origin signal, not inherently a bug. The site the indexer resolved to (PaymentElement.php:1-70) is only the class's constructor and property declarations; it contains no logic that calls Stripe or handles the exception, so I cannot confirm or rule out mishandling from what was shown. Given the message's known external origin and the absence of any handling code in the excerpt to judge, this should be treated as an external gateway response rather than a demonstrated code defect, pending review of the actual order-placement method.
- **OBS-0017** (1 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-0020** (1 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-0021** (1 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-0022** (1 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-0033** (1 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-0034** (1 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-4149** (1 tests) — External origin (gateway_response); not a defect in this codebase.
- **OBS-4131** (1 tests) — A Stripe CardException for 'Your card was declined' is Stripe's own gateway response to an attempted charge — expected behavior, not a bug, when properly surfaced to the shopper. The code excerpt resolved for this defect is only the PaymentElement constructor/DI wiring; it contains no logic that touches CardException at all, so I cannot confirm or deny mishandling from what's shown. Given (a) the message is a canonical external-gateway response and (b) no handling code is present to inspect, this should be treated as not a code defect rather than assumed broken. A reviewer should locate the actual method that confirms the PaymentIntent and catches Stripe exceptions (likely in a checkout/order helper) before concluding anything more; if that method properly surfaces the decline reason to the customer (which the PASS human verdict and single occurrence suggest), the regression test is validating expected behavior, not chasing a live bug.
- **OBS-4138** (1 tests) — The log signal is a Stripe CardException reporting 'Your card number is incorrect.' — a normal gateway decline, not a PHP-level fault. The only code shown for this site is PaymentElement's constructor and property declarations; it contains no payment logic or exception handling to judge. Because the actual decline-handling code was not included in the excerpt, I cannot confirm or deny mishandling, but nothing in what I can see indicates a code defect — the decline is Stripe correctly rejecting an invalid card. This should be treated as expected external behaviour (a business-rule 'declined card' test case) rather than a bug, pending review of the real payment-confirmation method that catches CardException.
- **OBS-0067** (1 tests) — The resolved line (432) falls outside the quoted/truncated source (which stops at line ~206), so the actual construct cannot be inspected. Combined with the INFO log level, the human-readable message describing a normal 'waiting for account approval' state, and a PASS human verdict on the associated test, this looks like expected informational logging of a legitimate business branch rather than a defect. Recommend closing as not_a_code_defect pending a reviewer confirming the untruncated code around line 432 is not hiding a swallowed exception.
- **OBS-0006** (1 tests) — The quoted source is only PaymentElement's constructor and property declarations — there is no exception-handling code here to judge. 'Your card does not support this type of purchase' is a decline reason generated by Stripe/the card issuer (an external gateway response), consistent with the 'known external origin' note. Since no app/code logic that processes this exception is shown, I cannot confirm or deny a defect; based on the nature of the message and the note, this is very likely correct relay of a gateway decline rather than a bug, so recommend closing as not_a_code_defect pending confirmation that the real catch site (not shown) surfaces the decline reason clearly to the customer instead of failing silently or with a generic error.
- **OBS-1865** (1 tests) — The message text for OBS-1865 ('No matching NAV ID found. Syncing new ACR.') is not present in the quoted lines of AtlasApi::createContactOnSalesforce (104-173, truncated). The visible code concerns Salesforce Contact payload construction and duplicate-detection handling, not NAV ID lookups. This is an INFO-level, single-occurrence log entry — likely normal branching behavior (create new ACR when no NAV match exists) rather than a defect — but I cannot confirm this without seeing the actual log call site. Recommend a human confirm the correct file/line before any code judgement is made.
