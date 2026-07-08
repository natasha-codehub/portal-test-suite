<?php
/**
 * rec_id: REC-0010
 * intent_id: TI-0010
 * decision: agree
 * cited OBS: OBS-1221, OBS-3340
 *
 * Verifies that Salesforce case priority updates to "Emergency" (triggered when the IOS case
 * is Emergency and a rush delivery order is submitted) are persisted in the
 * venture7_bp_sf_contact_log table, matching the production INFO log evidence
 * ("Updated Salesforce Case [...] priority to Emergency.").
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceCasePriorityEmergencyLogTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $logTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user) {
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

        $this->logTable = $prefix . 'venture7_bp_sf_contact_log';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testLogTableHasExpectedColumns(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
        );
        $stmt->execute(['table' => $this->logTable]);
        $columns = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'COLUMN_NAME');

        if (empty($columns)) {
            $this->markTestSkipped("Table {$this->logTable} not found in this environment; cannot verify schema.");
        }

        foreach (['entity_id', 'response', 'parameters', 'action_type', 'status', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on {$this->logTable} per db_schema.xml declaration."
            );
        }
    }

    public function testEmergencyCasePriorityUpdateIsPersistedInLog(): void
    {
        // Confirm table exists before querying rows (skip gracefully if not provisioned in this env)
        $tableCheck = $this->pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table'
        );
        $tableCheck->execute(['table' => $this->logTable]);
        if ((int) $tableCheck->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$this->logTable} does not exist in this environment.");
        }

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, action_type, status, response, created_at "
            . "FROM {$this->logTable} "
            . "WHERE response LIKE :pattern "
            . "ORDER BY created_at DESC "
            . "LIMIT 5"
        );
        $stmt->execute(['pattern' => '%priority to Emergency%']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $rows,
            "Expected at least one row in {$this->logTable} recording a Salesforce case priority "
            . "update to 'Emergency' (consistent with OBS-1221/OBS-3340 production log evidence for "
            . "the IOS/inactive-order dual-case Emergency priority sync described in REC-0010)."
        );

        foreach ($rows as $row) {
            $this->assertStringContainsStringIgnoringCase(
                'emergency',
                (string) $row['response'],
                'Logged response should confirm the case priority was set to Emergency.'
            );
            $this->assertNotEmpty(
                $row['action_type'],
                'Logged row should carry a non-empty action_type describing the Salesforce operation.'
            );
            $this->assertNotEmpty(
                $row['created_at'],
                'Logged row should have a created_at timestamp.'
            );
        }
    }
}
