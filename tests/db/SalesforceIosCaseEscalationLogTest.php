<?php
/**
 * rec_id: REC-0012
 * intent_id: TI-0012
 * decision: agree
 * cited OBS: OBS-0830, OBS-3329, OBS-3855
 *
 * Verifies (at the db level) that the IOS Salesforce case escalation workflow
 * (Medium -> High priority, triggered when order date is 4+ days out and a
 * standard/rush order was submitted) leaves a persisted, successful trace in
 * venture7_bp_sf_contact_log, per Venture7_ContactPortalSalesforce's
 * db_schema.xml (venture7_bp_sf_contact_log: action_type, status, response, created_at, ...).
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceIosCaseEscalationLogTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER not configured; skipping db test.');
            return;
        }

        $this->table = $prefix . 'venture7_bp_sf_contact_log';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable $e) {
            $this->markTestSkipped('Could not connect to test DB: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testContactLogTableHasExpectedSchemaColumns(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection.');
        }

        $dbNameStmt = $this->pdo->query('SELECT DATABASE()');
        $currentDb = $dbNameStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$currentDb, $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            sprintf('Expected table %s (declared in Venture7_ContactPortalSalesforce db_schema.xml) to exist.', $this->table)
        );

        $expectedColumns = [
            'entity_id',
            'customer_id',
            'email',
            'firstname',
            'lastname',
            'parameters',
            'response',
            'api_url',
            'action_type',
            'status',
            'created_at',
        ];

        foreach ($expectedColumns as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                sprintf('Expected column "%s" to exist on %s per db_schema.xml.', $expectedColumn, $this->table)
            );
        }
    }

    public function testIosCaseMediumToHighEscalationIsLoggedSuccessfully(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection.');
        }

        // Assert at least one log row records the case priority escalation to High,
        // consistent with the INFO log evidence (OBS-0830, OBS-3329, OBS-3855):
        // "Updated Salesforce Case [...] priority to High."
        $sql = "SELECT entity_id, action_type, status, response, created_at
                FROM {$this->table}
                WHERE (response LIKE :highPriority OR parameters LIKE :highPriority)
                ORDER BY created_at DESC
                LIMIT 5";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':highPriority' => '%priority to High%']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $rows,
            sprintf(
                'Expected at least one row in %s recording a Salesforce IOS case priority escalation to High (Medium->High), matching OBS-0830/OBS-3329/OBS-3855.',
                $this->table
            )
        );

        foreach ($rows as $row) {
            $this->assertArrayHasKey('status', $row);
            $this->assertNotNull($row['status'], 'Escalation log row must record a status.');
            $this->assertNotEquals(
                '',
                trim((string) $row['status']),
                'Escalation log row status must not be blank, indicating the update was actually processed.'
            );

            $this->assertArrayHasKey('response', $row);
            $this->assertStringContainsStringIgnoringCase(
                'High',
                (string) ($row['response'] ?? ''),
                'Escalation response must reference the new High priority value.'
            );

            $this->assertArrayHasKey('created_at', $row);
            $this->assertNotNull($row['created_at'], 'Escalation log row must have a created_at timestamp.');
        }
    }
}
