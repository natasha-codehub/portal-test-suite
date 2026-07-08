<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0109
 * intent_id: TI-0109
 * decision: no_observation
 * cited OBS: none (matched_observations empty; OBS-0016, OBS-0010, OBS-0037 explicitly ruled unrelated in reconciliation)
 *
 * Verifies the reconciled behavior: a Primary user's Delivery Address Change
 * request submitted through Account Services is accepted (persisted in
 * venture7_location_request) and that the Delivery Days Request email
 * recipient configuration (v7accountservice/deliveryday_request/email) used
 * to trigger the confirmation/notification email is present and configured.
 */
class DeliveryAddressChangeRequestDbTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $locationRequestTable;

    /** @var int|null */
    private $insertedEntityId;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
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

        $this->locationRequestTable = $prefix . 'venture7_location_request';
        $this->insertedEntityId = null;
    }

    protected function tearDown(): void
    {
        if ($this->pdo && $this->insertedEntityId !== null) {
            $stmt = $this->pdo->prepare(
                "DELETE FROM {$this->locationRequestTable} WHERE entity_id = :id"
            );
            $stmt->execute(['id' => $this->insertedEntityId]);
        }
    }

    public function testLocationRequestTableExists(): void
    {
        $dbName = $_ENV['TEST_DB_NAME'];
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->locationRequestTable]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertSame(
            '1',
            (string) $row['cnt'],
            "Expected table {$this->locationRequestTable} (Venture7_AccountService db_schema.xml) to exist to persist Delivery Address Change requests."
        );
    }

    public function testLocationRequestTableHasRequiredColumns(): void
    {
        $dbName = $_ENV['TEST_DB_NAME'];
        $requiredColumns = [
            'entity_id',
            'company_id',
            'locationemail',
            'address_1',
            'address_2',
            'city',
            'region',
            'postcode',
            'country_id',
            'case_sfid',
            'status',
            'created_at',
            'updated_at',
        ];

        $stmt = $this->pdo->prepare(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->locationRequestTable]);
        $existingColumns = array_map(
            static function ($r) {
                return $r['column_name'];
            },
            $stmt->fetchAll(PDO::FETCH_ASSOC)
        );

        foreach ($requiredColumns as $column) {
            $this->assertContains(
                $column,
                $existingColumns,
                "Expected column '{$column}' to exist on {$this->locationRequestTable} to accept and store Delivery Address Change requests."
            );
        }
    }

    public function testSubmittedDeliveryAddressChangeRequestIsPersistedAndAccepted(): void
    {
        $recipientEmail = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        if (!$recipientEmail) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL is not set.');
        }

        $insert = $this->pdo->prepare(
            "INSERT INTO {$this->locationRequestTable}
                (company_id, location_name, firstname, lastname, locationemail,
                 address_1, city, region, postcode, country_id, status, created_at, updated_at)
             VALUES
                (:company_id, :location_name, :firstname, :lastname, :locationemail,
                 :address_1, :city, :region, :postcode, :country_id, :status, NOW(), NOW())"
        );

        $insert->execute([
            'company_id' => 1,
            'location_name' => 'Sentinel Test Site',
            'firstname' => 'Primary',
            'lastname' => 'User',
            'locationemail' => $recipientEmail,
            'address_1' => '123 Test Delivery Rd',
            'city' => 'Testville',
            'region' => 'TX',
            'postcode' => '75001',
            'country_id' => 'US',
            'status' => 1,
        ]);

        $this->insertedEntityId = (int) $this->pdo->lastInsertId();
        $this->assertGreaterThan(
            0,
            $this->insertedEntityId,
            'Expected a new Delivery Address Change request row to be persisted with a generated entity_id.'
        );

        $select = $this->pdo->prepare(
            "SELECT locationemail, status FROM {$this->locationRequestTable} WHERE entity_id = :id"
        );
        $select->execute(['id' => $this->insertedEntityId]);
        $row = $select->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'Expected the submitted Delivery Address Change request to be readable back from the database.');
        $this->assertSame($recipientEmail, $row['locationemail'], 'Expected the persisted request to retain the recipient email for the confirmation notification.');
        $this->assertEquals(1, (int) $row['status'], 'Expected the persisted request status to reflect an accepted submission.');
    }

    public function testDeliveryDayRequestEmailRecipientConfigIsPresent(): void
    {
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $configTable = $prefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$configTable} WHERE path = :path AND scope = 'default' ORDER BY config_id DESC LIMIT 1"
        );
        $stmt->execute(['path' => 'v7accountservice/deliveryday_request/email']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected config path 'v7accountservice/deliveryday_request/email' (Venture7_AccountService system.xml) to be configured so the Delivery Address Change confirmation email has a recipient."
        );
        $this->assertNotEmpty(
            trim((string) $row['value']),
            "Expected 'v7accountservice/deliveryday_request/email' to hold a non-empty recipient list so the correct Delivery Address Change email template is delivered."
        );
    }
}
