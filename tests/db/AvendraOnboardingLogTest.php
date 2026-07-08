<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0094
 * intent_id: TI-0094
 * decision: no_observation
 * cited OBS ids: (none matched)
 *
 * Asserts the reconciled Avendra onboarding behavior at the persistence layer:
 * the venture7_onboarding_log table (Venture7_BusinessAccount db_schema.xml) exists
 * with the expected columns, and that after a completed onboarding flow (Business Info
 * -> CO2 Operations -> Service Options -> Payment -> Review -> Submit & Activate)
 * the customer's log row records affiliate_type = 'avendra', a valid lookup_zipcode,
 * and steps = 5 (all five onboarding steps registered).
 */
class AvendraOnboardingLogTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $tableName;

    /** @var string */
    private $dbName;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$name || !$user || $pass === null || !$email) {
            $this->markTestSkipped('Required TEST_DB_* / TEST_PRIMARY_USER_EMAIL environment variables are not set.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->tableName = $prefix . 'venture7_onboarding_log';
        $this->dbName = $name;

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
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testOnboardingLogTableHasExpectedSchema(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$this->dbName, $this->tableName]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$this->tableName}' (declared in Venture7_BusinessAccount db_schema.xml) to exist."
        );

        $expectedColumns = [
            'log_id',
            'customer_id',
            'company_id',
            'location_id',
            'customer_email',
            'affiliate_type',
            'lookup_zipcode',
            'steps',
            'signup_source',
            'created_at',
        ];

        foreach ($expectedColumns as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on '{$this->tableName}'."
            );
        }
    }

    public function testAvendraOnboardingFlowRegistersAllFiveStepsForCustomer(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $stmt = $this->pdo->prepare(
            "SELECT customer_id, company_id, location_id, affiliate_type, lookup_zipcode, steps "
            . "FROM {$this->tableName} "
            . "WHERE customer_email = ? AND affiliate_type = ? "
            . "ORDER BY log_id DESC LIMIT 1"
        );
        $stmt->execute([$email, 'avendra']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected a row in '{$this->tableName}' for customer_email='{$email}' "
            . "with affiliate_type='avendra' after completing the Avendra onboarding flow."
        );

        $this->assertNotEmpty(
            $row['customer_id'],
            'Expected the onboarding log row to be linked to a created customer_id.'
        );
        $this->assertNotEmpty(
            $row['company_id'],
            'Expected the onboarding log row to be linked to a created company_id (new company status).'
        );
        $this->assertNotEmpty(
            $row['location_id'],
            'Expected the onboarding log row to be linked to a created location_id (inactive location status).'
        );
        $this->assertNotEmpty(
            $row['lookup_zipcode'],
            'Expected a valid ZIP code to have been recorded during Business Info tab submission.'
        );
        $this->assertSame(
            '5',
            (string)$row['steps'],
            'Expected all 5 onboarding steps (Business Info, CO2 Operations, Service Options, Payment, Review/Submit) to be registered after Submit & Activate.'
        );
    }
}
