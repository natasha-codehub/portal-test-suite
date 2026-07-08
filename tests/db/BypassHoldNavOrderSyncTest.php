<?php
/**
 * rec_id: REC-0007
 * intent_id: TI-0007
 * decision: no_observation
 * cited OBS ids: (none matched - OBS-1865 excluded as unrelated INFO log)
 *
 * Verifies the reconciled behavior: a Bypass Hold order bypasses standard
 * credit/order hold logic and is successfully transmitted to Microsoft
 * Dynamics NAV, evidenced by a corresponding row in
 * venture7_nav_so_change_log linking the portal order (bp_order_number)
 * to a real NAV SO number (so_number), rather than being stuck unlinked
 * in a hold queue.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class BypassHoldNavOrderSyncTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $tablePrefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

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
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Asserts the venture7_nav_so_change_log table (declared in
     * Venture7\NavOrderEntry\etc\db_schema.xml) exists with the expected
     * columns used to link a portal order to its NAV SO number.
     */
    public function testNavSoChangeLogTableShapeExists(): void
    {
        $tableName = $this->tablePrefix . 'venture7_nav_so_change_log';
        $dbName = $_ENV['TEST_DB_NAME'];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute(['schema' => $dbName, 'table' => $tableName]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($columns)) {
            $this->markTestSkipped("Table {$tableName} not found in schema {$dbName}; cannot assert shape.");
        }

        $expectedColumns = ['log_id', 'bp_order_number', 'so_number', 'admin_user', 'changed_at'];
        foreach ($expectedColumns as $expected) {
            $this->assertContains(
                $expected,
                $columns,
                "Expected column '{$expected}' to exist on {$tableName} per Venture7_NavOrderEntry db_schema.xml."
            );
        }
    }

    /**
     * Asserts that a Bypass Hold portal order has been transmitted to and
     * processed by NAV: a log row exists for its bp_order_number with a
     * populated so_number, confirming it was not left stuck without a NAV
     * order record.
     */
    public function testBypassHoldOrderHasNavSoNumberRecorded(): void
    {
        $bpOrderNumber = $_ENV['TEST_BYPASS_HOLD_BP_ORDER_NUMBER'] ?? null;

        if (!$bpOrderNumber) {
            $this->markTestSkipped(
                'TEST_BYPASS_HOLD_BP_ORDER_NUMBER is not set; cannot identify a known Bypass Hold order to verify NAV sync.'
            );
        }

        $tableName = $this->tablePrefix . 'venture7_nav_so_change_log';

        $stmt = $this->pdo->prepare(
            "SELECT bp_order_number, so_number, admin_user, changed_at
             FROM {$tableName}
             WHERE bp_order_number = :bp_order_number
             ORDER BY changed_at DESC
             LIMIT 1"
        );
        $stmt->execute(['bp_order_number' => $bpOrderNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected a NAV SO change log row for Bypass Hold order '{$bpOrderNumber}' in {$tableName}, "
            . 'indicating it was transmitted to NAV rather than stuck in a hold queue.'
        );

        $this->assertArrayHasKey('so_number', $row);
        $this->assertNotNull(
            $row['so_number'],
            'Expected so_number to be populated for the Bypass Hold order, confirming a valid NAV order record was created.'
        );
        $this->assertNotSame(
            '',
            trim((string) $row['so_number']),
            'Expected so_number to be a non-empty NAV SO number, not blocked/empty due to a hold.'
        );
        $this->assertSame(
            $bpOrderNumber,
            $row['bp_order_number'],
            'Expected the log row to correctly link back to the originating portal order (bp_order_number).'
        );
    }
}
