<?php
/**
 * rec_id: REC-0056
 * intent_id: TI-0056
 * decision: behavior_regressed
 * Cited observations: OBS-0012, OBS-1865
 *
 * OBS-0012 shows Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog
 * throwing 'date(): Argument #2 ($timestamp) must be of type ?int, false given' 30 times
 * between 2026-06-22 and 2026-06-26, meaning invoice import log entries fail to persist
 * (missing/orphaned rows, invalid timestamps). OBS-1865 confirms NAV sync activity was
 * occurring during this window, making the failure operationally impactful.
 *
 * This test asserts against the real database that the AutoInvoice order-import-log table
 * exists, contains entries from a completed import cycle, and that NO row has a missing
 * or malformed created_at timestamp or an empty/missing status -- the exact symptom the
 * date() TypeError regression produces.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AutoInvoiceOrderImportLogIntegrityTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $dbName;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $this->dbName = $name;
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

    /**
     * Locate the AutoInvoice order-import-log table without hardcoding an unverified
     * internal table name -- we only know the responsible class
     * (Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog), not the
     * exact table name, so we discover it defensively via information_schema.
     */
    private function findOrderImportLogTable(): ?string
    {
        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME FROM information_schema.tables ' .
            'WHERE TABLE_SCHEMA = :schema AND TABLE_NAME LIKE :pattern ' .
            'ORDER BY TABLE_NAME ASC'
        );
        $pattern = '%' . $this->prefix . '%order_import_log%';
        $stmt->execute(['schema' => $this->dbName, 'pattern' => $pattern]);
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        return $rows[0] ?? null;
    }

    private function getColumns(string $table): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
        );
        $stmt->execute(['schema' => $this->dbName, 'table' => $table]);

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function testOrderImportLogTableExistsWithExpectedShape(): void
    {
        $table = $this->findOrderImportLogTable();

        $this->assertNotNull(
            $table,
            'No AutoInvoice order-import-log table found in the schema. ' .
            'Venture7\\AutoInvoice\\Model\\OrderImportLogManagement::saveOrderImportLog ' .
            'is expected to persist entries to such a table (OBS-0012).'
        );

        $columns = array_map('strtolower', $this->getColumns($table));

        $hasTimestampColumn = in_array('created_at', $columns, true)
            || in_array('created_time', $columns, true)
            || in_array('log_date', $columns, true);
        $hasStatusColumn = in_array('status', $columns, true);

        $this->assertTrue(
            $hasTimestampColumn,
            "Table `{$table}` is missing a created_at/timestamp column needed to verify log entries."
        );
        $this->assertTrue(
            $hasStatusColumn,
            "Table `{$table}` is missing a `status` column needed to verify import statuses."
        );
    }

    public function testNoMissingOrOrphanedImportLogEntriesAfterImportCycle(): void
    {
        $table = $this->findOrderImportLogTable();
        if ($table === null) {
            $this->fail(
                'AutoInvoice order-import-log table not found; cannot verify import log ' .
                'integrity (regression per OBS-0012 may be preventing the table/rows from existing).'
            );
        }

        $columns = array_map('strtolower', $this->getColumns($table));
        $timestampColumn = null;
        foreach (['created_at', 'created_time', 'log_date'] as $candidate) {
            if (in_array($candidate, $columns, true)) {
                $timestampColumn = $candidate;
                break;
            }
        }

        $this->assertNotNull(
            $timestampColumn,
            "Table `{$table}` has no recognizable timestamp column to validate."
        );
        $this->assertContains(
            'status',
            $columns,
            "Table `{$table}` has no `status` column to validate."
        );

        // Precondition: at least one full invoice import cycle has completed.
        $totalStmt = $this->pdo->query("SELECT COUNT(*) FROM `{$table}`");
        $total = (int) $totalStmt->fetchColumn();

        $this->assertGreaterThan(
            0,
            $total,
            "Expected at least one persisted row in `{$table}` from a completed import cycle, " .
            "but the table is empty -- consistent with saveOrderImportLog failing to persist " .
            "entries due to the date() TypeError (OBS-0012)."
        );

        // Regression check: no row should have a missing/invalid timestamp.
        $badTimestampStmt = $this->pdo->query(
            "SELECT COUNT(*) FROM `{$table}` " .
            "WHERE `{$timestampColumn}` IS NULL " .
            "OR `{$timestampColumn}` = '0000-00-00 00:00:00' " .
            "OR `{$timestampColumn}` = ''"
        );
        $badTimestampCount = (int) $badTimestampStmt->fetchColumn();

        $this->assertSame(
            0,
            $badTimestampCount,
            "Found {$badTimestampCount} row(s) in `{$table}` with a NULL/invalid " .
            "`{$timestampColumn}` value. This is the direct persisted-data symptom of the " .
            "date(): Argument #2 (\$timestamp) must be of type ?int, false given TypeError " .
            "in Venture7\\AutoInvoice\\Model\\OrderImportLogManagement::saveOrderImportLog (OBS-0012)."
        );

        // Regression check: no orphaned entries -- every row must have a status recorded.
        $badStatusStmt = $this->pdo->query(
            "SELECT COUNT(*) FROM `{$table}` WHERE `status` IS NULL OR `status` = ''"
        );
        $badStatusCount = (int) $badStatusStmt->fetchColumn();

        $this->assertSame(
            0,
            $badStatusCount,
            "Found {$badStatusCount} row(s) in `{$table}` with a missing/empty `status` value, " .
            "indicating orphaned or incomplete invoice import log entries, violating the " .
            "requirement that import logs show accurate, expected statuses with no orphaned entries."
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
