<?php
/**
 * rec_id: REC-0081
 * intent_id: TI-0081
 * decision: behavior_regressed
 * Cited observations: OBS-0005, OBS-0012, OBS-1865
 *
 * Regression under test:
 *  - Venture7\AutoInvoice\Model\InvoiceManagement::invoiceStatusProcess throws a CRITICAL
 *    TypeError (Invoice\Item::setOrderItem() null given) which prevents invoice persistence
 *    (OBS-0005).
 *  - Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog fails with a
 *    date() TypeError 30 times, corrupting/omitting the import log row (OBS-0012).
 *
 * This test asserts the reconciled CORRECT behavior: for an order placed with a valid NAV
 * item number and correctly mapped SKU, an invoice row exists in sales_invoice for that
 * order, and a corresponding venture7_invoice_log row exists with a well-formed
 * nav_invoice_number, status, and created_at timestamp (not null / not a malformed zero-date
 * artifact of the date() failure).
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AutoInvoiceNavItemInvoiceCreationTest extends TestCase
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

        if (empty($_ENV['TEST_NAV_ORDER_INCREMENT_ID'])) {
            $this->markTestSkipped('TEST_NAV_ORDER_INCREMENT_ID is not set; need a fixture order placed with valid NAV item number and correctly mapped SKU.');
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['TEST_DB_HOST'], $_ENV['TEST_DB_NAME']);

        try {
            $this->pdo = new PDO($dsn, $_ENV['TEST_DB_USER'], $_ENV['TEST_DB_PASS'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testValidNavItemAndSkuProducesPersistedInvoiceAndImportLog(): void
    {
        $incrementId = $_ENV['TEST_NAV_ORDER_INCREMENT_ID'];

        // 1. Resolve the order entity id.
        $orderStmt = $this->pdo->prepare(
            "SELECT entity_id, grand_total FROM {$this->prefix}sales_order WHERE increment_id = :increment_id LIMIT 1"
        );
        $orderStmt->execute(['increment_id' => $incrementId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $order,
            "Precondition order with increment_id={$incrementId} (valid NAV item number, correctly mapped SKU) was not found in sales_order."
        );

        $orderEntityId = $order['entity_id'];

        // 2. Assert an invoice row exists in sales_invoice for that order — this is the row
        //    that InvoiceManagement::invoiceStatusProcess / core invoice save fails to persist
        //    when the setOrderItem() TypeError (OBS-0005) is thrown.
        $invoiceStmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id, order_id, grand_total, state FROM {$this->prefix}sales_invoice WHERE order_id = :order_id LIMIT 1"
        );
        $invoiceStmt->execute(['order_id' => $orderEntityId]);
        $invoice = $invoiceStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $invoice,
            "No sales_invoice row found for order_id={$orderEntityId} (increment_id={$incrementId}). " .
            "Expected an invoice to be created for a valid NAV item number / correctly mapped SKU order " .
            "(regression: InvoiceManagement TypeError on Invoice\\Item::setOrderItem(), OBS-0005)."
        );

        $this->assertNotNull($invoice['state'], 'Persisted invoice row must have a non-null state.');

        // 3. Assert the AutoInvoice import log row exists for this order in venture7_invoice_log
        //    (schema: app/code/Venture7/AutoInvoice/etc/db_schema.xml) with a well-formed
        //    status and created_at — this is the row that
        //    OrderImportLogManagement::saveOrderImportLog fails to write correctly when the
        //    date() TypeError (OBS-0012) occurs.
        $logStmt = $this->pdo->prepare(
            "SELECT entity_id, nav_invoice_number, bp_order_number, status, created_at " .
            "FROM {$this->prefix}venture7_invoice_log WHERE bp_order_number = :bp_order_number " .
            "ORDER BY entity_id DESC LIMIT 1"
        );
        $logStmt->execute(['bp_order_number' => $incrementId]);
        $logRow = $logStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $logRow,
            "No venture7_invoice_log row found for bp_order_number={$incrementId}. " .
            "Expected the AutoInvoice import log to record this invoice creation " .
            "(regression: OrderImportLogManagement::saveOrderImportLog date() TypeError, OBS-0012)."
        );

        $this->assertNotEmpty(
            $logRow['nav_invoice_number'],
            'venture7_invoice_log.nav_invoice_number must not be empty for a valid NAV item number order.'
        );

        $this->assertNotEmpty(
            $logRow['status'],
            'venture7_invoice_log.status must not be empty.'
        );

        $this->assertNotEmpty(
            $logRow['created_at'],
            'venture7_invoice_log.created_at must not be null/empty — a null/empty value indicates ' .
            'the date() TypeError in saveOrderImportLog prevented a valid timestamp from being written.'
        );

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $logRow['created_at'],
            "venture7_invoice_log.created_at ('{$logRow['created_at']}') must be a well-formed " .
            "'Y-m-d H:i:s' timestamp, not a malformed/zero-date artifact of the date() failure."
        );

        $this->assertNotSame(
            '1970-01-01 00:00:00',
            $logRow['created_at'],
            'created_at must not be the epoch zero-date, which is the typical fallout of ' .
            "date(): Argument #2 (\$timestamp) must be of type ?int, false given."
        );
    }
}
