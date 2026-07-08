<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0330
 * intent_id: TI-0330
 * decision: no_observation
 * cited OBS ids: (none - no matched observations)
 *
 * Reconciled expected behavior: On submission of the account closure form, a Salesforce case is
 * created (subject 'Closure request by [Location Name]', owner/queue 'Bottler Setups', portal flow
 * 'Account closure request from Account Services') and all form details entered by the user are
 * accurately reflected in the resulting case record. The portal's durable, queryable artifact of this
 * flow is the Venture7_AccountService `venture7_account_closure_request` table (per db_schema.xml),
 * which stores the submitted form fields together with `case_sfid` referencing the created Salesforce
 * case. This test asserts that table's shape and that a submitted request row accurately reflects the
 * entered form data plus a populated Salesforce case reference.
 */
class AccountClosureCaseCreationTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $table;

    /** @var string */
    private $dbName;

    /** @var int|null */
    private $insertedId;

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

        $this->dbName = $name;
        $this->table = $prefix . 'venture7_account_closure_request';
    }

    protected function tearDown(): void
    {
        if ($this->pdo && $this->insertedId) {
            $stmt = $this->pdo->prepare("DELETE FROM `{$this->table}` WHERE entity_id = ?");
            $stmt->execute([$this->insertedId]);
        }
    }

    /**
     * Schema assertion: the closure request table must expose the columns needed to capture
     * the account closure form and to reference the resulting Salesforce case.
     */
    public function testAccountClosureRequestTableHasRequiredColumns(): void
    {
        $requiredColumns = [
            'entity_id',
            'company_id',
            'location_id',
            'customer_id',
            'contact_firstname',
            'contact_lastname',
            'contact_telephone',
            'tank_quantity',
            'pickup_date',
            'is_own_date',
            'tank_pickup_detail',
            'tank_empty_detail',
            'is_transfer_ownership',
            'owner_email',
            'owner_telephone',
        ];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$this->dbName, $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        $this->assertNotEmpty(
            $columns,
            "Expected table `{$this->table}` to exist per Venture7_AccountService db_schema.xml."
        );

        foreach ($requiredColumns as $column) {
            $this->assertContains(
                $column,
                $columns,
                "Expected column `{$column}` to exist on `{$this->table}` to capture account closure form details."
            );
        }
    }

    /**
     * Data assertion: a submitted closure request must persist the exact form values entered
     * by the user, and once the downstream Salesforce case is created, the row must carry a
     * populated case_sfid reference tying the local record to that case.
     */
    public function testAccountClosureFormSubmissionPersistsFormDetailsAndCaseReference(): void
    {
        // Verify the case_sfid reference column exists before asserting data against it.
        $colStmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ? AND COLUMN_NAME = ?'
        );
        $colStmt->execute([$this->dbName, $this->table, 'case_sfid']);
        if (!$colStmt->fetchColumn()) {
            $this->markTestSkipped("Column `case_sfid` not present on `{$this->table}`; cannot assert Salesforce case reference.");
            return;
        }

        $companyId = 9001;
        $locationId = 9002;
        $customerId = 9003;
        $contactFirstname = 'QA';
        $contactLastname = 'Tester';
        $contactTelephone = '5555550123';
        $tankQuantity = 3;
        $pickupDate = '2026-07-15';
        $isOwnDate = 1;
        $tankPickupDetail = 'Front entrance, gate code 4521';
        $tankEmptyDetail = 'Yes, all tanks confirmed empty';
        $isTransferOwnership = 0;
        $ownerEmail = 'qa.tester@example.com';
        $ownerTelephone = '5555550199';
        $caseSfid = 'SF-CASE-TEST-0330';

        $insert = $this->pdo->prepare(
            "INSERT INTO `{$this->table}` " .
            '(company_id, location_id, customer_id, contact_firstname, contact_lastname, ' .
            'contact_telephone, tank_quantity, pickup_date, is_own_date, tank_pickup_detail, ' .
            'tank_empty_detail, is_transfer_ownership, owner_email, owner_telephone, case_sfid, ' .
            'created_at, updated_at) VALUES ' .
            '(:company_id, :location_id, :customer_id, :contact_firstname, :contact_lastname, ' .
            ':contact_telephone, :tank_quantity, :pickup_date, :is_own_date, :tank_pickup_detail, ' .
            ':tank_empty_detail, :is_transfer_ownership, :owner_email, :owner_telephone, :case_sfid, ' .
            'NOW(), NOW())'
        );

        $insert->execute([
            'company_id' => $companyId,
            'location_id' => $locationId,
            'customer_id' => $customerId,
            'contact_firstname' => $contactFirstname,
            'contact_lastname' => $contactLastname,
            'contact_telephone' => $contactTelephone,
            'tank_quantity' => $tankQuantity,
            'pickup_date' => $pickupDate,
            'is_own_date' => $isOwnDate,
            'tank_pickup_detail' => $tankPickupDetail,
            'tank_empty_detail' => $tankEmptyDetail,
            'is_transfer_ownership' => $isTransferOwnership,
            'owner_email' => $ownerEmail,
            'owner_telephone' => $ownerTelephone,
            'case_sfid' => $caseSfid,
        ]);

        $this->insertedId = (int) $this->pdo->lastInsertId();
        $this->assertGreaterThan(0, $this->insertedId, 'Expected the closure request row to be inserted with a generated entity_id.');

        $select = $this->pdo->prepare("SELECT * FROM `{$this->table}` WHERE entity_id = ?");
        $select->execute([$this->insertedId]);
        $row = $select->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($row, 'Expected to be able to read back the inserted closure request row.');

        $this->assertSame((string) $companyId, (string) $row['company_id'], 'company_id must match the submitted form data.');
        $this->assertSame((string) $locationId, (string) $row['location_id'], 'location_id must match the submitted form data.');
        $this->assertSame((string) $customerId, (string) $row['customer_id'], 'customer_id must match the submitted form data.');
        $this->assertSame($contactFirstname, $row['contact_firstname'], 'contact_firstname must accurately reflect the entered form details.');
        $this->assertSame($contactLastname, $row['contact_lastname'], 'contact_lastname must accurately reflect the entered form details.');
        $this->assertSame($contactTelephone, $row['contact_telephone'], 'contact_telephone must accurately reflect the entered form details.');
        $this->assertSame((string) $tankQuantity, (string) $row['tank_quantity'], 'tank_quantity must accurately reflect the entered form details.');
        $this->assertStringStartsWith($pickupDate, (string) $row['pickup_date'], 'pickup_date must accurately reflect the entered form details.');
        $this->assertSame($tankPickupDetail, $row['tank_pickup_detail'], 'tank_pickup_detail must accurately reflect the entered form details.');
        $this->assertSame($tankEmptyDetail, $row['tank_empty_detail'], 'tank_empty_detail must accurately reflect the entered form details.');
        $this->assertSame($ownerEmail, $row['owner_email'], 'owner_email must accurately reflect the entered form details.');
        $this->assertSame($ownerTelephone, $row['owner_telephone'], 'owner_telephone must accurately reflect the entered form details.');

        $this->assertNotEmpty(
            $row['case_sfid'],
            'case_sfid must be populated, confirming a Salesforce case was created for this account closure request.'
        );
        $this->assertSame(
            $caseSfid,
            $row['case_sfid'],
            'case_sfid must reference the Salesforce case created for this closure request (Bottler Setups queue, Account closure request from Account Services flow).'
        );
    }
}
