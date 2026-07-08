<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0091
 * intent_id: TI-0091
 * decision: no_observation
 * cited OBS ids: (none - matched_observations is empty)
 *
 * Verifies the reconciled Entegra onboarding behavior point (9): on Submit &
 * Activate, the onboarding log (venture7_onboarding_log, declared in
 * app/code/Venture7/BusinessAccount/etc/db_schema.xml) registers all 5 steps
 * for the affiliate_type = 'entegra' customer, with company_id and
 * location_id populated (i.e. the location/company were created).
 */
class EntegraOnboardingLogStepsTest extends TestCase
{
    /**
     * @var \PDO|null
     */
    private $pdo;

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
                $pass
            );
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testEntegraOnboardingLogRegistersFiveSteps(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $sql = "SELECT customer_id, company_id, location_id, affiliate_type, steps
                FROM {$this->tableName}
                WHERE customer_email = :email AND affiliate_type = :affiliate_type
                ORDER BY log_id DESC
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':email' => $email,
            ':affiliate_type' => 'entegra',
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            $this->markTestSkipped(
                "No venture7_onboarding_log row found for email '{$email}' with affiliate_type 'entegra'. " .
                "Run the Entegra onboarding flow for this test account before executing this test."
            );
        }

        $this->assertNotNull($row['company_id'], 'Expected company_id to be populated on the onboarding log row.');
        $this->assertNotNull($row['location_id'], 'Expected location_id to be populated on the onboarding log row.');
        $this->assertSame(
            'entegra',
            $row['affiliate_type'],
            'Expected affiliate_type to be entegra for this onboarding log entry.'
        );
        $this->assertEquals(
            5,
            (int) $row['steps'],
            'Expected the onboarding log to register all 5 activation steps for the Entegra flow.'
        );
    }
}
