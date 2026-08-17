## 🛡️ Sentinel — regression suite response

**Change:** synthetic_rename.patch (2 file(s))

- 10 test(s) impacted by this change
- **2 updated** to match the new behaviour
- 🟢 **8 left unchanged — the change fixes a bug they were written to catch.** These should now start passing.
- 3 new test(s) recommended

### Updated tests

| test | level | why |
|---|---|---|
| `AutoInvoiceCsvImportPersistenceTest.php` | db | The test explicitly checks for a 'correct bp_order_number' value, but db_schema.xml renames that column to bp_order_no and the model now calls setBpOrderNo(); t |
| `AchInvoiceCreationPersistenceTest.php` | db | Asserts 'matching bp_order_number' on venture7_invoice_log, but that column was renamed to bp_order_no in this diff — a literal reference to the old column name |

### 🟢 Left unchanged — this change fixes what they were catching (expect them to pass now)

| test | level | why |
|---|---|---|
| `OrderInvoiceLineItemIntegrityTest.php` | db | The 'no venture7_invoice_log row has a null/zero timestamp' check directly targets the OBS-0012 date() TypeError; saveOrderImportLog now calls date('Y-m-d H:i:s |
| `AutoInvoiceOrderImportLogAndInvoiceLinkTest.php` | db | The created_at validity check (OBS-0012) is fixed by removing strtotime($orderNumber) from the date() call in saveOrderImportLog. The companion order_item_id nu |
| `AutoInvoiceOrderImportLogTest.php` | db | This test solely checks that venture7_invoice_log.created_at is a valid 'Y-m-d H:i:s' datetime for every row, which is exactly what OBS-0012 (date() TypeError f |
| `OrderImportLogPersistedTest.php` | db | The status/created_at validity check for the OBS-0012 regression is fixed. The 'schema-declared columns' check is not asserted to hardcode the old bp_order_numb |
| `OrderImportLogPaymentFailureTest.php` | db | Test checks only status and created_at columns, not bp_order_number, and asserts saveOrderImportLog completes without the OBS-0012 date() TypeError. That defect |
| `CheckoutInvoiceListPageTest.php` | api | The invoice-list-page crash check cites OBS-0012 among others; this diff fixes that specific defect (date() TypeError in saveOrderImportLog). However OBS-0005/0 |
| `ContentInvoiceCreationTest.php` | api | The prior implementation called strtotime($orderNumber) to build created_at, which would fail/produce invalid dates for non-date order numbers (the OBS-0005 reg |
| `ContentInvoiceAchCreationTest.php` | api | Same underlying fix as GEN-0051: removing the strtotime($orderNumber) misuse in saveOrderImportLog and aligning the setter with the bp_order_no column rename re |

### Suggested new coverage

- DB test asserting venture7_invoice_log.retry_count exists, defaults to 0 on insert, and is incremented correctly across NAV import retries. — _The new retry_count column and the setRetryCount(0) call in OrderImportLogManagement introduce behavior with no existing test coverage in the shortlist._
- DB/integration test verifying that all OrderImportLogManagement read paths (getLastLogByBpOrderNumber, getLastLogByNavInvoiceNumber, getActivityTypeByNavInvoiceNumber) correctly reference the renamed bp_order_no column without SQL errors. — _db_schema.xml renamed bp_order_number to bp_order_no but the diff only updates the write path (saveOrderImportLog); other methods referencing the old column name (per symbol signals) were not shown updated and risk silent breakage._
- DB-level test asserting venture7_invoice_log has column bp_order_no (not bp_order_number) and a new retry_count smallint column defaulting to 0, and that saveOrderImportLog() persists retry_count=0 and a valid created_at timestamp regardless of the order number format. — _The schema rename (bp_order_number -> bp_order_no) and new retry_count column with a default are not directly covered by any db-level candidate in the shortlist, and are core mechanical changes introduced by this diff._

---
_Updated files under `portal-test-suite/outputs/06_updated_tests/`. Originals untouched. Model: `claude-sonnet-4-6`._