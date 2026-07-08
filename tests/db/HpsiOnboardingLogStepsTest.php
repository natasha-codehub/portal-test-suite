<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0088
 * intent_id: TI-0088
 * decision: no_observation
 * cited OBS ids: (none - matched_observations empty)
 *
 * Verifies the reconciled expected behavior for TI-0088 (HPSI Affiliate onboarding):
 * after a customer completes the 5-tab onboarding wizard and clicks Submit & Activate,
 * Venture7_BusinessAccount's venture7_onboarding_log table (declared in
 * app/code/Venture7/BusinessAccount/etc/db_schema.xml) must contain a row for that
 * customer with affiliate_type = 'HPSI' and steps = 5, and with company_id/location_id
 * populated (reflecting the BP company/location created during onboarding).
 *
 * No source for the BP admin report UI, HPSI Price Profile, or delivery-fee logic was
 * provided, so this test asserts only the concretely-grounded, persisted onboarding-log
 * artefact rather than fabricating internals for those subsystems.
 */
class HpsiOnboardingLogStepsTest extends TestCase
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $tablePrefix;

    /** @var string */
    private $customerEmail;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->customerEmail = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || $this->customerEmail === null) {
            $this->markTestSkipped('Required TEST_DB_* / TEST_PRIMARY_USER_EMAIL env vars are not set.');
            return;
        }

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass ?? '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    public function testOnboardingLogTableExistsWithExpectedShape(): void
    {
        $tableName = $this->tablePrefix . 'venture7_onboarding_log';

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$this->pdo->query('SELECT DATABASE()')->fetchColumn(), $tableName]);
        $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$tableName}' (declared in Venture7_BusinessAccount db_schema.xml) to exist."
        );

        foreach (['log_id', 'customer_id', 'company_id', 'location_id', 'customer_email', 'affiliate_type', 'steps', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on '{$tableName}'."
            );
        }
    }

    public function testHpsiOnboardingRecordsAllFiveStepsWithCompanyAndLocation(): void
    {
        $tableName = $this->tablePrefix . 'venture7_onboarding_log';

        $stmt = $this->pdo->prepare(
            "SELECT customer_email, affiliate_type, steps, company_id, location_id, nav_id
             FROM {$tableName}
             WHERE customer_email = :email AND affiliate_type = :affiliate
             ORDER BY log_id DESC
             LIMIT 1"
        );
        $stmt->execute([
            ':email' => $this->customerEmail,
            ':affiliate' => 'HPSI',
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a venture7_onboarding_log row for customer '{$this->customerEmail}' with affiliate_type='HPSI'. " .
            "None found - the HPSI onboarding flow did not persist an onboarding log entry as expected."
        );

        $this->assertSame(
            5,
            (int)$row['steps'],
            'Expected all 5 onboarding steps (Business Info, CO2 Operations, Service Option, Payment Info, Review/Submit) to be recorded after Submit & Activate.'
        );

        $this->assertNotNull(
            $row['company_id'],
            'Expected company_id to be populated on the onboarding log row (BP company created during onboarding).'
        );

        $this->assertNotNull(
            $row['location_id'],
            'Expected location_id to be populated on the onboarding log row (BP location created during onboarding).'
        );

        $this->assertSame(
            'HPSI',
            $row['affiliate_type'],
            'Expected affiliate_type to be HPSI for a customer onboarded via the HPSI Affiliate flow.'
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
