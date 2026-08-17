<?php
/**
 * rec_id: REC-0113
 * intent_id: TI-0113
 * decision: behavior_regressed
 * Cited observations: OBS-0005 (TypeError: Invoice\Item::setOrderItem() given null Order\Item in
 *   Venture7\AutoInvoice\Model\InvoiceManagement.php), OBS-0012 (OrderImportLogManagement::saveOrderImportLog
 *   failed: date() Argument #2 must be ?int, false given).
 *
 * This test asserts the persisted-data consequence of those bugs: that for the test user's most recently
 * invoiced order, (a) a venture7_invoice_log row exists with a valid, non-null created_at timestamp, and
 * (b) every sales_invoice_item row for that invoice has a non-null order_item_id (i.e. was not created from
 * a null Order\Item). The Dashboard's 'Next Order by:' recalculation (invoice-creation-date + frequency)
 * depends on both of these being intact; either cited defect can leave them missing or invalid.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AutoInvoiceInvoiceLogIntegrityTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$name || !$user || $pass === null || !$email) {
            $this->markTestSkipped('Required TEST_DB_* / TEST_PRIMARY_USER_EMAIL env vars are not set.');
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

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

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testInvoiceLogTableSchemaExists(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $stmt->execute([$this->prefix . 'venture7_invoice_log']);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($columns)) {
            $this->markTestSkipped('venture7_invoice_log table not present in this environment.');
        }

        $this->assertContains(
            'created_at',
            $columns,
            'venture7_invoice_log must declare a created_at column per db_schema.xml.'
        );
        $this->assertContains('bp_order_number', $columns);
        $this->assertContains('nav_invoice_number', $columns);
    }

    public function testMostRecentInvoicedOrderHasValidInvoiceLogTimestamp(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        // Locate the customer
        $stmt = $this->pdo->prepare(
            "SELECT entity_id FROM {$this->prefix}customer_entity WHERE email = ? LIMIT 1"
        );
        $stmt->execute([$email]);
        $customerId = $stmt->fetchColumn();

        if (!$customerId) {
            $this->markTestSkipped("No customer found for email {$email}; cannot verify invoice log integrity.");
        }

        // Find the most recent order for this customer that has at least one invoice
        $stmt = $this->pdo->prepare(
            "SELECT o.entity_id, o.increment_id
             FROM {$this->prefix}sales_order o
             INNER JOIN {$this->prefix}sales_invoice i ON i.order_id = o.entity_id
             WHERE o.customer_id = ?
             ORDER BY o.created_at DESC
             LIMIT 1"
        );
        $stmt->execute([$customerId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $this->markTestSkipped('No invoiced order found for the test user; cannot verify invoice log integrity in this environment.');
        }

        $orderId = $order['entity_id'];
        $incrementId = $order['increment_id'];

        // (a) Guard against OBS-0005: sales_invoice_item rows must not be orphaned (null order_item_id)
        // caused by Invoice\Item::setOrderItem() receiving a null Order\Item.
        $stmt = $this->pdo->prepare(
            "SELECT ii.item_id, ii.order_item_id
             FROM {$this->prefix}sales_invoice_item ii
             INNER JOIN {$this->prefix}sales_invoice inv ON inv.entity_id = ii.parent_id
             WHERE inv.order_id = ?"
        );
        $stmt->execute([$orderId]);
        $invoiceItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $invoiceItems,
            "Order {$incrementId} has an invoice but no sales_invoice_item rows were found."
        );

        foreach ($invoiceItems as $row) {
            $this->assertNotNull(
                $row['order_item_id'],
                "sales_invoice_item.item_id={$row['item_id']} for order {$incrementId} has a null order_item_id, " .
                "consistent with the setOrderItem() TypeError (OBS-0005) leaving the invoice item unlinked."
            );
        }

        // (b) Guard against OBS-0012: a venture7_invoice_log row must exist for this order with a valid,
        // non-null created_at timestamp (saveOrderImportLog failing on date(false) would prevent this row
        // from being written correctly).
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, created_at
             FROM {$this->prefix}venture7_invoice_log
             WHERE bp_order_number = ?
             ORDER BY entity_id DESC
             LIMIT 1"
        );
        $stmt->execute([$incrementId]);
        $logRow = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $logRow,
            "Expected a venture7_invoice_log row for bp_order_number={$incrementId}; " .
            "none was found, consistent with saveOrderImportLog failing (OBS-0012)."
        );

        $this->assertNotNull($logRow['created_at'], 'venture7_invoice_log.created_at must not be null.');
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) $logRow['created_at'],
            'venture7_invoice_log.created_at must be a valid Y-m-d H:i:s timestamp, ' .
            'not a value derived from an invalid date() call (OBS-0012).'
        );

        $timestamp = strtotime($logRow['created_at']);
        $this->assertNotFalse(
            $timestamp,
            'venture7_invoice_log.created_at must parse to a valid unix timestamp for the ' .
            "'Next Order by:' recalculation (invoice-creation-date + frequency) to succeed."
        );
    }
}
