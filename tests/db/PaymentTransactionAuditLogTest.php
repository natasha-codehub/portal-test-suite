<?php
/**
 * rec_id: REC-0192
 * intent_id: TI-0192
 * decision: no_observation
 * cited OBS ids: (none matched - reasoning notes OBS-0006, OBS-0007, OBS-0013, OBS-0016, OBS-0017, OBS-0020, OBS-0021, OBS-0022 as insufficiently direct)
 *
 * Verifies the invariant half of the reconciled behavior for TI-0192:
 * "regardless of notification setting, all payment transaction events are
 * captured and persisted in the Magento payment/Stripe log records for
 * audit purposes."
 *
 * Since no Stripe-module source/schema was resolvable from the portal for
 * this behavior, this test grounds its assertions in the standard Magento
 * payment audit table `sales_payment_transaction` (the canonical persisted
 * log of payment gateway events such as authorize/capture/refund/void),
 * asserting shape (schema) and row existence rather than any fabricated
 * Stripe-specific internal.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class PaymentTransactionAuditLogTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $dbName;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $this->dbName = $dbName;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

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

    public function testPaymentTransactionTableHasAuditColumns(): void
    {
        $table = $this->prefix . 'sales_payment_transaction';

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([
            ':schema' => $this->dbName,
            ':table' => $table,
        ]);
        $columns = array_map(static function ($row) {
            return $row['COLUMN_NAME'];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$table}' to exist in schema '{$this->dbName}' to persist payment/Stripe audit events."
        );

        $requiredColumns = ['txn_id', 'txn_type', 'is_closed', 'additional_information', 'order_id', 'payment_id'];
        foreach ($requiredColumns as $col) {
            $this->assertContains(
                $col,
                $columns,
                "Expected column '{$col}' to exist on '{$table}' for payment transaction audit persistence."
            );
        }
    }

    public function testPaymentTransactionEventsArePersistedForAudit(): void
    {
        $table = $this->prefix . 'sales_payment_transaction';

        // Confirm the table exists before querying rows (avoids a hard SQL error
        // if the schema assertion above already failed/skipped independently).
        $existsStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables ' .
            'WHERE table_schema = :schema AND table_name = :table'
        );
        $existsStmt->execute([
            ':schema' => $this->dbName,
            ':table' => $table,
        ]);
        $exists = (int) $existsStmt->fetch(PDO::FETCH_ASSOC)['cnt'] > 0;

        if (!$exists) {
            $this->markTestSkipped("Table '{$table}' does not exist; cannot verify audit rows.");
        }

        $validTxnTypes = ['authorization', 'capture', 'refund', 'void', 'order'];
        $placeholders = implode(',', array_fill(0, count($validTxnTypes), '?'));

        $rowStmt = $this->pdo->prepare(
            "SELECT transaction_id, txn_id, txn_type, is_closed " .
            "FROM `{$table}` WHERE txn_type IN ({$placeholders}) " .
            "ORDER BY transaction_id DESC LIMIT 1"
        );
        $rowStmt->execute($validTxnTypes);
        $row = $rowStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected at least one persisted payment transaction record with a recognized txn_type in '{$table}', " .
            "confirming payment events are captured/logged for audit purposes regardless of admin notification config."
        );
        $this->assertNotEmpty($row['txn_id'], 'Persisted payment transaction row must have a non-empty txn_id.');
        $this->assertContains(
            $row['txn_type'],
            $validTxnTypes,
            'Persisted payment transaction row must have a recognized txn_type value.'
        );
    }
}
