<?php
/**
 * rec_id: REC-0057
 * intent_id: TI-0057
 * decision: behavior_regressed
 * Cited observations: OBS-0005, OBS-0008, OBS-0012
 *
 * Verifies the Content Invoice CSV-import pipeline (Venture7\AutoInvoice\Model\InvoiceManagement /
 * OrderImportLogManagement) actually persists a correct, well-formed venture7_invoice_log row and a
 * correctly linked sales_invoice / sales_invoice_item record for an existing order, rather than
 * silently aborting due to:
 *   (1) OBS-0012 - date(): Argument #2 ($timestamp) must be of type ?int, false given, in
 *       OrderImportLogManagement::saveOrderImportLog (would corrupt/omit created_at),
 *   (2) OBS-0005 - TypeError: Invoice\Item::setOrderItem() given null instead of Order\Item,
 *       raised from Venture7/AutoInvoice/Model/InvoiceManagement.php during invoice creation
 *       (would abort invoice/invoice-item persistence).
 *
 * Update: db_schema.xml renamed venture7_invoice_log.bp_order_number to bp_order_no (comment:
 * "renamed for NAV 2026 contract") and the model now calls setBpOrderNo(); all queries/assertions
 * against that column have been updated from bp_order_number to bp_order_no accordingly. The
 * OBS-0012 date() fix (removing strtotime($orderNumber), now date('Y-m-d H:i:s')) is an intentional
 * bug fix, so the created_at well-formedness assertions are kept as-is. No assertions were weakened.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;
use PDOException;

class AutoInvoiceCsvImportPersistenceTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        if (empty($_ENV['TEST_ORDER_INCREMENT_ID'])) {
            $this->markTestSkipped(
                'TEST_ORDER_INCREMENT_ID env var (an existing order that had a Content Invoice ' .
                'imported via CSV) is not set.'
            );
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                sprintf(
                    'mysql:host=%s;dbname=%s;charset=utf8mb4',
                    $_ENV['TEST_DB_HOST'],
                    $_ENV['TEST_DB_NAME']
                ),
                $_ENV['TEST_DB_USER'],
                $_ENV['TEST_DB_PASS'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testInvoiceLogTableSchemaMatchesDeclaration(): void
    {
        $table = $this->prefix . 'venture7_invoice_log';

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Table {$table} declared in Venture7/AutoInvoice/etc/db_schema.xml does not exist."
        );

        foreach (['entity_id', 'nav_invoice_number', 'bp_order_no', 'status', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Column {$expectedColumn} declared in db_schema.xml is missing from {$table}."
            );
        }
    }

    public function testCsvImportedContentInvoiceIsPersistedWithValidTimestamp(): void
    {
        $orderIncrementId = $_ENV['TEST_ORDER_INCREMENT_ID'];
        $table = $this->prefix . 'venture7_invoice_log';

        $stmt = $this->pdo->prepare(
            "SELECT nav_invoice_number, bp_order_no, status, created_at
             FROM {$table}
             WHERE bp_order_no = ?
             ORDER BY entity_id DESC
             LIMIT 1"
        );
        $stmt->execute([$orderIncrementId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "No row found in {$table} for order {$orderIncrementId}. This indicates the CSV import / " .
            "invoice creation pipeline aborted before persisting the log, consistent with the " .
            "InvoiceManagement TypeError (OBS-0005) or the OrderImportLogManagement::saveOrderImportLog " .
            "date() TypeError (OBS-0012)."
        );

        $this->assertNotEmpty($row['nav_invoice_number'], 'nav_invoice_number must be persisted for the imported invoice.');
        $this->assertSame($orderIncrementId, $row['bp_order_no'], 'bp_order_no must reference the original order.');
        $this->assertContains(
            $row['status'],
            ['SUCCESS', 'PAYMENT_FAILURE'],
            'Invoice log status must reflect a completed import outcome.'
        );

        $this->assertNotNull(
            $row['created_at'],
            'created_at must not be null (regression: date() TypeError in saveOrderImportLog, OBS-0012).'
        );
        $this->assertNotSame(
            '0000-00-00 00:00:00',
            $row['created_at'],
            'created_at must be a real timestamp, not a zero-date placeholder caused by a failed date() call (OBS-0012).'
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) $row['created_at'],
            'created_at must be a well-formed MySQL datetime.'
        );
    }

    public function testInvoiceHasAtLeastOneValidLinkedOrderItem(): void
    {
        $orderIncrementId = $_ENV['TEST_ORDER_INCREMENT_ID'];

        $orderStmt = $this->pdo->prepare(
            "SELECT entity_id FROM {$this->prefix}sales_order WHERE increment_id = ? LIMIT 1"
        );
        $orderStmt->execute([$orderIncrementId]);
        $orderId = $orderStmt->fetchColumn();

        $this->assertNotFalse($orderId, "Order {$orderIncrementId} was not found in sales_order.");

        $invoiceStmt = $this->pdo->prepare(
            "SELECT entity_id FROM {$this->prefix}sales_invoice WHERE order_id = ? ORDER BY entity_id DESC LIMIT 1"
        );
        $invoiceStmt->execute([$orderId]);
        $invoiceId = $invoiceStmt->fetchColumn();

        $this->assertNotFalse(
            $invoiceId,
            "No sales_invoice row is linked to order {$orderIncrementId}. The Content Invoice was not " .
            "created, consistent with InvoiceManagement.php raising a TypeError when a null order item " .
            "reaches Invoice\\Item::setOrderItem() during invoice creation (OBS-0005)."
        );

        $itemStmt = $this->pdo->prepare(
            "SELECT entity_id, order_item_id FROM {$this->prefix}sales_invoice_item WHERE parent_id = ?"
        );
        $itemStmt->execute([$invoiceId]);
        $items = $itemStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $items,
            "Invoice {$invoiceId} for order {$orderIncrementId} has no invoice items persisted."
        );

        foreach ($items as $item) {
            $this->assertNotNull(
                $item['order_item_id'],
                "sales_invoice_item.entity_id={$item['entity_id']} has a null order_item_id, reproducing " .
                "the TypeError in Invoice\\Item::setOrderItem() when a null Order\\Item is passed (OBS-0005)."
            );
        }
    }
}