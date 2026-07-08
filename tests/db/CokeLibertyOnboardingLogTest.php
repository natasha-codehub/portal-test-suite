<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0097
 * intent_id: TI-0097
 * decision: no_observation
 * cited OBS: none (no matched_observations; reasoning notes OBS-0001 is unrelated to onboarding creation flow)
 *
 * Grounded in app/code/Venture7/BusinessAccount/etc/db_schema.xml (venture7_onboarding_log table).
 *
 * Verifies the reconciled expected behavior for the Coke Liberty affiliate onboarding flow:
 * "all 5 onboarding steps appear in onboarding logs" for a customer who signed up through
 * the Coke Liberty affiliate path.
 */
class CokeLibertyOnboardingLogTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo;

    /** @var string */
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

    /**
     * Asserts the schema declared in Venture7/BusinessAccount/etc/db_schema.xml is present
     * exactly as the module defines it: customer_email, affiliate_type, steps columns exist.
     */
    public function testOnboardingLogTableHasExpectedSchema(): void
    {
        $dbName = $_ENV['TEST_DB_NAME'];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->tableName]);
        $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Expected table `{$this->tableName}` to exist per Venture7_BusinessAccount db_schema.xml, but it was not found."
        );

        foreach (['customer_email', 'affiliate_type', 'steps', 'nav_id', 'company_id', 'location_id', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column `{$expectedColumn}` to exist on `{$this->tableName}` per db_schema.xml."
            );
        }
    }

    /**
     * Asserts that after onboarding via the Coke Liberty affiliate path, the onboarding log
     * records the affiliate type and that all 5 onboarding steps were completed (steps = 5).
     */
    public function testCokeLibertyOnboardingLogHasAllFiveStepsCompleted(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $sql = "SELECT customer_email, affiliate_type, steps "
            . "FROM {$this->tableName} "
            . "WHERE customer_email = :email "
            . "ORDER BY created_at DESC, log_id DESC "
            . "LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            $this->markTestSkipped(
                "No venture7_onboarding_log row found for {$email}. "
                . "Run the Coke Liberty affiliate sign-up flow for this test account before executing this test."
            );
        }

        $this->assertNotNull($row['affiliate_type'], 'Expected affiliate_type to be recorded for the onboarding log entry.');
        $this->assertStringContainsStringIgnoringCase(
            'liberty',
            (string)$row['affiliate_type'],
            'Expected the onboarding log affiliate_type to reflect the Coke Liberty affiliate path.'
        );

        $this->assertEquals(
            5,
            (int)$row['steps'],
            'Expected all 5 onboarding steps to be recorded as completed in venture7_onboarding_log.steps for the Coke Liberty flow.'
        );
    }
}
