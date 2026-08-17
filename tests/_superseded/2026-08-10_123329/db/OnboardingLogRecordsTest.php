<?php
/**
 * rec_id: REC-0005
 * intent_id: TI-0005
 * decision: no_observation
 * cited OBS: none (matched_observations empty)
 *
 * Verifies the reconciled expected behavior: "Both the Parent company record
 * and its associated Location record are present in the respective logs
 * ... immediately after onboarding completes, confirming that downstream
 * record creation was triggered and persisted correctly."
 *
 * Grounded in app/code/Venture7/BusinessAccount/etc/db_schema.xml which
 * declares the venture7_onboarding_log table with customer_id, company_id,
 * location_id, nav_id, and sftoken columns used to record onboarding /
 * downstream sync completion.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class OnboardingLogRecordsTest extends TestCase
{
    /**
     * @var \PDO|null
     */
    private $pdo;

    /**
     * @var string
     */
    private $tableName;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null || !$email) {
            $this->markTestSkipped('Required TEST_DB_* / TEST_PRIMARY_USER_EMAIL env vars are not set.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->tableName = $prefix . 'venture7_onboarding_log';

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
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

    public function testOnboardingLogTableExistsWithExpectedColumns(): void
    {
        $schema = $_ENV['TEST_DB_NAME'];
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$schema, $this->tableName]);
        $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$this->tableName}' to exist per Venture7_BusinessAccount db_schema.xml declaration."
        );

        foreach (['customer_id', 'company_id', 'location_id', 'customer_email', 'nav_id', 'sftoken', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on table '{$this->tableName}'."
            );
        }
    }

    public function testNewestOnboardingLogRowHasParentAndLocationPersisted(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $stmt = $this->pdo->prepare(
            "SELECT customer_id, company_id, location_id, nav_id, sftoken " .
            "FROM {$this->tableName} " .
            "WHERE customer_email = :email " .
            "ORDER BY created_at DESC, log_id DESC " .
            "LIMIT 1"
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            $this->markTestSkipped(
                "No onboarding_log row found for {$email}. A completed onboarding run for this test user is required as a precondition."
            );
        }

        $this->assertNotNull(
            $row['company_id'],
            'Expected the onboarding log row to have a non-null company_id, confirming the Parent company record was persisted/logged.'
        );
        $this->assertNotSame(
            '',
            (string)$row['company_id'],
            'Expected company_id to be a non-empty value.'
        );

        $this->assertNotNull(
            $row['location_id'],
            'Expected the onboarding log row to have a non-null location_id, confirming the associated Location record was persisted/logged.'
        );
        $this->assertNotSame(
            '',
            (string)$row['location_id'],
            'Expected location_id to be a non-empty value.'
        );

        $downstreamSyncPresent = (!empty($row['nav_id'])) || (!empty($row['sftoken']));
        $this->assertTrue(
            $downstreamSyncPresent,
            'Expected at least one downstream sync identifier (nav_id or sftoken) to be recorded, confirming the log-write step to the downstream system (NAV/Salesforce) completed for this onboarding event.'
        );
    }
}
