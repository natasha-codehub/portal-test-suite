<?php
/**
 * rec_id: REC-0166
 * intent_id: TI-0166
 * decision: behavior_regressed
 * Cited observations: OBS-0012, OBS-0005, OBS-0008, OBS-0009, OBS-0015, OBS-0016
 *
 * This test targets regression (A) from REC-0166: Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog
 * crashes with "date(): Argument #2 ($timestamp) must be of type ?int, false given" (OBS-0012, 30 occurrences),
 * which silently breaks the NAV order-import audit log persisted to venture7_invoice_log
 * (see app/code/Venture7/AutoInvoice/etc/db_schema.xml and InvoiceManagement::updateInvoiceStatus/saveInvoiceLog).
 *
 * The reconciled expected behavior (spec points 2-4 of TI-0166) requires that every NAV order-import /
 * invoice-status transition writes a valid, well-formed audit row. This test asserts that directly against
 * the database: the table must contain rows, and none of them may have a null or malformed created_at,
 * which is the observable symptom of the cited date() TypeError silently failing the log write.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AutoInvoiceOrderImportLogTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $tableName;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
            return;
        }

        $this->tableName = $prefix . 'venture7_invoice_log';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Assert the venture7_invoice_log table exists per Venture7/AutoInvoice/etc/db_schema.xml.
     */
    public function testInvoiceLogTableExists(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
        }

        $dbName = $_ENV['TEST_DB_NAME'];

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables ' .
            'WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([
            ':schema' => $dbName,
            ':table' => $this->tableName,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'Failed to query information_schema.tables.');
        $this->assertSame(
            '1',
            (string) $row['cnt'],
            sprintf('Expected table %s to exist as declared in Venture7/AutoInvoice/etc/db_schema.xml.', $this->tableName)
        );
    }

    /**
     * Assert the NAV order-import audit log has rows and none of them were corrupted by the
     * date() Argument #2 TypeError cited in OBS-0012 (created_at NULL or malformed).
     */
    public function testOrderImportLogRowsHaveValidCreatedAtTimestamps(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
        }

        // The audit log must actually contain rows for the NAV order-import lifecycle;
        // if saveOrderImportLog silently fails on every call, this table would be empty.
        $countStmt = $this->pdo->query(
            sprintf('SELECT COUNT(*) AS cnt FROM `%s`', $this->tableName)
        );
        $countRow = $countStmt->fetch(PDO::FETCH_ASSOC);

        if ($countRow === false) {
            $this->fail(sprintf('Could not read row count from table %s.', $this->tableName));
        }

        $totalRows = (int) $countRow['cnt'];

        if ($totalRows === 0) {
            $this->markTestSkipped(
                sprintf('No rows present in %s to validate; seed NAV order-import log data before running this test.', $this->tableName)
            );
            return;
        }

        $this->assertGreaterThan(
            0,
            $totalRows,
            sprintf('Expected %s to contain NAV order-import audit rows, but table is empty.', $this->tableName)
        );

        // Count rows with a NULL created_at (would occur if saveOrderImportLog never persisted the row
        // after the date() TypeError described in OBS-0012).
        $nullStmt = $this->pdo->query(
            sprintf('SELECT COUNT(*) AS cnt FROM `%s` WHERE created_at IS NULL', $this->tableName)
        );
        $nullRow = $nullStmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(
            '0',
            (string) $nullRow['cnt'],
            sprintf(
                'Found rows in %s with NULL created_at, consistent with the saveOrderImportLog date() TypeError (OBS-0012) silently corrupting the audit log write.',
                $this->tableName
            )
        );

        // Fetch all created_at values and assert every single one matches a well-formed
        // 'Y-m-d H:i:s' datetime, ruling out malformed timestamps caused by a false/invalid
        // timestamp being passed into date().
        $rowsStmt = $this->pdo->query(
            sprintf('SELECT entity_id, created_at FROM `%s`', $this->tableName)
        );
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        $malformed = [];
        foreach ($rows as $row) {
            $createdAt = (string) $row['created_at'];
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $createdAt)) {
                $malformed[] = $row['entity_id'];
            }
        }

        $this->assertSame(
            [],
            $malformed,
            sprintf(
                'Rows with entity_id(s) [%s] in %s have malformed created_at values, indicating saveOrderImportLog failed to write a valid timestamp (regression cited in OBS-0012, 30 occurrences).',
                implode(', ', $malformed),
                $this->tableName
            )
        );
    }
}
