<?php
/**
 * rec_id: REC-0270
 * intent_id: TI-0270
 * decision: behavior_regressed
 * cited OBS: OBS-0012
 *
 * Asserts that the NAV Order Entry Log persistence layer
 * (Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog)
 * successfully writes/updates a log row with a valid Status after a
 * Reprocess event, rather than throwing the TypeError
 * "date(): Argument #2 ($timestamp) must be of type ?int, false given"
 * observed 30x in production logs (OBS-0012), which currently prevents
 * the order import log row from ever reflecting the new processing state.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class OrderImportLogReprocessTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $table;

    /** @var string */
    private $dbName;

    protected function setUp(): void
    {
        $host   = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user   = $_ENV['TEST_DB_USER'] ?? null;
        $pass   = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_* environment variables are not fully configured.');
        }

        $navOrderNo = $_ENV['TEST_NAV_ORDER_NO'] ?? null;
        if (!$navOrderNo) {
            $this->markTestSkipped('TEST_NAV_ORDER_NO env var (a qualifying reprocessed order) is not configured.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->dbName = $dbName;
        $this->table = $prefix . 'venture7_autoinvoice_order_import_log';
    }

    /**
     * The NAV Order Entry Log persistence table must exist with the
     * columns the admin grid renders: Customer Email, NAV Order No,
     * Status, Parameters.
     */
    public function testOrderImportLogTableHasRequiredColumns(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns '
            . 'WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([
            ':schema' => $this->dbName,
            ':table' => $this->table,
        ]);
        $columns = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN));

        if (empty($columns)) {
            $this->markTestSkipped(
                "Table {$this->table} not found in schema {$this->dbName}; "
                . 'cannot verify NAV Order Entry Log persistence shape.'
            );
        }

        foreach (['customer_email', 'nav_order_no', 'status', 'parameters'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on {$this->table} "
                . 'to support the NAV Order Entry Log grid columns.'
            );
        }
    }

    /**
     * After the Reprocess hyperlink has been triggered for the qualifying
     * order identified by TEST_NAV_ORDER_NO, the log row must have been
     * persisted with a valid, non-null Status reflecting the new
     * processing state synced from NAV. This fails while
     * OrderImportLogManagement::saveOrderImportLog throws the date()
     * TypeError, because in that case the row is never written/updated.
     */
    public function testReprocessedOrderLogRowHasValidStatus(): void
    {
        $navOrderNo = $_ENV['TEST_NAV_ORDER_NO'];

        $exists = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables '
            . 'WHERE table_schema = :schema AND table_name = :table'
        );
        $exists->execute([':schema' => $this->dbName, ':table' => $this->table]);
        if ((int) $exists->fetchColumn() === 0) {
            $this->markTestSkipped(
                "Table {$this->table} not found; cannot assert reprocessed log row."
            );
        }

        $stmt = $this->pdo->prepare(
            "SELECT status, nav_order_no, customer_email FROM {$this->table} "
            . 'WHERE nav_order_no = :nav_order_no '
            . 'ORDER BY entity_id DESC LIMIT 1'
        );
        $stmt->execute([':nav_order_no' => $navOrderNo]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a persisted NAV Order Entry Log row for NAV Order No '{$navOrderNo}' "
            . 'after the Reprocess action was triggered, but none was found. '
            . 'This indicates saveOrderImportLog failed to persist the row '
            . '(see OBS-0012 date() TypeError).'
        );

        $this->assertArrayHasKey('status', $row);
        $this->assertNotNull(
            $row['status'],
            'Status column must not be NULL after reprocessing; a NULL status '
            . 'indicates saveOrderImportLog crashed before persisting the new state.'
        );
        $this->assertIsString($row['status']);
        $this->assertNotSame(
            '',
            trim($row['status']),
            'Status column must reflect a concrete post-reprocess processing state, not an empty string.'
        );
    }
}
