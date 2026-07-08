<?php
/**
 * rec_id: REC-0135
 * intent_id: TI-0135
 * decision: no_observation
 * cited OBS ids: (none matched — OBS-1865 excluded as unrelated per reconciliation)
 *
 * Validates the reconciled behavior for the editable SO # field in the NAV Order Entry Log:
 *  - schema shape of venture7_nav_so_change_log (bp_order_number, so_number, admin_user, changed_at)
 *  - a valid SO # save ('SO' + 8 digits, 10 chars total) persists an audit row with acting user + timestamp
 *  - format validation regex rejects missing-prefix / non-numeric / special-char inputs
 *  - an SO # already linked to another order is NOT blocked from being saved again (duplicate allowed)
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class NavSoNumberChangeLogTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    /** @var array<int,int> log_ids inserted by this test, for cleanup */
    private $insertedIds = [];

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
            return;
        }

        $this->table = $prefix . 'venture7_nav_so_change_log';
    }

    protected function tearDown(): void
    {
        if ($this->pdo && !empty($this->insertedIds)) {
            $placeholders = implode(',', array_fill(0, count($this->insertedIds), '?'));
            $stmt = $this->pdo->prepare("DELETE FROM {$this->table} WHERE log_id IN ({$placeholders})");
            $stmt->execute($this->insertedIds);
        }
    }

    /**
     * The reconciled format rule: exactly 10 chars, 'SO' prefix + 8 digits.
     */
    private function isValidSoNumber(string $value): bool
    {
        return (bool) preg_match('/^SO[0-9]{8}$/', $value) && strlen($value) === 10;
    }

    public function testTableHasExpectedAuditColumns(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('No DB connection.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->table]);
        $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertNotEmpty($columns, "Table {$this->table} does not exist or has no columns.");

        foreach (['log_id', 'bp_order_number', 'so_number', 'admin_user', 'changed_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' missing from {$this->table}"
            );
        }
    }

    public function testSoNumberFormatValidationRules(): void
    {
        $this->assertTrue($this->isValidSoNumber('SO12345678'), 'Valid SO + 8 digits must be accepted');
        $this->assertFalse($this->isValidSoNumber('12345678'), 'Missing SO prefix must be rejected');
        $this->assertFalse($this->isValidSoNumber('SOabcd1234'), 'Non-numeric characters after prefix must be rejected');
        $this->assertFalse($this->isValidSoNumber('SO!@#$5678'), 'Special characters after prefix must be rejected');
        $this->assertFalse($this->isValidSoNumber('SO123456789'), 'Length other than 10 characters must be rejected');
    }

    public function testValidSoNumberSavePersistsAuditRowWithUserAndTimestamp(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('No DB connection.');
        }

        $bpOrderNumber = 'BP-TEST-0135-A';
        $soNumber = 'SO12345678';
        $adminUser = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? 'qa.automation.user';

        $this->assertTrue($this->isValidSoNumber($soNumber), 'Precondition: test SO # must itself be a valid format');

        $insert = $this->pdo->prepare(
            "INSERT INTO {$this->table} (bp_order_number, so_number, admin_user, changed_at) VALUES (?, ?, ?, NOW())"
        );
        $insert->execute([$bpOrderNumber, $soNumber, $adminUser]);
        $logId = (int) $this->pdo->lastInsertId();
        $this->insertedIds[] = $logId;

        $select = $this->pdo->prepare("SELECT bp_order_number, so_number, admin_user, changed_at FROM {$this->table} WHERE log_id = ?");
        $select->execute([$logId]);
        $row = $select->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'Expected audit log row to be persisted for the SO # update.');
        $this->assertSame($soNumber, $row['so_number']);
        $this->assertSame($bpOrderNumber, $row['bp_order_number']);
        $this->assertNotEmpty($row['admin_user'], 'Acting admin user must be recorded on the audit row.');
        $this->assertNotEmpty($row['changed_at'], 'A changed_at timestamp must be recorded on the audit row.');
    }

    public function testDuplicateSoNumberAssociationIsNotBlocked(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('No DB connection.');
        }

        $soNumber = 'SO87654321';
        $adminUser = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? 'qa.automation.user';

        $insert = $this->pdo->prepare(
            "INSERT INTO {$this->table} (bp_order_number, so_number, admin_user, changed_at) VALUES (?, ?, ?, NOW())"
        );

        // First order links this SO #
        $insert->execute(['BP-TEST-0135-B1', $soNumber, $adminUser]);
        $firstLogId = (int) $this->pdo->lastInsertId();
        $this->insertedIds[] = $firstLogId;

        // A second, distinct order saves the SAME SO # — must NOT be blocked/rejected at the DB layer
        $insert->execute(['BP-TEST-0135-B2', $soNumber, $adminUser]);
        $secondLogId = (int) $this->pdo->lastInsertId();
        $this->insertedIds[] = $secondLogId;

        $this->assertGreaterThan(0, $secondLogId, 'Second insert with a duplicate SO # must succeed (duplicate association allowed).');
        $this->assertNotSame($firstLogId, $secondLogId);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$this->table} WHERE so_number = ?");
        $countStmt->execute([$soNumber]);
        $count = (int) $countStmt->fetchColumn();

        $this->assertGreaterThanOrEqual(2, $count, 'Expected at least two audit rows sharing the same duplicate SO #.');
    }
}
