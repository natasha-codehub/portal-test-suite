<?php
/**
 * rec_id: REC-0059
 * intent_id: TI-0059
 * decision: behavior_regressed
 * Cited observations: OBS-0005, OBS-0012
 *
 * OBS-0012: Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog fails with
 *           "date(): Argument #2 ($timestamp) must be of type ?int, false given" (30 occurrences).
 *           The dedicated import-log table's schema was not present in the resolved source, so this
 *           test asserts against venture7_invoice_log -- the one AutoInvoice log table whose
 *           db_schema.xml WAS shown, and whose row is written by InvoiceManagement::invoiceStatusProcess()
 *           via the same $currentDateTime formatting pattern -- requiring a valid, non-null created_at
 *           timestamp rather than a fabricated table name.
 *
 * OBS-0005: TypeError "Invoice\Item::setOrderItem(): Argument #1 ($item) must be of type
 *           Magento\Sales\Model\Order\Item, null given" thrown from
 *           vendor/magento/module-sales/Model/ResourceModel/Order/Invoice/Relation.php:54 during
 *           Venture7\AutoInvoice\Model\InvoiceManagement.php's invoice-to-order linkage. This is
 *           observable as sales_invoice_item rows with a NULL order_item_id for the order's invoice(s).
 *           sales_invoice / sales_invoice_item are the standard Magento core tables named directly in
 *           the OBS-0005 stack trace.
 *
 * This test connects directly to the portal database and asserts the persisted rows for a known
 * rental order (TEST_RENTAL_ORDER_INCREMENT_ID) are correct and complete -- it will FAIL while the
 * cited TypeErrors are aborting/corrupting the write path, and PASS once the CSV-driven invoice
 * creation completes cleanly as REC-0059 requires.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AutoInvoiceCsvCreationLinkageTest extends TestCase
{
    private PDO $pdo;
    private string $prefix;
    private string $orderIncrementId;

    /**
     * Magento\Sales\Model\Order\Invoice state constants (core, stable across Magento 2.x).
     */
    private const STATE_OPEN = 1;
    private const STATE_PAID = 2;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $orderIncrementId = $_ENV['TEST_RENTAL_ORDER_INCREMENT_ID'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_HOST / TEST_DB_NAME / TEST_DB_USER / TEST_DB_PASS env vars are not set.');
        }
        if (!$orderIncrementId) {
            $this->markTestSkipped('Required TEST_RENTAL_ORDER_INCREMENT_ID env var (precondition: existing order with rental line items, per TI-0059) is not set.');
        }

        $this->orderIncrementId = $orderIncrementId;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $this->pdo = new PDO(
            "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
            $user,
            $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
    }

    /**
     * Asserts {prefix}venture7_invoice_log has exactly the columns/types declared in
     * app/code/Venture7/AutoInvoice/etc/db_schema.xml.
     */
    public function testInvoiceLogTableMatchesDeclaredSchema(): void
    {
        $table = $this->prefix . 'venture7_invoice_log';

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE
             FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = :table'
        );
        $stmt->execute(['table' => $table]);
        $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $columns,
            "Table {$table} declared in Venture7/AutoInvoice/etc/db_schema.xml does not exist in the database."
        );

        $columnsByName = [];
        foreach ($columns as $col) {
            $columnsByName[$col['COLUMN_NAME']] = $col;
        }

        $expected = [
            'entity_id' => 'int',
            'nav_invoice_number' => 'varchar',
            'bp_order_number' => 'varchar',
            'status' => 'varchar',
            'created_at' => 'datetime',
        ];

        foreach ($expected as $columnName => $expectedType) {
            $this->assertArrayHasKey(
                $columnName,
                $columnsByName,
                "Column '{$columnName}' declared in db_schema.xml is missing from {$table}."
            );
            $this->assertSame(
                $expectedType,
                $columnsByName[$columnName]['DATA_TYPE'],
                "Column '{$columnName}' on {$table} has DATA_TYPE '{$columnsByName[$columnName]['DATA_TYPE']}', expected '{$expectedType}' per db_schema.xml."
            );
        }

        $this->assertSame(
            'NO',
            $columnsByName['created_at']['IS_NULLABLE'],
            "created_at on {$table} must be NOT NULL per db_schema.xml (nullable=\"false\")."
        );
    }

    /**
     * Directly targets OBS-0012: asserts the most recent venture7_invoice_log row for this rental
     * order has a valid, well-formed created_at timestamp and a non-empty status -- i.e. the write
     * path completed without the date() TypeError aborting/corrupting saveOrderImportLog-adjacent logging.
     */
    public function testInvoiceLogRowWrittenWithoutDateTypeError(): void
    {
        $table = $this->prefix . 'venture7_invoice_log';

        $stmt = $this->pdo->prepare(
            "SELECT nav_invoice_number, bp_order_number, status, created_at
             FROM {$table}
             WHERE bp_order_number = :order_number
             ORDER BY entity_id DESC
             LIMIT 1"
        );
        $stmt->execute(['order_number' => $this->orderIncrementId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "No row found in {$table} for bp_order_number = {$this->orderIncrementId}; the CSV-driven invoice status/log write for this order did not complete."
        );

        $this->assertNotNull($row['created_at'], 'created_at is NULL -- indicates the date() TypeError (OBS-0012) prevented a valid timestamp from being persisted.');
        $this->assertNotSame('0000-00-00 00:00:00', $row['created_at'], 'created_at is the zero-datetime sentinel -- the date() TypeError (OBS-0012) produced an invalid timestamp.');
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $row['created_at'],
            "created_at '{$row['created_at']}' on {$table} is not a well-formed Y-m-d H:i:s timestamp, consistent with the date() TypeError in OBS-0012."
        );

        $this->assertNotEmpty(
            $row['status'],
            "status column on {$table} is empty for order {$this->orderIncrementId} -- invoice status was not recorded correctly."
        );

        $this->assertNotEmpty(
            $row['nav_invoice_number'],
            "nav_invoice_number column on {$table} is empty for order {$this->orderIncrementId} -- CSV-driven NAV invoice number was not linked."
        );
    }

    /**
     * Directly targets OBS-0005: asserts the invoice(s) created against this rental order have their
     * sales_invoice_item rows correctly linked to a non-null order_item_id (the exact field that a
     * null $item passed to Invoice\Item::setOrderItem() would fail to populate), and that the invoice
     * carries a positive grand_total and a valid Magento\Sales\Model\Order\Invoice state -- covering
     * the reconciled requirement of 'correct rental line items, amount, payment status'.
     */
    public function testInvoiceItemsLinkedToOrderItemsWithoutNullTypeError(): void
    {
        $orderStmt = $this->pdo->prepare(
            'SELECT entity_id FROM sales_order WHERE increment_id = :increment_id'
        );
        $orderStmt->execute(['increment_id' => $this->orderIncrementId]);
        $orderRow = $orderStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $orderRow,
            "No sales_order row found for increment_id = {$this->orderIncrementId}."
        );
        $orderEntityId = (int) $orderRow['entity_id'];

        $invoiceStmt = $this->pdo->prepare(
            'SELECT entity_id, grand_total, state FROM sales_invoice WHERE order_id = :order_id'
        );
        $invoiceStmt->execute(['order_id' => $orderEntityId]);
        $invoices = $invoiceStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $invoices,
            "No sales_invoice rows exist for order_id {$orderEntityId} (increment_id {$this->orderIncrementId}) -- the Rental Invoice was not created/linked to the order."
        );

        foreach ($invoices as $invoice) {
            $invoiceId = (int) $invoice['entity_id'];

            $this->assertGreaterThan(
                0.0,
                (float) $invoice['grand_total'],
                "sales_invoice.grand_total for invoice {$invoiceId} is not positive; the rental invoice amount was not recorded correctly."
            );

            $this->assertContains(
                (int) $invoice['state'],
                [self::STATE_OPEN, self::STATE_PAID],
                "sales_invoice.state for invoice {$invoiceId} is not STATE_OPEN(1) or STATE_PAID(2); payment status was not applied correctly."
            );

            $itemStmt = $this->pdo->prepare(
                'SELECT entity_id, order_item_id, qty FROM sales_invoice_item WHERE parent_id = :invoice_id'
            );
            $itemStmt->execute(['invoice_id' => $invoiceId]);
            $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

            $this->assertNotEmpty(
                $items,
                "No sales_invoice_item rows exist for invoice {$invoiceId} -- rental line items were not persisted."
            );

            foreach ($items as $item) {
                $this->assertNotNull(
                    $item['order_item_id'],
                    "sales_invoice_item.entity_id {$item['entity_id']} on invoice {$invoiceId} has a NULL order_item_id -- this is the exact null passed to Invoice\\Item::setOrderItem() causing the TypeError in OBS-0005."
                );
                $this->assertGreaterThan(
                    0.0,
                    (float) $item['qty'],
                    "sales_invoice_item.entity_id {$item['entity_id']} on invoice {$invoiceId} has a non-positive qty -- rental line item quantity was not recorded correctly."
                );
            }
        }
    }

    protected function tearDown(): void
    {
        // Read-only verification against existing/seeded rows; no state mutated by this test.
    }
}
