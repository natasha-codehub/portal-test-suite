<?php
/**
 * rec_id: REC-0032
 * intent_id: TI-0032
 * decision: no_observation
 * cited OBS: none (no relevant observations in candidate set; only unrelated SF Case priority INFO logs OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855)
 *
 * Verifies that inbound Salesforce-to-portal account creation sync events are
 * correctly persisted in venture7_bp_sf_contact_log with a successful status
 * and no missing required fields, per the reconciled expected behavior.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class SfAccountCreationInboundLogTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $this->table = $prefix . 'venture7_bp_sf_contact_log';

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
     * Assert the inbound contact log table exists with the columns declared
     * in Venture7\ContactPortalSalesforce\etc\db_schema.xml.
     */
    public function testInboundLogTableHasExpectedSchema(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($columns)) {
            $this->markTestSkipped(sprintf('Table %s does not exist in this environment.', $this->table));
        }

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
                sprintf('Expected column "%s" to exist on %s', $expectedColumn, $this->table)
            );
        }
    }

    /**
     * Assert the most recent account-creation inbound log entry accurately
     * reflects a successfully synced Salesforce account payload: required
     * fields present, response captured, and status not indicating an error.
     */
    public function testMostRecentAccountCreationLogIsSuccessfulAndComplete(): void
    {
        $checkTable = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $checkTable->execute([$_ENV['TEST_DB_NAME'], $this->table]);
        if ((int) $checkTable->fetchColumn() === 0) {
            $this->markTestSkipped(sprintf('Table %s does not exist in this environment.', $this->table));
        }

        $sql = sprintf(
            'SELECT customer_id, email, firstname, lastname, parameters, response, api_url, action_type, status, created_at '
            . 'FROM %s '
            . "WHERE action_type IS NOT NULL AND (action_type LIKE '%%create%%' OR action_type LIKE '%%account%%') "
            . 'ORDER BY created_at DESC LIMIT 1',
            $this->table
        );

        $stmt = $this->pdo->query($sql);
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        if (!$row) {
            $this->markTestSkipped(
                'No account-creation inbound log entries found in the observation window; ' .
                'no data available to assert against (decision = no_observation).'
            );
        }

        // Required fields must be populated - no missing fields.
        $this->assertNotEmpty($row['email'], 'Log entry is missing the account email field.');
        $this->assertNotEmpty($row['firstname'], 'Log entry is missing the account firstname field.');
        $this->assertNotEmpty($row['lastname'], 'Log entry is missing the account lastname field.');
        $this->assertNotEmpty($row['parameters'], 'Log entry is missing the inbound request parameters payload.');
        $this->assertNotEmpty($row['response'], 'Log entry is missing the Salesforce response payload.');
        $this->assertNotEmpty($row['api_url'], 'Log entry is missing the route/api_url used for the sync call.');

        // Status must reflect success, not an error/failure state.
        $status = strtolower((string) $row['status']);
        $this->assertNotSame('', $status, 'Log entry status field is empty.');
        $this->assertStringNotContainsStringIgnoringCase(
            'error',
            $status,
            'Inbound account creation log entry status indicates an error.'
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'fail',
            $status,
            'Inbound account creation log entry status indicates a failure.'
        );

        // Response payload should not itself carry an obvious error indicator.
        $response = strtolower((string) $row['response']);
        $this->assertStringNotContainsStringIgnoringCase(
            '"error"',
            $response,
            'Salesforce response payload contains an error key.'
        );
    }
}
