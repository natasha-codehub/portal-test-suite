<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0096
 * intent_id: TI-0096
 * decision: behavior_regressed
 * Cited observations: OBS-0001 (CustomerRegistry NoSuchEntityException, 47x, onboarding area),
 *                      OBS-0010 (Venture7\CorporateAccount\Model\LocationManagement.php NoSuchEntityException on empty addressId)
 *
 * This test validates persisted onboarding state for the 'Not Affiliated' sign-up flow.
 * It assumes the onboarding flow for TEST_PRIMARY_USER_EMAIL has already been executed
 * (per the intent's smoke-test precondition of a fresh onboarding). It asserts the
 * downstream persisted rows required by the reconciled expected behavior:
 *   - all 5 onboarding steps recorded in venture7_onboarding_log
 *   - the log entry carries a non-null location_id (BP Location created & linked)
 *   - affiliate_type recorded as 'Not Affiliated'
 *   - the customer row itself exists (post-registration lookup did not fail silently)
 *
 * If either cited bug regresses in production, the steps count will be < 5 and/or
 * location_id will be NULL, causing this test to fail.
 */
class OnboardingNotAffiliatedPersistenceTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $prefix;

    /** @var string */
    private $email;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || !$this->email) {
            $this->markTestSkipped('Required TEST_DB_* or TEST_PRIMARY_USER_EMAIL env vars are not set.');
            return;
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass ?? '',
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

    public function testCustomerEntityExistsForOnboardedEmail(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection not available.');
        }

        $table = $this->prefix . 'customer_entity';
        $stmt = $this->pdo->prepare("SELECT entity_id FROM {$table} WHERE email = :email LIMIT 1");
        $stmt->execute(['email' => $this->email]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $customer,
            sprintf(
                'Expected a persisted customer_entity row for %s. A missing row here would ' .
                'indicate the CustomerRegistry NoSuchEntityException (OBS-0001) blocked registration.',
                $this->email
            )
        );
    }

    public function testAllFiveOnboardingStepsAreRecordedInOnboardingLog(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection not available.');
        }

        $table = $this->prefix . 'venture7_onboarding_log';
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT steps FROM {$table} WHERE customer_email = :email"
        );
        $stmt->execute(['email' => $this->email]);
        $stepRows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $stepRows,
            "Expected onboarding log rows in {$table} for {$this->email}; found none. " .
            "This suggests the onboarding flow never persisted any step, consistent with a " .
            "NoSuchEntityException (OBS-0001) blocking the downstream logging chain."
        );

        $distinctStepCount = count(array_unique(array_map('intval', $stepRows)));

        $this->assertGreaterThanOrEqual(
            5,
            $distinctStepCount,
            sprintf(
                'Expected all 5 onboarding steps to be recorded in %s for %s, found only %d distinct step values.',
                $table,
                $this->email,
                $distinctStepCount
            )
        );
    }

    public function testLatestOnboardingLogEntryHasLocationLinkedAndCorrectAffiliateType(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection not available.');
        }

        $table = $this->prefix . 'venture7_onboarding_log';
        $stmt = $this->pdo->prepare(
            "SELECT location_id, affiliate_type FROM {$table} " .
            "WHERE customer_email = :email ORDER BY created_at DESC, log_id DESC LIMIT 1"
        );
        $stmt->execute(['email' => $this->email]);
        $latest = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $latest,
            "Expected at least one onboarding log row for {$this->email} to inspect location linkage."
        );

        $this->assertNotNull(
            $latest['location_id'],
            'Expected the onboarding log to carry a non-null location_id, proving the BP Location ' .
            'record was created and linked (LocationManagement::save). A NULL value here is ' .
            'consistent with OBS-0010, where LocationManagement.php threw NoSuchEntityException ' .
            "for an empty addressId, meaning no location was ever created and linked as Primary."
        );

        $this->assertGreaterThan(
            0,
            (int) $latest['location_id'],
            'Expected location_id to be a valid positive identifier referencing the created BP Location record.'
        );

        $this->assertSame(
            'Not Affiliated',
            $latest['affiliate_type'],
            "Expected affiliate_type recorded on the onboarding log to be 'Not Affiliated' per the tested sign-up path."
        );
    }
}
