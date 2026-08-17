<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0004
 * intent_id: TI-0004
 * decision: no_observation
 * cited OBS ids: (none - no matched observations)
 *
 * Verifies that the Outbound log entry for an onboarding case is persisted in
 * venture7_onboarding_log with correct case details (company/user data, payload)
 * and an indicator of successful transmission to the downstream system
 * (Salesforce or NAV), grounded in Venture7_BusinessAccount/etc/db_schema.xml.
 */
class OnboardingOutboundLogTest extends TestCase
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

    public function testOutboundLogEntryExistsWithCorrectCaseDetailsAndSuccessfulTransmission(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $sql = "SELECT log_id, customer_id, company_id, location_id, customer_email, "
            . "nav_id, affiliate_type, postfields, sftoken, created_at "
            . "FROM {$this->tableName} "
            . "WHERE customer_email = :email "
            . "ORDER BY created_at DESC "
            . "LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':email', $email, \PDO::PARAM_STR);
        $stmt->execute();

        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected an outbound onboarding log entry (venture7_onboarding_log) for customer_email={$email}, but none was found."
        );

        // Case details: company/user data present
        $this->assertNotEmpty(
            $row['customer_id'],
            'Outbound log entry is missing an associated customer_id (user data).'
        );
        $this->assertNotEmpty(
            $row['company_id'],
            'Outbound log entry is missing an associated company_id (company data).'
        );

        // Payload present
        $this->assertNotEmpty(
            $row['postfields'],
            'Outbound log entry is missing the payload (postfields) that was transmitted downstream.'
        );

        // Successful transmission indicator: either a NAV identifier or a Salesforce
        // token/case identifier (sftoken) must be populated - an empty value on both
        // would indicate the transmission to Salesforce/NAV did not complete successfully.
        $navId = $row['nav_id'] ?? '';
        $sfToken = $row['sftoken'] ?? '';

        $this->assertTrue(
            (is_string($navId) && trim($navId) !== '') || (is_string($sfToken) && trim($sfToken) !== ''),
            'Outbound log entry has no nav_id or sftoken populated, indicating the transmission '
            . 'to the downstream system (Salesforce or NAV) was not successful.'
        );

        // created_at must be a well-formed datetime string (format check, not a volatile value assertion)
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string)$row['created_at'],
            'Outbound log entry created_at is not a well-formed datetime.'
        );
    }
}
