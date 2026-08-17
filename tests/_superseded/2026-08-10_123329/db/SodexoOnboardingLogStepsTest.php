<?php
/**
 * rec_id: REC-0092
 * intent_id: TI-0092
 * decision: no_observation
 * cited OBS ids: (none)
 *
 * Asserts that the Sodexo affiliate onboarding flow writes all 5 onboarding
 * steps to venture7_onboarding_log (per Venture7_BusinessAccount db_schema.xml)
 * for the test customer, and that the final step row is linked to a created
 * company_id and location_id.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class SodexoOnboardingLogStepsTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo;

    /** @var string */
    private $tableName;

    /** @var string */
    private $customerEmail;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        $this->customerEmail = $_ENV['TEST_SODEXO_USER_EMAIL'] ?? 'Sodexo25@yopmail.com';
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

    public function testOnboardingLogRecordsAllFiveStepsForSodexoAffiliate(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
            return;
        }

        // Confirm the onboarding log table exists with the expected columns
        // (guards against schema drift before asserting data).
        $schemaStmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $schemaStmt->execute([$this->tableName]);
        $columns = $schemaStmt->fetchAll(\PDO::FETCH_COLUMN, 0);

        if (empty($columns)) {
            $this->markTestSkipped(sprintf('Table %s not found in this environment; cannot verify onboarding log.', $this->tableName));
            return;
        }

        foreach (['customer_email', 'affiliate_type', 'steps', 'company_id', 'location_id'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                sprintf('Expected column %s to exist on %s per Venture7_BusinessAccount db_schema.xml', $expectedColumn, $this->tableName)
            );
        }

        // Pull distinct steps recorded for this Sodexo-affiliate customer.
        $stepsStmt = $this->pdo->prepare(
            "SELECT DISTINCT steps FROM {$this->tableName} "
            . "WHERE customer_email = ? AND UPPER(affiliate_type) = 'SODEXO' "
            . 'ORDER BY steps ASC'
        );
        $stepsStmt->execute([$this->customerEmail]);
        $stepValues = $stepsStmt->fetchAll(\PDO::FETCH_COLUMN, 0);

        if (empty($stepValues)) {
            $this->markTestSkipped(sprintf(
                'No venture7_onboarding_log rows found for %s with affiliate_type=SODEXO in this environment.',
                $this->customerEmail
            ));
            return;
        }

        $stepValues = array_map('intval', $stepValues);

        $this->assertEquals(
            [1, 2, 3, 4, 5],
            $stepValues,
            'Expected onboarding log to record all 5 steps (1 through 5) for the Sodexo affiliate flow.'
        );

        // Verify the final step row links to a created company and location.
        $finalStepStmt = $this->pdo->prepare(
            "SELECT company_id, location_id, nav_id FROM {$this->tableName} "
            . "WHERE customer_email = ? AND UPPER(affiliate_type) = 'SODEXO' "
            . 'ORDER BY steps DESC LIMIT 1'
        );
        $finalStepStmt->execute([$this->customerEmail]);
        $finalRow = $finalStepStmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($finalRow, 'Expected a final-step onboarding log row for the Sodexo affiliate customer.');
        $this->assertNotNull($finalRow['company_id'], 'Expected final onboarding step to be linked to a created company_id.');
        $this->assertNotNull($finalRow['location_id'], 'Expected final onboarding step to be linked to a created location_id.');
    }
}
