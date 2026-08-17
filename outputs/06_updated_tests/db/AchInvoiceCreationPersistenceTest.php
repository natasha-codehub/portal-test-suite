<?php
/**
 * rec_id: REC-0062
 * intent_id: TI-0062
 * decision: behavior_regressed
 * Cited observations: OBS-0005 (TypeError in Venture7\AutoInvoice\Model\InvoiceManagement.php -
 *   Magento\Sales\Model\Order\Invoice\Item::setOrderItem() received null order item, aborting
 *   invoice item creation), OBS-0008 (ParseError in invoice.phtml preventing the Invoices & Payments
 *   portal section from rendering).
 *
 * This test asserts the DB-observable outcome of a successful ACH invoice creation flow:
 * the core sales_invoice / sales_invoice_item rows and the Venture7 venture7_invoice_log row
 * must all be persisted correctly. If OBS-0005's TypeError regresses, sales_invoice_item rows
 * will be missing/incomplete for the invoice even if a sales_invoice header row exists.
 *
 * UPDATE: db_schema.xml renamed venture7_invoice_log.bp_order_number to bp_order_no
 * (NAV 2026 contract) and OrderImportLogManagement now calls setBpOrderNo(). Updated the
 * query/assertions below to use bp_order_no instead of the old bp_order_number column name;
 * no other behavior asserted by this test changed.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AchInvoiceCreationPersistenceTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    /** @var string */
    private $orderIncrementId;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->orderIncrementId = $_ENV['TEST_ACH_ORDER_INCREMENT_ID'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        if (!$this->orderIncrementId) {
            $this->markTestSkipped('TEST_ACH_ORDER_INCREMENT_ID is not set; cannot locate the ACH-invoiced order fixture.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    private function table(string $name): string
    {
        return $this->prefix . $name;
    }

    public function testAchInvoiceIsPersistedWithItemsAndImportLog(): void
    {
        // 1. Resolve the order and its payment method.
        $orderTable = $this->table('sales_order');
        $paymentTable = $this->table('sales_order_payment');

        $stmt = $this->pdo->prepare(
            "SELECT o.entity_id, o.increment_id, p.method
             FROM {$orderTable} o
             LEFT JOIN {$paymentTable} p ON p.parent_id = o.entity_id
             WHERE o.increment_id = :increment_id
             LIMIT 1"
        );
        $stmt->execute(['increment_id' => $this->orderIncrementId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $order,
            "Fixture order with increment_id '{$this->orderIncrementId}' was not found in {$orderTable}."
        );

        $orderId = $order['entity_id'];
        $paymentMethod = strtolower((string) $order['method']);
        $this->assertNotEmpty($paymentMethod, 'Order payment method must be recorded on sales_order_payment.');
        $this->assertStringContainsString(
            'ach',
            $paymentMethod,
            "Expected the order's payment method code to reference ACH, got '{$paymentMethod}'."
        );

        // 2. Assert the sales_invoice header row exists with correct amount/state.
        $invoiceTable = $this->table('sales_invoice');
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id, grand_total, state, order_id
             FROM {$invoiceTable}
             WHERE order_id = :order_id
             ORDER BY entity_id DESC
             LIMIT 1"
        );
        $stmt->execute(['order_id' => $orderId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $invoice,
            "No sales_invoice row was persisted for order_id {$orderId} " .
            "(increment_id {$this->orderIncrementId}). The ACH invoice must be created and saved."
        );
        $this->assertGreaterThan(
            0.0,
            (float) $invoice['grand_total'],
            'Persisted ACH invoice grand_total must be greater than zero.'
        );
        // Magento\Sales\Model\Order\Invoice::STATE_OPEN = 1, STATE_PAID = 2.
        $this->assertContains(
            (int) $invoice['state'],
            [1, 2],
            'Persisted ACH invoice state must be Open (1) or Paid (2), matching the required Pending/Open status.'
        );

        // 3. Assert sales_invoice_item rows exist for the invoice — this is the direct regression
        //    guard for OBS-0005 (Invoice\Item::setOrderItem() TypeError aborting item creation).
        $invoiceItemTable = $this->table('sales_invoice_item');
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS cnt
             FROM {$invoiceItemTable}
             WHERE parent_id = :invoice_id"
        );
        $stmt->execute(['invoice_id' => $invoice['entity_id']]);
        $itemCount = (int) $stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertGreaterThan(
            0,
            $itemCount,
            "Expected at least one sales_invoice_item row for invoice {$invoice['increment_id']}. " .
            'A count of zero indicates the OBS-0005 TypeError (setOrderItem() received a null order item) ' .
            'aborted invoice item creation.'
        );

        // 4. Assert the Venture7 AutoInvoice import log row was written for this order.
        // NOTE: venture7_invoice_log.bp_order_number was renamed to bp_order_no
        // (NAV 2026 contract); query and assertions updated accordingly.
        $importLogTable = $this->table('venture7_invoice_log');
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, nav_invoice_number, bp_order_no, status, created_at
             FROM {$importLogTable}
             WHERE bp_order_no = :bp_order_no
             ORDER BY entity_id DESC
             LIMIT 1"
        );
        $stmt->execute(['bp_order_no' => $this->orderIncrementId]);
        $logRow = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $logRow,
            "Expected a venture7_invoice_log row with bp_order_no = '{$this->orderIncrementId}' " .
            'recording the ACH invoice processing attempt.'
        );
        $this->assertNotEmpty(
            $logRow['status'],
            'venture7_invoice_log.status must be populated (non-empty) for the ACH invoice log entry.'
        );
        $this->assertNotEmpty(
            $logRow['created_at'],
            'venture7_invoice_log.created_at must be populated for the ACH invoice log entry.'
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}