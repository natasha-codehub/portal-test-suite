<?php
/**
 * rec_id: REC-0327
 * intent_id: TI-0327
 * decision: no_observation
 * cited OBS: none (OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 concern unrelated case-priority updates and were excluded)
 *
 * Grounded in: Venture7_ContactPortalSalesforce db_schema.xml (venture7_bp_sf_contact_log table),
 * Venture7_ContactPortalSalesforce/Controller/Adminhtml/Log/Index.php,
 * Venture7_Salesforce/etc/adminhtml/system.xml.
 *
 * No direct observation ties an onboarding-submission bug to this behavior, so this test asserts
 * the reconciled expected behavior against the real, grounded log table rather than a fabricated
 * onboarding controller/route: a successfully transmitted onboarding submission must produce a
 * log row whose stored response references the 'Bottler Setups' owner queue and 'Portal flow' tag.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class OnboardingSalesforceLogTest extends TestCase
{
    /** @var PDO|null */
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
            $this->markTestSkipped('Required TEST_DB_* or TEST_PRIMARY_USER_EMAIL env vars are not set.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->tableName = $prefix . 'venture7_bp_sf_contact_log';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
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

    /**
     * Assert the schema itself matches what Venture7_ContactPortalSalesforce/etc/db_schema.xml declares.
     */
    public function testContactLogTableHasExpectedColumns(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->tableName]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($columns)) {
            $this->markTestSkipped(sprintf('Table %s does not exist in this environment.', $this->tableName));
        }

        $expected = [
            'entity_id', 'customer_id', 'email', 'firstname', 'lastname',
            'parameters', 'response', 'api_url', 'action_type', 'status', 'created_at',
        ];

        foreach ($expected as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                sprintf('Expected column "%s" to exist on %s per db_schema.xml.', $expectedColumn, $this->tableName)
            );
        }
    }

    /**
     * Assert the onboarding submission for the test user was transmitted successfully and
     * the Salesforce response reflects the 'Bottler Setups' owner queue and 'Portal flow' tag.
     */
    public function testOnboardingSubmissionLoggedWithBottlerSetupsQueueAndPortalFlowTag(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $sql = sprintf(
            'SELECT status, parameters, response FROM `%s` WHERE email = :email ORDER BY created_at DESC LIMIT 1',
            $this->tableName
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            $this->markTestSkipped(sprintf(
                'No BP-to-SF contact log row found for %s; onboarding submission has not been recorded in this environment.',
                $email
            ));
        }

        $this->assertSame(
            'success',
            strtolower((string)$row['status']),
            'Expected the most recent onboarding submission log row to have status=success.'
        );

        $response = (string)$row['response'];

        $this->assertNotEmpty(
            $response,
            'Expected the Salesforce response payload to be recorded on the log row.'
        );

        $this->assertStringContainsStringIgnoringCase(
            'Bottler Setups',
            $response,
            "Expected the Salesforce response to reflect assignment to the 'Bottler Setups' owner queue."
        );

        $this->assertStringContainsStringIgnoringCase(
            'Portal flow',
            $response,
            "Expected the Salesforce response to reflect the 'Portal flow' portal flow designation."
        );

        $parameters = (string)$row['parameters'];
        $this->assertNotEmpty(
            $parameters,
            'Expected the onboarding fields (company details, contact info, account type) to be recorded as transmitted parameters.'
        );
    }
}
