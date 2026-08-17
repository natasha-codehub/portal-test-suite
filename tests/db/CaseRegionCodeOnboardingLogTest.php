<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0098
 * intent_id: TI-0098
 * decision: behavior_regressed
 * Cited observations: OBS-4137
 *
 * OBS-4137: Venture7\BusinessAccount\Model\CaseLookup.php emits
 * 'Undefined array key "region_code"' warnings (4x, most recent 2026-08-05)
 * during Case lookup/creation for the Compass onboarding path. This risks
 * the state-based Compass price profile not resolving correctly for the
 * Case created after the CO2 Operations tab.
 *
 * This test asserts, against the real venture7_onboarding_log table
 * (declared in Venture7_BusinessAccount/etc/db_schema.xml), that recent
 * Compass-affiliate onboarding records which have advanced past the CO2
 * Operations step (steps >= 2) carry a non-empty 'region_code' inside
 * their JSON postfields payload -- the data needed for correct state-based
 * Compass price-profile assignment. If CaseLookup.php's undefined-key bug
 * is present in production, this data will be missing/empty and the test
 * will fail, catching the regression.
 */
class CaseRegionCodeOnboardingLogTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $onboardingLogTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
            return;
        }

        $this->onboardingLogTable = $prefix . 'venture7_onboarding_log';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testOnboardingLogTableExists(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables '
            . 'WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->onboardingLogTable]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'Failed to query information_schema.tables.');
        $this->assertSame(
            '1',
            (string) $row['cnt'],
            sprintf('Expected table %s (declared in Venture7_BusinessAccount db_schema.xml) to exist.', $this->onboardingLogTable)
        );
    }

    public function testCompassOnboardingLogsHaveNonEmptyRegionCodeAfterCo2OperationsStep(): void
    {
        $sql = "SELECT log_id, affiliate_type, steps, postfields, created_at "
            . "FROM {$this->onboardingLogTable} "
            . "WHERE affiliate_type LIKE :affiliate "
            . "AND steps >= 2 "
            . "ORDER BY created_at DESC "
            . "LIMIT 10";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':affiliate' => '%compass%']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            $this->markTestSkipped(
                'No Compass onboarding log rows past the CO2 Operations step (steps >= 2) '
                . 'found in ' . $this->onboardingLogTable . ' to validate region_code against.'
            );
            return;
        }

        $missingRegionCodeLogIds = [];

        foreach ($rows as $row) {
            $decoded = json_decode((string) $row['postfields'], true);

            $hasValidRegionCode = is_array($decoded)
                && array_key_exists('region_code', $decoded)
                && $decoded['region_code'] !== null
                && $decoded['region_code'] !== '';

            if (!$hasValidRegionCode) {
                $missingRegionCodeLogIds[] = $row['log_id'];
            }
        }

        $this->assertEmpty(
            $missingRegionCodeLogIds,
            sprintf(
                'Expected all Compass onboarding log rows past the CO2 Operations step to carry a '
                . 'non-empty region_code (needed for state-based Compass price profile resolution per '
                . 'CaseLookup.php), but log_id(s) [%s] are missing it -- reproducing the OBS-4137 '
                . 'undefined array key "region_code" regression.',
                implode(', ', $missingRegionCodeLogIds)
            )
        );
    }
}
