<?php
/**
 * rec_id: REC-0334
 * intent_id: TI-0334
 * decision: behavior_regressed
 * cited OBS: OBS-4137
 *
 * OBS-4137: CRITICAL 'Undefined array key "region_code"' warning thrown from
 * Venture7/BusinessAccount/Model/CaseLookup.php during account-services case
 * lookup processing. This test asserts the downstream persisted record
 * (venture7_location_request) that backs the Salesforce case created from the
 * Account Services Contact Us / location request flow retains its region data
 * (region, region_id) intact and links to a created Salesforce case (case_sfid),
 * i.e. no silent data loss of the region field occurred.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class ContactUsCaseLookupRegionDataIntegrityTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $tableName;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->tableName = $prefix . 'venture7_location_request';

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

    /**
     * Verifies the schema declared in Venture7/AccountService/etc/db_schema.xml
     * exists in the real database, including the region-related and Salesforce
     * linkage columns the CaseLookup regression threatens.
     */
    public function testLocationRequestTableHasRegionAndCaseLinkageColumns(): void
    {
        $expectedColumns = ['region', 'region_id', 'case_sfid', 'location_name'];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS ' .
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->tableName]);
        $columns = array_map(
            static function (array $row) {
                return $row['COLUMN_NAME'];
            },
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );

        if (empty($columns)) {
            $this->markTestSkipped("Table {$this->tableName} not found in test database; cannot assert schema.");
        }

        foreach ($expectedColumns as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on {$this->tableName} (per Venture7/AccountService/etc/db_schema.xml)."
            );
        }
    }

    /**
     * For the most recently created location/contact-us request that resulted
     * in a linked Salesforce case (case_sfid populated), region and region_id
     * must be present and non-empty. If CaseLookup.php's undefined
     * "region_code" key causes the region to be dropped, this row will surface
     * with a null/empty region despite having a case_sfid, and this assertion
     * will fail.
     */
    public function testMostRecentCaseLinkedRequestRetainsRegionData(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, location_name, region, region_id, case_sfid, created_at " .
            "FROM {$this->tableName} " .
            "WHERE case_sfid IS NOT NULL AND case_sfid <> '' " .
            "ORDER BY created_at DESC LIMIT 1"
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $this->markTestSkipped(
                "No {$this->tableName} row with a populated case_sfid was found; " .
                "cannot assert region data integrity without a case-linked record."
            );
        }

        $this->assertNotNull(
            $row['region'],
            "Row entity_id={$row['entity_id']} has a linked Salesforce case ({$row['case_sfid']}) but 'region' is NULL, " .
            "indicating the region_code data-loss regression from CaseLookup.php."
        );
        $this->assertNotSame(
            '',
            trim((string) $row['region']),
            "Row entity_id={$row['entity_id']} has a linked Salesforce case but an empty 'region' value."
        );
        $this->assertNotNull(
            $row['region_id'],
            "Row entity_id={$row['entity_id']} has a linked Salesforce case ({$row['case_sfid']}) but 'region_id' is NULL, " .
            "indicating downstream region propagation failure."
        );
        $this->assertNotNull(
            $row['location_name'],
            "Row entity_id={$row['entity_id']} is missing 'location_name', required for the case subject " .
            "'Contact us Submission from Portal by [Location name]'."
        );
    }
}
