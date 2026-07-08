<?php
/**
 * rec_id: REC-0165
 * intent_id: TI-0165
 * decision: behavior_regressed
 * OBS: OBS-0005, OBS-0012
 *
 * Regression targets:
 *  (a) Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog throwing
 *      "date(): Argument #2 ($timestamp) must be of type ?int, false given" (OBS-0012, 30x)
 *      -> would prevent valid created_at timestamps from landing in the order/invoice log table.
 *  (b) Venture7/AutoInvoice/Model/InvoiceManagement.php passing a null order item into
 *      Magento\Sales\Model\Order\Invoice\Item::setOrderItem() (OBS-0005, 2x)
 *      -> would abort invoice creation / leave invoice items unlinked to order items.
 *
 * This test asserts the persisted state that the reconciled behavior requires:
 *  - venture7_invoice_log rows (Venture7\AutoInvoice\etc\db_schema.xml) have valid,
 *    non-null, correctly formatted created_at datetimes.
 *  - sales_invoice_item rows have a non-null order_item_id (i.e. invoices are fully
 *    linked to order items, per expected behavior step 2 "An invoice is generated successfully").
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AutoInvoiceOrderImportLogAndInvoiceLinkTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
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

    /**
     * Schema sanity: venture7_invoice_log must exist with a non-nullable datetime created_at,
     * as declared in Venture7\AutoInvoice\etc\db_schema.xml.
     */
    public function testInvoiceLogTableSchemaHasNonNullableCreatedAt(): void
    {
        $table = $this->prefix . 'venture7_invoice_log';

        $stmt = $this->pdo->prepare(
            'SELECT DATA_TYPE, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $stmt->execute([$table, 'created_at']);
        $column = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($column === false) {
            $this->markTestSkipped("Table {$table} (or column created_at) not present in this environment.");
            return;
        }

        $this->assertSame('datetime', $column['DATA_TYPE'], 'created_at column must be of type datetime per db_schema.xml');
        $this->assertSame('NO', $column['IS_NULLABLE'], 'created_at column must be non-nullable per db_schema.xml (on_update="false", nullable="false")');
    }

    /**
     * Regression check for OBS-0012: order/invoice import log rows must have valid,
     * non-empty created_at timestamps. A recurrence of the
     * "date(): Argument #2 ($timestamp) must be of type ?int, false given" TypeError
     * would either prevent the row from being written at all, or (if suppressed)
     * leave a malformed/empty timestamp behind.
     */
    public function testOrderImportInvoiceLogRowsHaveValidTimestamps(): void
    {
        $table = $this->prefix . 'venture7_invoice_log';

        $exists = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $exists->execute([$table]);
        if ((int)$exists->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$table} does not exist in this environment.");
            return;
        }

        $stmt = $this->pdo->query(
            "SELECT entity_id, nav_invoice_number, bp_order_number, status, created_at " .
            "FROM {$table} ORDER BY entity_id DESC LIMIT 100"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($rows) === 0) {
            $this->markTestSkipped("No rows present in {$table} to assert against.");
            return;
        }

        foreach ($rows as $row) {
            $this->assertNotNull(
                $row['created_at'],
                "venture7_invoice_log.entity_id={$row['entity_id']} has NULL created_at; " .
                "indicates the saveOrderImportLog timestamp TypeError (OBS-0012) is still occurring."
            );
            $this->assertNotSame(
                '',
                trim((string)$row['created_at']),
                "venture7_invoice_log.entity_id={$row['entity_id']} has an empty created_at."
            );
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                $row['created_at'],
                "venture7_invoice_log.entity_id={$row['entity_id']} created_at '{$row['created_at']}' is not a well-formed " .
                "'Y-m-d H:i:s' datetime, consistent with a false/invalid timestamp reaching date()."
            );
        }
    }

    /**
     * Regression check for OBS-0005: invoices must be fully linked to their order items.
     * A null order item reaching Invoice\Item::setOrderItem() would abort invoice
     * creation for the affected item, which (if partially persisted) would surface
     * as a sales_invoice_item row with a NULL order_item_id.
     */
    public function testNoInvoiceItemsAreMissingOrderItemLink(): void
    {
        $invoiceItemTable = $this->prefix . 'sales_invoice_item';

        $exists = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $exists->execute([$invoiceItemTable]);
        if ((int)$exists->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$invoiceItemTable} does not exist in this environment.");
            return;
        }

        $stmt = $this->pdo->query(
            "SELECT COUNT(*) AS orphan_count FROM {$invoiceItemTable} WHERE order_item_id IS NULL"
        );
        $orphanCount = (int)$stmt->fetchColumn();

        $this->assertSame(
            0,
            $orphanCount,
            "Found {$orphanCount} sales_invoice_item row(s) with NULL order_item_id. " .
            "This indicates the null-order-item TypeError in Venture7/AutoInvoice/Model/InvoiceManagement.php " .
            "(OBS-0005) is aborting/corrupting invoice creation for rental orders."
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
