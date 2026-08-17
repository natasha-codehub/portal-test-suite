<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0004
 * intent_id: TI-0004
 * decision: behavior_regressed
 * Cited observations: OBS-4137
 *
 * Regression under test: Venture7\BusinessAccount\Model\CaseLookup.php throws
 * "Undefined array key \"region_code\"" while assembling case data used to
 * build the onboarding case payload. That payload is persisted into
 * venture7_onboarding_log.postfields (see Venture7/BusinessAccount/etc/db_schema.xml).
 * This test asserts the persisted outbound log row for the onboarding case has
 * a correctly-populated payload (region_code present) and a successful
 * transmission marker (nav_id populated), which will FAIL while the
 * undefined-array-key regression allows region_code to be silently dropped.
 */
class OnboardingCaseOutboundLogTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $table;

    /** @var string */
    private $customerEmail;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->customerEmail = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || !$this->customerEmail) {
            $this->markTestSkipped('Required TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_PRIMARY_USER_EMAIL env vars not set.');
        }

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

        $this->table = $prefix . 'venture7_onboarding_log';
    }

    public function testOnboardingCaseOutboundLogHasCorrectAndCompletePayload(): void
    {
        // Confirm the outbound log table exists per db_schema.xml declaration.
        $tableCheckStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $tableCheckStmt->execute([$this->table]);
        $tableExists = (int)$tableCheckStmt->fetchColumn();
        $this->assertSame(
            1,
            $tableExists,
            sprintf('Expected table "%s" to exist per Venture7_BusinessAccount db_schema.xml.', $this->table)
        );

        // Locate the most recent onboarding case log row for the test user.
        $stmt = $this->pdo->prepare(
            "SELECT log_id, customer_id, company_id, nav_id, affiliate_type, steps, postfields, created_at
             FROM {$this->table}
             WHERE customer_email = :email
             ORDER BY created_at DESC
             LIMIT 1"
        );
        $stmt->execute(['email' => $this->customerEmail]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $this->markTestSkipped(
                sprintf('No onboarding log row found for %s; complete an onboarding submission first.', $this->customerEmail)
            );
        }

        // Successful transmission marker: NAV/Salesforce identifier must be present.
        $this->assertArrayHasKey('nav_id', $row);
        $this->assertNotNull($row['nav_id'], 'Outbound log entry should indicate a successful transmission with a non-null nav_id/case identifier.');
        $this->assertNotSame('', trim((string)$row['nav_id']), 'nav_id must not be empty for a successfully transmitted case.');

        // Company/customer linkage must be populated (correct case details).
        $this->assertNotNull($row['customer_id'], 'Onboarding log entry must reference a customer_id.');
        $this->assertNotNull($row['company_id'], 'Onboarding log entry must reference a company_id.');

        // The regression under test: CaseLookup.php can omit region_code while
        // assembling case data, producing an incomplete postfields payload.
        $this->assertNotNull($row['postfields'], 'postfields payload must be present.');
        $this->assertNotSame('', trim((string)$row['postfields']), 'postfields payload must not be empty.');

        $payload = json_decode((string)$row['postfields'], true);
        $this->assertIsArray(
            $payload,
            'postfields must decode to a valid JSON array/object representing the case payload.'
        );

        $this->assertArrayHasKey(
            'region_code',
            $payload,
            'Case payload must contain a resolved "region_code" key; CaseLookup.php must not silently omit it (undefined array key regression).'
        );
        $this->assertNotSame(
            '',
            trim((string)($payload['region_code'] ?? '')),
            'region_code in the case payload must be a non-empty resolved value, not missing/blank.'
        );

        // Steps should reflect a completed onboarding flow (non-null, numeric).
        $this->assertNotNull($row['steps'], 'Onboarding log entry must record the completed step count.');
        $this->assertTrue(
            is_numeric($row['steps']),
            'steps column must contain a numeric completed-step value.'
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
