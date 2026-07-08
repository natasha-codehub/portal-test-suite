<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0087
 * intent_id: TI-0087
 * decision: no_observation
 * cited OBS ids: none (no candidate observation matched this behavior per REC-0087 reasoning)
 *
 * Grounds assertions in app/code/Venture7/BusinessAccount/etc/db_schema.xml
 * (table venture7_onboarding_log: log_id, customer_id, company_id, location_id,
 * customer_email, affiliate_type, steps, created_at).
 *
 * This test validates the reconciled expectation that after a customer completes
 * the RAIVEN Affiliate onboarding flow (Business Info, CO2 Operations, Service
 * Option, Payment Info, Submit & Activate), the onboarding log table records all
 * five steps and links the created company/location.
 */
class RaivenOnboardingLogStepsTest extends TestCase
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
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        if (empty($_ENV['TEST_PRIMARY_USER_EMAIL'])) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL environment variable is not set.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass
            );
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->dbName = $dbName;
        $this->tableName = $prefix . 'venture7_onboarding_log';
    }

    public function testOnboardingLogTableHasDeclaredSchemaColumns(): void
    {
        $expectedColumns = [
            'log_id',
            'customer_id',
            'company_id',
            'location_id',
            'customer_email',
            'nav_id',
            'affiliate_type',
            'lookup_coke_id',
            'lookup_zipcode',
            'steps',
            'signup_source',
            'postfields',
            'sftoken',
            'created_at',
        ];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS '
            . 'WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
        );
        $stmt->execute([
            ':schema' => $this->dbName,
            ':table' => $this->tableName,
        ]);
        $actualColumns = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        $this->assertNotEmpty(
            $actualColumns,
            sprintf('Table %s was not found in schema %s.', $this->tableName, $this->dbName)
        );

        foreach ($expectedColumns as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $actualColumns,
                sprintf('Expected column "%s" not found on table %s.', $expectedColumn, $this->tableName)
            );
        }
    }

    public function testRaivenOnboardingCompletionLogsAllFiveSteps(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $stmt = $this->pdo->prepare(
            "SELECT log_id, customer_email, affiliate_type, steps, company_id, location_id "
            . "FROM {$this->tableName} "
            . "WHERE customer_email = :email AND affiliate_type = :affiliate "
            . "ORDER BY log_id DESC LIMIT 1"
        );
        $stmt->execute([
            ':email' => $email,
            ':affiliate' => 'raiven',
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            sprintf(
                'Expected an onboarding log row for customer "%s" with affiliate_type="raiven" '
                . 'after completing the RAIVEN Submit & Activate step, but none was found in %s.',
                $email,
                $this->tableName
            )
        );

        $this->assertSame(
            '5',
            (string)$row['steps'],
            'Expected all five RAIVEN onboarding steps (Business Info, CO2 Operations, '
            . 'Service Option, Payment Info, Submit & Activate) to be recorded in the onboarding log.'
        );

        $this->assertNotNull(
            $row['company_id'],
            'Expected the onboarding log row to reference a created BP admin company record.'
        );

        $this->assertNotNull(
            $row['location_id'],
            'Expected the onboarding log row to reference a created BP admin location record.'
        );
    }
}
