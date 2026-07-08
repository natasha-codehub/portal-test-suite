<?php
/**
 * rec_id: REC-0328
 * intent_id: TI-0328
 * decision: no_observation
 * cited OBS ids: (none - no matched observations were available for this reconciled behavior)
 *
 * Behavior under test: When a newly onboarded, not-yet-active user attempts to place an order,
 * the order submission fails and the system automatically creates a Salesforce case with
 * subject 'Order Placed by Inactive Customer on Portal', assigned to owner 'Bottler Setups',
 * containing the order details. This test asserts the persisted log record of that
 * case-creation event in Venture7_ContactPortalSalesforce's venture7_bp_sf_contact_log table
 * (declared in app/code/Venture7/ContactPortalSalesforce/etc/db_schema.xml).
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceInactiveCustomerCaseLogTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $table;

    /** @var string */
    private $email;

    protected function setUp(): void
    {
        $host   = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user   = $_ENV['TEST_DB_USER'] ?? null;
        $pass   = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        if (!$this->email) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL is not set; cannot look up inactive-customer case log row.');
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

        $this->table = $prefix . 'venture7_bp_sf_contact_log';

        $checkTable = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $checkTable->execute([$dbName, $this->table]);
        if ((int)$checkTable->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$this->table} does not exist in schema {$dbName}.");
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testInactiveCustomerOrderFailureCreatesSalesforceCaseLogRow(): void
    {
        $sql = "SELECT entity_id, email, parameters, response, action_type, status, created_at
                FROM {$this->table}
                WHERE email = :email
                  AND (
                        parameters LIKE :subject_like
                     OR response LIKE :subject_like
                  )
                ORDER BY created_at DESC
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':email' => $this->email,
            ':subject_like' => '%Order Placed by Inactive Customer on Portal%',
        ]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a row in {$this->table} for email '{$this->email}' referencing case subject " .
            "'Order Placed by Inactive Customer on Portal', but none was found. " .
            "This indicates the inactive-customer order-failure Salesforce case was not logged/created."
        );

        $haystack = ($row['parameters'] ?? '') . ' ' . ($row['response'] ?? '');

        $this->assertStringContainsString(
            'Order Placed by Inactive Customer on Portal',
            $haystack,
            'The logged Salesforce case record must reference the expected case subject.'
        );

        $this->assertStringContainsString(
            'Bottler Setups',
            $haystack,
            'The logged Salesforce case record must reference the expected case owner \'Bottler Setups\'.'
        );

        $this->assertNotEmpty(
            $row['status'],
            'The logged Salesforce case record must have a non-empty status indicating the case-creation outcome.'
        );
    }
}
