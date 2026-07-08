<?php
/**
 * rec_id: REC-0138
 * intent_id: TI-0138
 * decision: no_observation
 * cited OBS ids: none (no matched_observations for this record)
 *
 * Reconciled behavior under test:
 * The 'SO # (Manual Entry)' field on the NAV Order Entry Log accepts only a valid
 * 10-character 'SO########' value, persists it with the corresponding BP Order #,
 * and rejects (does not persist) values that are too short, missing the 'SO' prefix,
 * contain non-numeric/special characters in positions 3-10, or duplicate an existing
 * SO # already recorded in the portal.
 *
 * This db-level test asserts the durable invariant against the real
 * venture7_nav_so_change_log table declared in
 * app/code/Venture7/NavOrderEntry/etc/db_schema.xml: the schema shape is correct,
 * and every row that made it into the table conforms to the valid pattern with a
 * populated bp_order_number, and no so_number is duplicated.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class NavSoChangeLogValidationTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    /** @var string */
    private $dbName;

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

        $this->dbName = $name;
        $this->table = $prefix . 'venture7_nav_so_change_log';

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testSchemaColumnsExist(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([$this->dbName, $this->table]);
        $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 0);

        if (empty($columns)) {
            $this->markTestSkipped("Table {$this->table} does not exist in this environment.");
            return;
        }

        $expected = ['log_id', 'bp_order_number', 'so_number', 'admin_user', 'changed_at'];
        foreach ($expected as $col) {
            $this->assertContains(
                $col,
                $columns,
                "Expected column '{$col}' to exist on {$this->table} per db_schema.xml declaration."
            );
        }
    }

    public function testPersistedSoNumbersAreValidAndLinkedToBpOrder(): void
    {
        $exists = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $exists->execute([$this->dbName, $this->table]);
        if ((int)$exists->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$this->table} does not exist in this environment.");
            return;
        }

        $stmt = $this->pdo->query(
            "SELECT log_id, bp_order_number, so_number FROM {$this->table} WHERE so_number IS NOT NULL"
        );
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($rows)) {
            $this->markTestSkipped("No persisted SO change log rows found to validate in {$this->table}.");
            return;
        }

        $validPattern = '/^SO\d{8}$/';

        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression(
                $validPattern,
                (string)$row['so_number'],
                "Persisted so_number '{$row['so_number']}' (log_id={$row['log_id']}) must match the valid 'SO########' pattern; "
                . "invalid inputs (too short, missing 'SO' prefix, non-numeric/special chars in positions 3-10) must never be saved."
            );

            $this->assertNotEmpty(
                trim((string)$row['bp_order_number']),
                "Row log_id={$row['log_id']} with so_number='{$row['so_number']}' must have a corresponding bp_order_number "
                . 'updated on save, per the BP Order # update requirement.'
            );
        }
    }

    public function testNoDuplicateSoNumbersPersisted(): void
    {
        $exists = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $exists->execute([$this->dbName, $this->table]);
        if ((int)$exists->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$this->table} does not exist in this environment.");
            return;
        }

        $stmt = $this->pdo->query(
            "SELECT so_number, COUNT(*) AS cnt FROM {$this->table} "
            . 'WHERE so_number IS NOT NULL GROUP BY so_number HAVING COUNT(*) > 1'
        );
        $duplicates = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(
            0,
            $duplicates,
            'Duplicate SO # values must be rejected before persist; found duplicate so_number entries in '
            . $this->table . ': ' . json_encode($duplicates)
        );
    }
}
