<?php
/**
 * rec_id: REC-0070
 * intent_id: TI-0070
 * decision: behavior_regressed
 * Cited observations: OBS-0005 (TypeError: Invoice\Item::setOrderItem() received null order item in
 *   Venture7/AutoInvoice/Model/InvoiceManagement.php -> invoices can silently lose line items),
 *   OBS-0008 (ParseError in EspriModule/Custommodule invoice.phtml -- rendering side, not asserted here),
 *   OBS-0012 (Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog failing on a bad
 *   timestamp argument, 30 occurrences -- venture7_invoice_log rows may carry corrupt/null created_at).
 *
 * This test asserts the reconciled, CORRECT behavior directly against persisted data:
 *   1) Every invoice generated against an order captures ALL of that order's line items
 *      (sales_invoice_item count == sales_order_item count for the parent order), and its
 *      grand_total matches the order's grand_total.
 *   2) No venture7_invoice_log row (written by InvoiceManagement::updateInvoiceStatus /
 *      saveInvoiceLog) has a null/zero/invalid created_at timestamp, which is what OBS-0012's
 *      date(): Argument #2 ($timestamp) must be of type ?int, false given would produce.
 *
 * If OBS-0005 is present in the system, at least one invoiced order will show
 * invoice_item_count < order_item_count and this test will fail, correctly flagging the regression.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class OrderInvoiceLineItemIntegrityTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set; skipping DB test.');
            return;
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test DB: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testInvoicesCaptureEveryOrderLineItemWithCorrectTotals(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection.');
            return;
        }

        $salesOrder = $this->prefix . 'sales_order';
        $salesInvoice = $this->prefix . 'sales_invoice';
        $salesOrderItem = $this->prefix . 'sales_order_item';
        $salesInvoiceItem = $this->prefix . 'sales_invoice_item';

        $sql = "
            SELECT
                so.entity_id AS order_id,
                so.increment_id AS order_increment_id,
                so.status AS order_status,
                so.grand_total AS order_grand_total,
                si.entity_id AS invoice_id,
                si.grand_total AS invoice_grand_total,
                (SELECT COUNT(*) FROM {$salesOrderItem} soi
                    WHERE soi.order_id = so.entity_id AND soi.parent_item_id IS NULL) AS order_item_count,
                (SELECT COUNT(*) FROM {$salesInvoiceItem} sii
                    WHERE sii.parent_id = si.entity_id) AS invoice_item_count
            FROM {$salesOrder} so
            INNER JOIN {$salesInvoice} si ON si.order_id = so.entity_id
            ORDER BY so.entity_id DESC
            LIMIT 50
        ";

        $stmt = $this->pdo->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $rows = array_filter($rows, static function ($row) {
            return (int)$row['order_item_count'] > 0;
        });

        if (empty($rows)) {
            $this->markTestSkipped('No invoiced orders with line items found to validate; create an order+invoice fixture first.');
            return;
        }

        foreach ($rows as $row) {
            $orderItemCount = (int)$row['order_item_count'];
            $invoiceItemCount = (int)$row['invoice_item_count'];

            $this->assertSame(
                $orderItemCount,
                $invoiceItemCount,
                sprintf(
                    'Order %s (order_id=%s) has %d line item(s) but invoice %s only captured %d item(s). ' .
                    'This matches OBS-0005: Invoice\\Item::setOrderItem() receiving a null Order\\Item ' .
                    'in Venture7\\AutoInvoice\\Model\\InvoiceManagement.php, silently dropping a line item.',
                    $row['order_increment_id'],
                    $row['order_id'],
                    $orderItemCount,
                    $row['invoice_id'],
                    $invoiceItemCount
                )
            );

            $this->assertNotNull(
                $row['invoice_grand_total'],
                sprintf('Invoice %s has a null grand_total.', $row['invoice_id'])
            );

            $this->assertEqualsWithDelta(
                (float)$row['order_grand_total'],
                (float)$row['invoice_grand_total'],
                0.01,
                sprintf(
                    'Invoice %s grand_total (%s) does not match order %s grand_total (%s).',
                    $row['invoice_id'],
                    $row['invoice_grand_total'],
                    $row['order_increment_id'],
                    $row['order_grand_total']
                )
            );
        }
    }

    public function testAutoInvoiceLogTableHasNoCorruptTimestamps(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection.');
            return;
        }

        $logTable = $this->prefix . 'venture7_invoice_log';

        // Confirm the table declared in Venture7/AutoInvoice/etc/db_schema.xml exists.
        $tableCheck = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table'
        );
        $tableCheck->execute(['table' => $logTable]);
        $tableExists = (int)$tableCheck->fetchColumn() > 0;

        if (!$tableExists) {
            $this->markTestSkipped("Table {$logTable} does not exist in this environment.");
            return;
        }

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$logTable}
             WHERE created_at IS NULL OR created_at = '0000-00-00 00:00:00'"
        );
        $stmt->execute();
        $corruptCount = (int)$stmt->fetchColumn();

        $this->assertSame(
            0,
            $corruptCount,
            sprintf(
                '%d row(s) in %s have a null/zero created_at timestamp. This matches OBS-0012: ' .
                'Venture7\\AutoInvoice\\Model\\OrderImportLogManagement::saveOrderImportLog failing on ' .
                'date(): Argument #2 ($timestamp) must be of type ?int, false given.',
                $corruptCount,
                $logTable
            )
        );
    }
}
