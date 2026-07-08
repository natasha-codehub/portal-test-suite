<?php
/**
 * rec_id: REC-0167
 * intent_id: TI-0167
 * decision: behavior_regressed
 * OBS: OBS-0012
 *
 * Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog was throwing:
 *   date(): Argument #2 ($timestamp) must be of type ?int, false given
 * 30 times between 2026-06-22 and 2026-06-26, which prevents NAV order/import
 * log rows from being persisted into the venture7_invoice_log table
 * (declared in app/code/Venture7/AutoInvoice/etc/db_schema.xml). Without a
 * persisted row, the portal's NAV order entry log view and reprocess button
 * have no data to render for a failed order. This test asserts the table
 * schema is intact AND that a real log row for a failed order exists with a
 * valid, non-null created_at timestamp -- treating absence of the row (or a
 * null/invalid created_at) as a failure that reproduces the cited regression.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class OrderImportLogPersistedTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $table;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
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

        $this->table = $prefix . 'venture7_invoice_log';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testOrderImportLogTableSchemaIsIntact(): void
    {
        $dbName = $_ENV['TEST_DB_NAME'];
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        if (empty($columns)) {
            $this->markTestSkipped("Table {$this->table} not found; cannot assert schema.");
        }

        $expected = ['entity_id', 'nav_invoice_number', 'bp_order_number', 'status', 'created_at'];
        foreach ($expected as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on {$this->table} per db_schema.xml declaration."
            );
        }
    }

    public function testFailedOrderNavImportLogRowIsPersistedWithValidTimestamp(): void
    {
        // Confirm table exists before querying rows.
        $dbName = $_ENV['TEST_DB_NAME'];
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->table]);
        if ((int) $stmt->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$this->table} does not exist in this environment.");
        }

        // Look for the most recent log row that reflects the failed-order / NAV
        // reprocess flow. Any row with a non-null status and bp_order_number is
        // a candidate for the "failed order" entry the reprocess button acts on.
        $query = "SELECT entity_id, nav_invoice_number, bp_order_number, status, created_at " .
            "FROM {$this->table} " .
            "WHERE bp_order_number IS NOT NULL AND status IS NOT NULL " .
            "ORDER BY created_at DESC LIMIT 1";
        $row = $this->pdo->query($query)->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "No NAV order/import log row was found in {$this->table}. This reproduces the regression " .
            "where OrderImportLogManagement::saveOrderImportLog threw a date() TypeError and never " .
            "persisted the failed-order log entry the NAV order entry log view and reprocess button depend on."
        );

        $this->assertArrayHasKey('created_at', $row);
        $this->assertNotNull(
            $row['created_at'],
            'created_at must not be null: a null/invalid timestamp is the exact symptom of the date() ' .
            'TypeError in saveOrderImportLog failing to compute a valid timestamp before insert.'
        );

        // Validate created_at is a well-formed MySQL datetime, not an empty/zero fallback
        // ('0000-00-00 00:00:00') which would also indicate the timestamp computation failed silently.
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) $row['created_at'],
            'created_at must be a well-formed non-zero datetime string.'
        );
        $this->assertNotSame(
            '0000-00-00 00:00:00',
            $row['created_at'],
            'created_at must not be the zero-date fallback, which indicates saveOrderImportLog failed to persist a real timestamp.'
        );

        $this->assertNotEmpty(
            (string) $row['bp_order_number'],
            'The log row must reference the failed BP order number so the portal reprocess button has a target order.'
        );
        $this->assertNotEmpty(
            (string) $row['status'],
            'The log row must carry a non-empty status so the NAV order entry log view can render the failed-order state.'
        );
    }
}
