<?php
/**
 * rec_id: REC-0005
 * intent_id: TI-0005
 * decision: behavior_regressed
 * Cited observations: OBS-0004, OBS-0010, OBS-0037
 *
 * Asserts that the onboarding workflow's log-write step (venture7_onboarding_log,
 * see app/code/Venture7/BusinessAccount/etc/db_schema.xml) persists BOTH the
 * Parent company (company_id) and its associated Location (location_id) together.
 * Production evidence (OBS-0004: DeleteOrphanedLocation parent id mismatch;
 * OBS-0010/OBS-0037: NoSuchEntityException 'No such entity with addressId' thrown
 * from Venture7/CorporateAccount/Model/LocationManagement.php) shows the Location
 * record can become orphaned from / fail to resolve against its Parent, which would
 * prevent the log row from carrying both ids. This test fails against the buggy
 * system if any recent onboarding_log row has a company_id but a null location_id,
 * or if the latest row for the known test customer is missing either id.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class OnboardingLogParentLocationTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $logTable = 'venture7_onboarding_log';

    protected function setUp(): void
    {
        $requiredEnv = [
            'TEST_DB_HOST',
            'TEST_DB_NAME',
            'TEST_DB_USER',
            'TEST_DB_PASS',
            'TEST_PRIMARY_USER_EMAIL',
        ];
        foreach ($requiredEnv as $var) {
            if (empty($_ENV[$var]) && $_ENV[$var] !== '0') {
                $this->markTestSkipped("Required environment variable {$var} is not set.");
            }
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->logTable = $prefix . 'venture7_onboarding_log';

        try {
            $dsn = sprintf(
                'mysql:host=%s;dbname=%s;charset=utf8mb4',
                $_ENV['TEST_DB_HOST'],
                $_ENV['TEST_DB_NAME']
            );
            $this->pdo = new PDO($dsn, $_ENV['TEST_DB_USER'], $_ENV['TEST_DB_PASS'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Sanity check: the schema-declared columns this behavior depends on
     * (company_id, location_id, customer_email) must exist per
     * app/code/Venture7/BusinessAccount/etc/db_schema.xml.
     */
    public function testOnboardingLogTableHasExpectedColumns(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS ' .
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->logTable]);
        $columns = array_column($stmt->fetchAll(), 'COLUMN_NAME');

        foreach (['company_id', 'location_id', 'customer_email', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on table '{$this->logTable}' per db_schema.xml"
            );
        }
    }

    /**
     * Core regression assertion: the latest onboarding_log row for the known
     * test customer must have BOTH the Parent (company_id) and the Location
     * (location_id) recorded together, not just the company id in isolation.
     */
    public function testLatestOnboardingLogRowHasBothParentAndLocation(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT log_id, company_id, location_id, customer_email, created_at " .
            "FROM {$this->logTable} " .
            "WHERE customer_email = ? " .
            "ORDER BY created_at DESC " .
            "LIMIT 1"
        );
        $stmt->execute([$_ENV['TEST_PRIMARY_USER_EMAIL']]);
        $row = $stmt->fetch();

        if ($row === false) {
            $this->markTestSkipped(
                'No onboarding_log row found for TEST_PRIMARY_USER_EMAIL; ' .
                'run onboarding flow for this test user before executing this test.'
            );
        }

        $this->assertNotNull(
            $row['company_id'],
            'Expected the latest onboarding_log row to have a non-null company_id (Parent record logged).'
        );
        $this->assertNotNull(
            $row['location_id'],
            'Expected the latest onboarding_log row to have a non-null location_id (Location record logged). ' .
            'A null location_id here reproduces the OBS-0010/OBS-0037 NoSuchEntityException / ' .
            'OBS-0004 orphaned-location regression from LocationManagement.php.'
        );
    }

    /**
     * Fleet-wide check: across all recent onboarding_log rows, there must be
     * no row where a Parent (company_id) was logged without its Location
     * (location_id) -- i.e. no orphaned Parent/Location pairing, matching the
     * 'DeleteOrphanedLocation Error: Provided parent id ... is not aligned'
     * failure mode described in OBS-0004.
     */
    public function testNoOrphanedParentRowsWithoutLocationInRecentWindow(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT log_id, company_id, location_id, created_at " .
            "FROM {$this->logTable} " .
            "WHERE company_id IS NOT NULL " .
            "AND location_id IS NULL " .
            "AND created_at >= (NOW() - INTERVAL 30 DAY) " .
            "LIMIT 50"
        );
        $stmt->execute();
        $orphaned = $stmt->fetchAll();

        $this->assertCount(
            0,
            $orphaned,
            'Found onboarding_log row(s) with a company_id but null location_id in the last 30 days: ' .
            json_encode($orphaned) .
            '. This indicates the Parent/Location linkage regression (OBS-0004/OBS-0010/OBS-0037) is still present.'
        );
    }
}
