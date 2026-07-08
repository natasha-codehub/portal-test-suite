<?php
/**
 * rec_id: REC-0147
 * intent_id: TI-0147
 * decision: behavior_regressed
 * Cited observations: OBS-0067 (INFO - "Order Placed! Waiting for account approval"), OBS-0012 (ERROR - Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog TypeError: date() Argument #2 ($timestamp) must be of type ?int, false given)
 *
 * This test asserts the RECONCILED (correct) behavior: when a Primary user with no NAV
 * account places an order, the NAV Import Log must persist a row with status
 * 'Pending Account Activation' (not 'Failed'), and that row's timestamp column must be a
 * valid, non-null date -- i.e. saveOrderImportLog must have actually succeeded despite the
 * date(false) TypeError bug reported in OBS-0012. If the bug is present, either no row is
 * persisted, or the row lacks a valid timestamp, and this test will fail.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class NavImportLogPendingAccountActivationTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';
    private ?string $importLogTable = null;
    private ?string $statusColumn = null;
    private ?string $dateColumn = null;
    private ?string $orderRefColumn = null;
    private string $dbName = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER not set.');
            return;
        }

        $this->dbName = $name;

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
            return;
        }

        // Resolve the AutoInvoice order-import-log table dynamically since no db_schema.xml
        // for Venture7\AutoInvoice was provided; we do not fabricate a fixed table name.
        $stmt = $this->pdo->prepare(
            "SELECT TABLE_NAME FROM information_schema.tables
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME LIKE ?
             ORDER BY TABLE_NAME ASC"
        );
        $likePattern = $this->prefix . '%import_log%';
        $stmt->execute([$this->dbName, $likePattern]);
        $candidates = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($candidates)) {
            $this->markTestSkipped(
                'No order import log table found matching pattern "' . $likePattern . '" in schema ' . $this->dbName
            );
            return;
        }

        $this->importLogTable = $candidates[0];

        // Discover relevant columns rather than assuming exact names.
        $colStmt = $this->pdo->prepare(
            "SELECT COLUMN_NAME FROM information_schema.columns WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?"
        );
        $colStmt->execute([$this->dbName, $this->importLogTable]);
        $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

        $statusCandidates = ['status', 'import_status', 'order_status', 'log_status', 'nav_status'];
        $dateCandidates = ['created_at', 'updated_at', 'log_date', 'created_time', 'log_created_at'];
        $orderRefCandidates = ['order_id', 'sales_order_id', 'increment_id', 'order_increment_id', 'entity_id'];

        foreach ($statusCandidates as $c) {
            if (in_array($c, $columns, true)) {
                $this->statusColumn = $c;
                break;
            }
        }
        foreach ($dateCandidates as $c) {
            if (in_array($c, $columns, true)) {
                $this->dateColumn = $c;
                break;
            }
        }
        foreach ($orderRefCandidates as $c) {
            if (in_array($c, $columns, true)) {
                $this->orderRefColumn = $c;
                break;
            }
        }

        if (!$this->statusColumn || !$this->dateColumn || !$this->orderRefColumn) {
            $this->markTestSkipped(
                'Could not resolve required columns (status/date/order-ref) on table ' . $this->importLogTable
            );
        }
    }

    public function testOrderImportLogPersistsPendingAccountActivationWithValidTimestamp(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        if (!$email) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL not set.');
        }

        $ordersTable = $this->prefix . 'sales_order';

        // Find recent orders for the Primary user (core Magento sales_order columns are stable).
        $orderStmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id FROM {$ordersTable}
             WHERE customer_email = ?
             ORDER BY entity_id DESC
             LIMIT 25"
        );
        $orderStmt->execute([$email]);
        $orders = $orderStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($orders)) {
            $this->markTestSkipped('No sales_order rows found for TEST_PRIMARY_USER_EMAIL; cannot verify import log linkage.');
        }

        $entityIds = array_column($orders, 'entity_id');
        $incrementIds = array_column($orders, 'increment_id');

        $fullImportLogTable = $this->prefix . $this->importLogTable;
        $placeholders = implode(',', array_fill(0, count($entityIds), '?'));

        // Match on whichever order-reference values the resolved column plausibly stores
        // (entity_id or increment_id), since the exact FK semantics were not shown to us.
        $params = array_merge($entityIds, $incrementIds);
        $refPlaceholders = implode(',', array_fill(0, count($params), '?'));

        $logStmt = $this->pdo->prepare(
            "SELECT {$this->statusColumn} AS status_val, {$this->dateColumn} AS date_val
             FROM {$fullImportLogTable}
             WHERE {$this->orderRefColumn} IN ({$refPlaceholders})"
        );
        $logStmt->execute($params);
        $logRows = $logStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $logRows,
            "Expected at least one NAV import log row in {$fullImportLogTable} for the Primary user's order(s), " .
            "but none were found. This indicates saveOrderImportLog failed to persist a row " .
            "(consistent with the date()/false-timestamp TypeError reported in OBS-0012)."
        );

        $pendingRows = array_filter($logRows, function ($row) {
            return stripos((string)$row['status_val'], 'Pending Account Activation') !== false;
        });

        $failedRows = array_filter($logRows, function ($row) {
            return stripos((string)$row['status_val'], 'Failed') !== false;
        });

        $this->assertNotEmpty(
            $pendingRows,
            "Expected at least one import log row with status 'Pending Account Activation' " .
            "for the Primary user's order(s) placed with no NAV account assigned (per OBS-0067 'Waiting for account approval'), " .
            "none were found among statuses: " . json_encode(array_column($logRows, 'status_val'))
        );

        $this->assertEmpty(
            $failedRows,
            "Expected NO import log rows with status 'Failed' for this scenario (spec requires 'Pending Account Activation' " .
            "instead of 'Failed'), but found: " . json_encode(array_column($failedRows, 'status_val'))
        );

        foreach ($pendingRows as $row) {
            $this->assertNotNull(
                $row['date_val'],
                "Import log row with status 'Pending Account Activation' has a NULL {$this->dateColumn}, " .
                "consistent with the date()/false-timestamp TypeError in OBS-0012 preventing a valid timestamp from being saved."
            );
            $this->assertNotSame(
                '',
                (string)$row['date_val'],
                "Import log row with status 'Pending Account Activation' has an empty {$this->dateColumn} value."
            );
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}([ T]\d{2}:\d{2}:\d{2})?$/',
                (string)$row['date_val'],
                "Import log {$this->dateColumn} value '{$row['date_val']}' is not a well-formed date/datetime string, " .
                "suggesting saveOrderImportLog wrote a corrupted timestamp (root cause of OBS-0012's date(false) TypeError)."
            );
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
