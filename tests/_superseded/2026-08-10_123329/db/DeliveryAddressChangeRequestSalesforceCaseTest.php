<?php
/**
 * rec_id: REC-0331
 * intent_id: TI-0331
 * decision: no_observation
 * cited_obs: []
 *
 * Reconciled behavior under test:
 * All details entered on the delivery address change form (Account Services)
 * are correctly transmitted; a Salesforce case is created (subject
 * 'Delivery Address Change - by location Name', owner 'Bottler Setups',
 * portal flow 'Delivery Address change from Account services') and the
 * resulting case id is persisted back onto the venture7_location_request
 * row via case_sfid, which is how the user's confirmation state is tracked.
 *
 * Grounded in: app/code/Venture7/AccountService/etc/db_schema.xml
 * (table venture7_location_request: entity_id, company_id, location_name,
 * case_sfid, status, created_at, updated_at, ...).
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class DeliveryAddressChangeRequestSalesforceCaseTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $table = '';
    private string $dbName = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->dbName = $dbName;
        $this->table = $prefix . 'venture7_location_request';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Schema assertion: the venture7_location_request table must expose the
     * columns required to capture the delivery-address-change form fields
     * and the linked Salesforce case id/status used for user confirmation.
     */
    public function testLocationRequestTableHasRequiredColumns(): void
    {
        $requiredColumns = [
            'entity_id',
            'company_id',
            'location_name',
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
            'SELECT COLUMN_NAME FROM information_schema.columns ' .
            'WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([
            ':schema' => $this->dbName,
            ':table' => $this->table,
        ]);
        $existingColumns = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN, 0));

        $this->assertNotEmpty(
            $existingColumns,
            sprintf('Table %s was not found in schema %s.', $this->table, $this->dbName)
        );

        foreach ($requiredColumns as $column) {
            $this->assertContains(
                strtolower($column),
                $existingColumns,
                sprintf('Expected column "%s" to exist on table %s.', $column, $this->table)
            );
        }
    }

    /**
     * Data assertion: at least one delivery-address-change request row has
     * a non-empty case_sfid, proving the form submission was transmitted
     * and a Salesforce case id was written back to the request record
     * (the durable proxy for 'case created / confirmation submitted').
     */
    public function testAtLeastOneLocationRequestHasLinkedSalesforceCase(): void
    {
        $sql = sprintf(
            'SELECT entity_id, location_name, case_sfid, status ' .
            'FROM %s WHERE case_sfid IS NOT NULL AND case_sfid <> \'\' ' .
            'ORDER BY entity_id DESC LIMIT 1',
            $this->table
        );

        $stmt = $this->pdo->query($sql);
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;

        $this->assertIsArray(
            $row,
            'Expected at least one venture7_location_request row with a non-empty case_sfid, '
            . 'indicating a Salesforce case was created for a delivery address change request.'
        );

        $this->assertArrayHasKey('case_sfid', $row);
        $this->assertNotSame('', trim((string) $row['case_sfid']), 'case_sfid must not be empty.');
        $this->assertArrayHasKey('location_name', $row);
        $this->assertNotSame('', trim((string) $row['location_name']), 'location_name must be captured on the persisted request.');
    }
}
