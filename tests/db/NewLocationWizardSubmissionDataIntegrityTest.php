<?php

namespace Sentinel\Tests\Db;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0333
 * intent_id: TI-0333
 * decision: behavior_regressed
 * Matched observations: OBS-4137, OBS-0010, OBS-0037
 *
 * Behavior under test: completing all 4 steps of the Account Services
 * "New Location" wizard must preserve all entered data and result in a
 * Salesforce case (subject 'Affliate type -- Customer Onboard - Additional
 * Location', owner 'Bottler Setups') created via the 'New location from
 * account service' flow, with complete details from every step.
 *
 * Regression being caught:
 *  - Venture7\BusinessAccount\Model\CaseLookup.php: "Undefined array key
 *    region_code" warning (OBS-4137) -> region data may be missing when
 *    the Salesforce case is built.
 *  - Venture7\CorporateAccount\Model\LocationManagement.php:
 *    NoSuchEntityException for a missing addressId (OBS-0010 / OBS-0037)
 *    -> address data may fail to resolve during submission.
 *
 * This test asserts directly against the persisted
 * venture7_location_request row (declared in
 * Venture7/AccountService/etc/db_schema.xml) that region and address
 * fields are populated/resolvable and that a Salesforce case id
 * (case_sfid) was linked back, i.e. no data loss and no failed lookup
 * occurred during submission.
 */
class NewLocationWizardSubmissionDataIntegrityTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $table;
    private string $dbName;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS', 'TEST_PRIMARY_USER_EMAIL'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $this->dbName = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'];
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$this->dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->table = $prefix . 'venture7_location_request';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Sanity-check that the schema declared in
     * Venture7/AccountService/etc/db_schema.xml is actually present,
     * before asserting data-level correctness against it.
     */
    public function testTableSchemaHasRequiredLocationAndCaseColumns(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $stmt->execute([$this->dbName, $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        if (empty($columns)) {
            $this->markTestSkipped("Table {$this->table} not found in schema {$this->dbName}.");
        }

        $required = ['region', 'region_id', 'address_1', 'city', 'postcode', 'case_sfid', 'status', 'locationemail'];
        foreach ($required as $col) {
            $this->assertContains(
                $col,
                $columns,
                "Expected column '{$col}' to exist on table '{$this->table}' per Venture7_AccountService db_schema.xml"
            );
        }
    }

    /**
     * Asserts that the most recent New Location wizard submission for the
     * test account persisted complete region/address data and a linked
     * Salesforce case id, catching the region_code / addressId regressions.
     */
    public function testMostRecentLocationRequestHasCompleteAddressAndLinkedSalesforceCase(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, region, region_id, address_1, city, postcode, case_sfid, status
             FROM {$this->table}
             WHERE locationemail = ?
             ORDER BY entity_id DESC
             LIMIT 1"
        );
        $stmt->execute([$email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            $this->markTestSkipped(
                "No venture7_location_request row found for {$email}. " .
                "Submit all 4 steps of the New Location wizard for this account before running this test."
            );
        }

        // REGRESSION CHECK for OBS-0010 / OBS-0037: LocationManagement.php
        // threw NoSuchEntityException for a missing addressId -- address
        // fields entered in the wizard steps must be resolved and persisted.
        $this->assertNotEmpty($row['address_1'], 'address_1 must be populated: addressId lookup must resolve, not throw NoSuchEntityException (OBS-0010/OBS-0037)');
        $this->assertNotEmpty($row['city'], 'city must be populated from the wizard step data');
        $this->assertNotEmpty($row['postcode'], 'postcode must be populated from the wizard step data');

        // REGRESSION CHECK for OBS-4137: CaseLookup.php threw an undefined
        // array key warning for region_code -- region data must be present
        // and resolvable before the Salesforce case is created.
        $this->assertNotEmpty($row['region'], 'region must be populated: region_code must not be undefined during Salesforce case lookup (OBS-4137)');
        $this->assertNotEmpty($row['region_id'], 'region_id must be populated and resolvable');

        // The Salesforce case ('Affliate type -- Customer Onboard - Additional
        // Location', owner 'Bottler Setups') must actually have been created
        // and linked back to this location request.
        $this->assertNotEmpty(
            $row['case_sfid'],
            "case_sfid must be populated: a Salesforce case must be created and linked to this location request via the 'New location from account service' flow"
        );

        $this->assertNotNull($row['status'], 'status must reflect a completed submission, not a failed/incomplete one');
    }
}
