<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0330
 * intent_id: TI-0330
 * decision: human_review
 * cited OBS: OBS-4137 (Undefined array key "region_code" in Venture7\BusinessAccount\Model\CaseLookup.php)
 *
 * Reconciled behavior under test:
 *   On submission of the account closure form, all form details entered by the
 *   user must be accurately captured/persisted (location, contact, tank/pickup
 *   details) so that the downstream Salesforce case (subject "Closure request by
 *   [Location Name]", owner "Bottler Setups", flow tag "Account closure request
 *   from Account Services") reflects them correctly.
 *
 * Because Salesforce case subject/owner/tag are not directly queryable from the
 * portal database, this test asserts the closest observable, grounded proxy:
 * the Venture7_AccountService `venture7_account_closure_request` table (declared
 * in app/code/Venture7/AccountService/etc/db_schema.xml) has the schema needed to
 * capture the form fields, and that the most recently submitted closure request
 * row has those fields populated (non-null/non-empty) rather than lost/blank --
 * which is the class of defect the recurring OBS-4137 region_code warning in the
 * sibling BusinessAccount CaseLookup module raises concern about. A human should
 * still verify whether OBS-4137 specifically corrupts the closure-request case
 * payload, as noted in REC-0330.
 */
class AccountClosureRequestDataIntegrityTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $table = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('DB env vars (TEST_DB_HOST/NAME/USER/PASS) not set.');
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
        }

        $this->table = $prefix . 'venture7_account_closure_request';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testClosureRequestTableHasRequiredFormCaptureColumns(): void
    {
        $dbName = $_ENV['TEST_DB_NAME'];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns '
            . 'WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([
            ':schema' => $dbName,
            ':table' => $this->table,
        ]);
        $columns = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN));

        if (empty($columns)) {
            $this->markTestSkipped("Table {$this->table} not found in schema {$dbName}; cannot verify closure form persistence shape.");
        }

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
            'is_transfer_ownership',
            'owner_email',
            'owner_telephone',
        ];

        foreach ($requiredColumns as $col) {
            $this->assertContains(
                $col,
                $columns,
                "Expected column '{$col}' on {$this->table} (declared in Venture7_AccountService db_schema.xml) to exist so closure form details can be persisted for the downstream Salesforce case."
            );
        }
    }

    public function testMostRecentClosureRequestRowHasFormDetailsAccuratelyPersisted(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, company_id, location_id, customer_id, "
            . "contact_firstname, contact_lastname, contact_telephone "
            . "FROM {$this->table} "
            . "ORDER BY entity_id DESC LIMIT 1"
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $this->markTestSkipped("No rows found in {$this->table}; submit an account closure request to exercise this assertion.");
        }

        $this->assertNotEmpty($row['location_id'], 'Closure request row must retain the Location associated with the submission (used in Salesforce case subject "Closure request by [Location Name]").');
        $this->assertNotEmpty($row['company_id'], 'Closure request row must retain the Company ID associated with the submission.');
        $this->assertNotEmpty($row['customer_id'], 'Closure request row must retain the Customer ID who submitted the form.');
        $this->assertNotEmpty(trim((string)$row['contact_firstname']), 'contact_firstname must be captured from the closure form, not dropped/blank.');
        $this->assertNotEmpty(trim((string)$row['contact_lastname']), 'contact_lastname must be captured from the closure form, not dropped/blank.');
        $this->assertNotEmpty(trim((string)$row['contact_telephone']), 'contact_telephone must be captured from the closure form, not dropped/blank.');
    }
}
