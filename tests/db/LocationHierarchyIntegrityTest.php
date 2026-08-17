<?php
namespace Sentinel\Tests\Db;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0034
 * intent_id: TI-0034
 * decision: behavior_regressed
 * Cited OBS: OBS-0004, OBS-0010, OBS-0037
 *
 * Verifies user-to-location association integrity in the corporate account
 * hierarchy backing Venture7\CorporateAccount\Model\LocationManagement.php:
 *
 *  - OBS-0004: "DeleteOrphanedLocation Error: Provided parent id (32389) is
 *    not aligned with parent id(13985) of provided location (69739)" -
 *    location rows whose parent_id does not resolve to a real parent row.
 *  - OBS-0010 / OBS-0037: NoSuchEntityException "No such entity with
 *    addressId = " thrown from LocationManagement.php - a location/customer
 *    assignment referencing an address_id that does not exist.
 *
 * The location table is located dynamically via INFORMATION_SCHEMA using the
 * column names LocationManagement.php itself filters on
 * (company_id, location_type - see getCompanyParentLocation()), and the
 * mapping table via (customer_id, location_id, address_id), so no internal
 * table name is fabricated.
 */
class LocationHierarchyIntegrityTest extends TestCase
{
    private PDO $pdo;
    private string $prefix;
    private string $dbName;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->dbName = $_ENV['TEST_DB_NAME'];

        try {
            $this->pdo = new PDO(
                "mysql:host={$_ENV['TEST_DB_HOST']};dbname={$this->dbName};charset=utf8mb4",
                $_ENV['TEST_DB_USER'],
                $_ENV['TEST_DB_PASS']
            );
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    /**
     * LocationManagement::getCompanyParentLocation()/getCompanyFirstLocation()
     * filter the Location collection on 'company_id' and 'location_type', so
     * the real backing table must carry both, plus a 'parent_id' column (the
     * one OBS-0004's DeleteOrphanedLocation check validates).
     */
    private function findLocationTable(): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT table_name FROM information_schema.columns
             WHERE table_schema = ? AND table_name LIKE ? AND column_name = 'company_id'
             GROUP BY table_name"
        );
        $stmt->execute([$this->dbName, $this->prefix . '%']);
        $candidates = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($candidates as $table) {
            $stmt2 = $this->pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = ? AND column_name IN ('location_type','parent_id')"
            );
            $stmt2->execute([$this->dbName, $table]);
            if ((int) $stmt2->fetchColumn() >= 2) {
                return $table;
            }
        }
        return null;
    }

    /**
     * Finds the mapping table backing Venture7\CorporateCustomer\Model\CustomerLocation
     * that associates a customer to a location and may carry an address_id
     * (the field implicated by OBS-0010 / OBS-0037's NoSuchEntityException).
     */
    private function findCustomerLocationTable(): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT table_name FROM information_schema.columns
             WHERE table_schema = ? AND table_name LIKE ? AND column_name = 'customer_id'
             GROUP BY table_name"
        );
        $stmt->execute([$this->dbName, $this->prefix . '%']);
        $candidates = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($candidates as $table) {
            $stmt2 = $this->pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = ? AND column_name = 'location_id'"
            );
            $stmt2->execute([$this->dbName, $table]);
            if ((int) $stmt2->fetchColumn() >= 1) {
                return $table;
            }
        }
        return null;
    }

    public function testNoOrphanedOrMisalignedLocationParentIds(): void
    {
        $table = $this->findLocationTable();
        if ($table === null) {
            $this->markTestSkipped('Location hierarchy table (company_id/location_type/parent_id columns) not found in schema.');
        }

        // Reproduces the DeleteOrphanedLocation check: every non-null parent_id
        // on a location row must reference a location row that actually exists.
        // Matches OBS-0004: "Provided parent id (32389) is not aligned with
        // parent id(13985) of provided location (69739)".
        $sql = "SELECT child.entity_id AS child_id, child.parent_id AS claimed_parent_id
                FROM `{$table}` child
                LEFT JOIN `{$table}` parent ON parent.entity_id = child.parent_id
                WHERE child.parent_id IS NOT NULL AND child.parent_id != 0
                  AND parent.entity_id IS NULL";

        $orphans = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame(
            [],
            $orphans,
            'Found location rows whose parent_id does not resolve to an existing parent location row ' .
            '(orphaned/misaligned hierarchy nodes, matching OBS-0004 DeleteOrphanedLocation parent-id mismatch).'
        );
    }

    public function testNoCustomerLocationAssignmentReferencesMissingAddress(): void
    {
        $mapTable = $this->findCustomerLocationTable();
        if ($mapTable === null) {
            $this->markTestSkipped('Customer-to-location mapping table (customer_id/location_id columns) not found in schema.');
        }

        $colStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ? AND column_name = 'address_id'"
        );
        $colStmt->execute([$this->dbName, $mapTable]);
        if ((int) $colStmt->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$mapTable} has no address_id column to validate.");
        }

        $addressTable = $this->prefix . 'customer_address_entity';

        // Reproduces the NoSuchEntityException thrown from
        // Venture7\CorporateAccount\Model\LocationManagement.php when an
        // address_id on a location-user assignment does not resolve to a real
        // customer_address_entity row (OBS-0010 / OBS-0037).
        $sql = "SELECT cl.customer_id, cl.location_id, cl.address_id
                FROM `{$mapTable}` cl
                LEFT JOIN `{$addressTable}` addr ON addr.entity_id = cl.address_id
                WHERE cl.address_id IS NOT NULL AND cl.address_id != 0
                  AND addr.entity_id IS NULL";

        $missingAddress = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $this->assertSame(
            [],
            $missingAddress,
            'Found customer-to-location assignment rows whose address_id does not exist in ' .
            $addressTable . ' (would trigger NoSuchEntityException "No such entity with addressId" ' .
            'from Venture7/CorporateAccount/Model/LocationManagement.php, OBS-0010/OBS-0037).'
        );
    }

    public function testNewlyAssociatedUserResolvesToExactlyOneLocation(): void
    {
        $mapTable = $this->findCustomerLocationTable();
        if ($mapTable === null) {
            $this->markTestSkipped('Customer-to-location mapping table not found in schema.');
        }

        if (empty($_ENV['TEST_PRIMARY_USER_EMAIL'])) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL is not set.');
        }

        $customerTable = $this->prefix . 'customer_entity';

        $stmt = $this->pdo->prepare(
            "SELECT cl.location_id
             FROM `{$mapTable}` cl
             INNER JOIN `{$customerTable}` ce ON ce.entity_id = cl.customer_id
             WHERE ce.email = ?"
        );
        $stmt->execute([$_ENV['TEST_PRIMARY_USER_EMAIL']]);
        $locations = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (count($locations) === 0) {
            $this->markTestSkipped('Test primary user has no location-mapping rows to assert against.');
        }

        $distinct = array_unique($locations);

        // A user must be scoped to exactly one location-level node in the
        // restructured hierarchy; duplicate/conflicting rows indicate a
        // misplaced user record, which the reconciled behavior forbids.
        $this->assertCount(
            1,
            $distinct,
            'Expected the user to be associated with exactly one location-level node; found ' .
            count($distinct) . ' distinct location_id values, indicating a misplaced/duplicated user-location record.'
        );
    }
}
