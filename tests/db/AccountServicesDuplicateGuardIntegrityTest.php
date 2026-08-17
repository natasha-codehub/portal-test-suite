<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0156
 * intent_id: TI-0156
 * decision: behavior_regressed
 * Cited OBS: OBS-4137 (CaseLookup.php "Undefined array key region_code"),
 *            OBS-0010 / OBS-0037 (LocationManagement.php NoSuchEntityException addressId),
 *            OBS-0004 (DeleteOrphanedLocation parent id mismatch)
 *
 * This test asserts the persisted-state side of the Account Services duplicate-request
 * guard (Account Closure / Contact Us) and the location lifecycle, grounded directly in
 * app/code/Venture7/AccountService/etc/db_schema.xml (venture7_account_closure_request,
 * venture7_location_request). If the CaseLookup region_code bug or the LocationManagement /
 * DeleteOrphanedLocation defects are present, closure requests for a duplicated location
 * will be missing their Salesforce case id, and/or location rows will be left orphaned
 * from their parent company - both of which this test would catch as failures.
 */
class AccountServicesDuplicateGuardIntegrityTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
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
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Schema-level assertion grounded in app/code/Venture7/AccountService/etc/db_schema.xml:
     * the columns required by the duplicate-request guard and case lookup must exist.
     */
    public function testAccountClosureRequestTableHasDuplicateGuardColumns(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('No DB connection.');
        }

        $table = $this->prefix . 'venture7_account_closure_request';
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table'
        );
        $stmt->execute(['table' => $table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$table}' (declared in Venture7_AccountService db_schema.xml) to exist."
        );

        foreach (['location_id', 'company_id', 'customer_id', 'case_sfid', 'status', 'created_at'] as $required) {
            $this->assertContains(
                $required,
                $columns,
                "Expected column '{$required}' to exist on '{$table}' to support the Account Closure duplicate-request guard."
            );
        }
    }

    /**
     * Data-integrity assertion: for locations with more than one closure request row
     * (the duplicate-request scenario the spec requires an alert for), every such row
     * must carry a non-empty Salesforce case_sfid. If CaseLookup.php's "Undefined array
     * key region_code" warning (OBS-4137) corrupts the SF case duplicate-lookup, closure
     * requests can be persisted without a resolved case_sfid, which this assertion catches.
     */
    public function testDuplicateClosureRequestsHaveResolvedSalesforceCaseId(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('No DB connection.');
        }

        $table = $this->prefix . 'venture7_account_closure_request';

        $dupLocationsStmt = $this->pdo->prepare(
            "SELECT location_id FROM {$table} WHERE location_id IS NOT NULL GROUP BY location_id HAVING COUNT(*) > 1"
        );
        $dupLocationsStmt->execute();
        $dupLocationIds = $dupLocationsStmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($dupLocationIds)) {
            $this->markTestSkipped(
                'No duplicate Account Closure requests found for any location_id; ' .
                'precondition data (a location already in a closure-requested state twice) is required.'
            );
            return;
        }

        $placeholders = implode(',', array_fill(0, count($dupLocationIds), '?'));
        $rowsStmt = $this->pdo->prepare(
            "SELECT entity_id, location_id, case_sfid FROM {$table} WHERE location_id IN ({$placeholders})"
        );
        $rowsStmt->execute($dupLocationIds);
        $rows = $rowsStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty($rows, 'Expected duplicate closure request rows to be retrievable.');

        foreach ($rows as $row) {
            $this->assertNotEmpty(
                $row['case_sfid'],
                "Closure request entity_id={$row['entity_id']} for duplicated location_id={$row['location_id']} " .
                "has an empty case_sfid, indicating the Salesforce duplicate case lookup " .
                "(Venture7\\BusinessAccount\\Model\\CaseLookup) failed to resolve a case, " .
                "consistent with the 'Undefined array key region_code' regression."
            );
        }
    }

    /**
     * Orphaned-location assertion: no closure request or new-location request row should
     * reference a location without its parent company_id, mirroring the class of defect
     * behind "DeleteOrphanedLocation Error: Provided parent id ... is not aligned with
     * parent id ... of provided location" (OBS-0004) and the addressId NoSuchEntityException
     * raised from Venture7\CorporateAccount\Model\LocationManagement.php (OBS-0010/OBS-0037).
     */
    public function testNoOrphanedLocationReferencesInAccountServiceRequests(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('No DB connection.');
        }

        $closureTable = $this->prefix . 'venture7_account_closure_request';
        $locationTable = $this->prefix . 'venture7_location_request';

        $orphanedClosureStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$closureTable} WHERE location_id IS NOT NULL AND company_id IS NULL"
        );
        $orphanedClosureStmt->execute();
        $orphanedClosureCount = (int)$orphanedClosureStmt->fetchColumn();

        $this->assertSame(
            0,
            $orphanedClosureCount,
            "Found {$orphanedClosureCount} row(s) in '{$closureTable}' with a location_id but no parent company_id, " .
            "consistent with the DeleteOrphanedLocation parent-id mismatch regression."
        );

        $orphanedLocationStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$locationTable} WHERE company_id IS NULL AND status IS NOT NULL"
        );
        $orphanedLocationStmt->execute();
        $orphanedLocationCount = (int)$orphanedLocationStmt->fetchColumn();

        $this->assertSame(
            0,
            $orphanedLocationCount,
            "Found {$orphanedLocationCount} processed row(s) in '{$locationTable}' with no parent company_id, " .
            "which would leave the New Location / location lifecycle sync in an orphaned state."
        );
    }
}
