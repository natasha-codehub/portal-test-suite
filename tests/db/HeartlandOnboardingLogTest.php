<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0089
 * intent_id: TI-0089
 * decision: no_observation
 * cited OBS: none (matched_observations empty; OBS-0001/OBS-0004/OBS-0010 explicitly excluded as unrelated by reconciliation)
 *
 * Asserts the Heartland affiliate onboarding flow persists a completed
 * (5-step) record in venture7_onboarding_log, declared in
 * app/code/Venture7/BusinessAccount/etc/db_schema.xml, with the correct
 * affiliate_type and linked company_id/location_id.
 */
class HeartlandOnboardingLogTest extends TestCase
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $onboardingLogTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null || !$email) {
            $this->markTestSkipped('Required TEST_DB_* or TEST_PRIMARY_USER_EMAIL env vars are not set.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->onboardingLogTable = $prefix . 'venture7_onboarding_log';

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

    public function testHeartlandOnboardingLogRecordsAllFiveStepsWithLinkedCompanyAndLocation(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $stmt = $this->pdo->prepare(
            "SELECT customer_id, company_id, location_id, affiliate_type, steps
             FROM {$this->onboardingLogTable}
             WHERE customer_email = :email AND affiliate_type = :affiliate
             ORDER BY log_id DESC
             LIMIT 1"
        );
        $stmt->execute([
            ':email' => $email,
            ':affiliate' => 'heartland',
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            sprintf(
                'Expected a Heartland affiliate onboarding_log row for customer_email=%s in table %s, none found.',
                $email,
                $this->onboardingLogTable
            )
        );

        $this->assertSame(
            'heartland',
            $row['affiliate_type'],
            'Onboarding log affiliate_type must be heartland for this signup.'
        );

        $this->assertEquals(
            5,
            (int)$row['steps'],
            'After Submit & Activate, the onboarding log must record all five onboarding steps (steps=5).'
        );

        $this->assertNotNull(
            $row['company_id'],
            'Onboarding log row must be linked to a created BP company_id.'
        );
        $this->assertNotNull(
            $row['location_id'],
            'Onboarding log row must be linked to a created BP location_id.'
        );

        $this->assertGreaterThan(
            0,
            (int)$row['company_id'],
            'company_id linked in onboarding log must be a valid positive identifier.'
        );
        $this->assertGreaterThan(
            0,
            (int)$row['location_id'],
            'location_id linked in onboarding log must be a valid positive identifier.'
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
