<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0331
 * intent_id: TI-0331
 * decision: behavior_regressed
 * Cited observations: OBS-4137 (CaseLookup.php undefined array key "region_code"),
 *                      OBS-0010 / OBS-0037 (LocationManagement.php NoSuchEntityException: No such entity with addressId=)
 *
 * These logs indicate the delivery-address-change -> Salesforce case creation pipeline
 * can silently corrupt/omit region_code and address data instead of failing validation
 * cleanly. This test asserts the persisted venture7_location_request table (which stores
 * case_sfid alongside the denormalized address/region fields per
 * Venture7/AccountService/etc/db_schema.xml) never contains a row where a Salesforce
 * case was created (case_sfid populated) but the region or address data required to
 * build that case (region, region_id, address_1, city, postcode) is missing.
 */
class LocationRequestRegionCaseDataIntegrityTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_* environment variables are not fully configured.');
            return;
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->table = $prefix . 'venture7_location_request';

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

    public function testLocationRequestTableHasRegionAndCaseColumns(): void
    {
        $dbNameStmt = $this->pdo->query('SELECT DATABASE()');
        $dbName = $dbNameStmt->fetchColumn();

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE table_schema = :schema AND table_name = :table ' .
            'AND COLUMN_NAME IN (\'region\', \'region_id\', \'address_1\', \'city\', \'postcode\', \'case_sfid\')'
        );
        $stmt->execute(['schema' => $dbName, 'table' => $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (['region', 'region_id', 'address_1', 'city', 'postcode', 'case_sfid'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on {$this->table} per Venture7_AccountService db_schema.xml"
            );
        }
    }

    public function testNoLocationRequestHasSalesforceCaseWithMissingRegionOrAddressData(): void
    {
        // Guards against OBS-4137 (undefined array key "region_code") and
        // OBS-0010/OBS-0037 (NoSuchEntityException on addressId) silently allowing
        // a Salesforce case (case_sfid populated) to be recorded against a
        // location request that is missing the region/address data it depends on.
        $sql = "SELECT entity_id, case_sfid, region, region_id, address_1, city, postcode " .
            "FROM {$this->table} " .
            "WHERE case_sfid IS NOT NULL AND TRIM(case_sfid) != '' " .
            "AND ( " .
            "   region IS NULL OR TRIM(region) = '' " .
            "   OR region_id IS NULL " .
            "   OR address_1 IS NULL OR TRIM(address_1) = '' " .
            "   OR city IS NULL OR TRIM(city) = '' " .
            "   OR postcode IS NULL OR TRIM(postcode) = '' " .
            ") " .
            "LIMIT 20";

        $stmt = $this->pdo->query($sql);
        $badRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(
            0,
            $badRows,
            'Found location_request row(s) with a Salesforce case_sfid recorded but missing ' .
            'region/region_id/address data (regression from CaseLookup.php undefined "region_code" ' .
            'key / LocationManagement.php NoSuchEntityException for addressId). Offending rows: ' .
            json_encode($badRows)
        );
    }

    public function testNoOrphanRegionIdReferencesInLocationRequest(): void
    {
        // region_id, when set, must reference an existing directory_country_region row
        // so that CaseLookup.php's region_code lookup does not operate on a dangling id.
        $sql = "SELECT lr.entity_id, lr.region_id " .
            "FROM {$this->table} lr " .
            "LEFT JOIN directory_country_region dcr ON dcr.region_id = lr.region_id " .
            "WHERE lr.region_id IS NOT NULL AND dcr.region_id IS NULL " .
            "LIMIT 20";

        try {
            $stmt = $this->pdo->query($sql);
        } catch (\PDOException $e) {
            $this->markTestSkipped('directory_country_region table not reachable in this environment: ' . $e->getMessage());
            return;
        }

        $orphans = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(
            0,
            $orphans,
            'Found location_request row(s) referencing a region_id with no matching ' .
            'directory_country_region entry, which would produce an undefined/invalid ' .
            'region_code when CaseLookup.php builds the Salesforce case payload. Offending rows: ' .
            json_encode($orphans)
        );
    }
}
