<?php
/**
 * rec_id: REC-0093
 * intent_id: TI-0093
 * decision: no_observation
 * cited OBS: none
 *
 * Verifies (via Venture7_BusinessAccount::venture7_onboarding_log, declared in
 * app/code/Venture7/BusinessAccount/etc/db_schema.xml) that a SODEXO Affiliate
 * onboarding run for the test customer:
 *   - registers an onboarding log row with affiliate_type = 'SODEXO'
 *   - has lookup_zipcode / lookup_coke_id populated (Unit Number + ZIP data fetch happened)
 *   - has steps = 5 (all 5 onboarding steps registered)
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class OnboardingSodexoLogTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo;

    /** @var string */
    private $tableName;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $db   = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$db || !$user || $pass === null || !$email) {
            $this->markTestSkipped('Required TEST_DB_* / TEST_PRIMARY_USER_EMAIL env vars are not set.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->tableName = $prefix . 'venture7_onboarding_log';

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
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

    public function testSodexoOnboardingLogRegistersLookupAndAllFiveSteps(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $sql = "SELECT customer_id, company_id, location_id, customer_email, nav_id,
                       affiliate_type, lookup_coke_id, lookup_zipcode, steps, signup_source
                FROM {$this->tableName}
                WHERE customer_email = :email
                  AND affiliate_type = 'SODEXO'
                ORDER BY created_at DESC
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a venture7_onboarding_log row with affiliate_type='SODEXO' for customer_email={$email}, none found."
        );

        $this->assertSame('SODEXO', $row['affiliate_type'], 'Onboarding log affiliate_type must be SODEXO.');

        $this->assertNotEmpty(
            $row['lookup_zipcode'],
            'lookup_zipcode must be populated, proving the ZIP code was captured for the account data fetch.'
        );

        $this->assertNotEmpty(
            $row['lookup_coke_id'],
            'lookup_coke_id (Unit Number lookup key) must be populated, proving account data lookup/prefill occurred.'
        );

        $this->assertNotNull($row['steps'], 'steps column must be populated on the onboarding log row.');
        $this->assertEquals(
            5,
            (int)$row['steps'],
            'Onboarding log must register all 5 onboarding steps as completed (steps = 5).'
        );

        $this->assertNotEmpty(
            $row['customer_id'],
            'Onboarding log row must be linked to a created customer_id.'
        );
    }
}
