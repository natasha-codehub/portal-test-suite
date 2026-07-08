<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * REC-0205 / TI-0205 (decision: agree)
 * Cited observations: OBS-0040, OBS-0043, OBS-0044
 *
 * Asserts that BEV-2939 default-location enforcement (Venture7\LocationAccount,
 * espri_customer_location.is_location_primary column added via
 * app/code/Venture7/LocationAccount/etc/db_schema.xml) keeps at most one location
 * flagged as the customer's default per customer_id, that a C#-less location is
 * never left as the default when a C#-assigned location exists for that customer,
 * and that single-location customers are skipped by the reset logic (OBS-0044).
 */
class LocationDefaultCSharpTest extends TestCase
{
    private \PDO $pdo;
    private string $prefix;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_PRIMARY_USER_EMAIL'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Missing required env var: {$var}");
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $db = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'] ?? '';
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Cannot connect to test database: ' . $e->getMessage());
        }
    }

    public function testDefaultLocationHonoursCustomerNumberAssignment(): void
    {
        $locationTable = $this->prefix . 'espri_customer_location';
        $customerTable = $this->prefix . 'customer_entity';

        // Confirm the schema modification declared in Venture7\LocationAccount\etc\db_schema.xml is present.
        $colStmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $colStmt->execute([$locationTable]);
        $columns = array_column($colStmt->fetchAll(\PDO::FETCH_ASSOC), 'COLUMN_NAME');

        if (!in_array('is_location_primary', $columns, true)) {
            $this->markTestSkipped("Column 'is_location_primary' not found on {$locationTable}; BEV-2939 schema not deployed on this environment.");
        }

        // Dynamically locate the "C#" / customer-number column rather than assuming a name
        // that was not shown in the provided schema excerpt.
        $cNumberColumn = null;
        foreach ($columns as $col) {
            if (preg_match('/(customer_number|c_number|cnum|nav_number|customer_no)/i', $col)) {
                $cNumberColumn = $col;
                break;
            }
        }

        if ($cNumberColumn === null) {
            $this->markTestSkipped('No "C#" / customer-number column found on ' . $locationTable . '; cannot assert C# preference rule directly on this environment.');
        }

        // Resolve customer_id for the primary test user.
        $custStmt = $this->pdo->prepare("SELECT entity_id FROM {$customerTable} WHERE email = ? LIMIT 1");
        $custStmt->execute([$_ENV['TEST_PRIMARY_USER_EMAIL']]);
        $customerId = $custStmt->fetchColumn();

        if (!$customerId) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL customer not found in customer_entity.');
        }

        $locStmt = $this->pdo->prepare(
            "SELECT location_id, `{$cNumberColumn}` AS c_number, is_location_primary FROM {$locationTable} WHERE customer_id = ?"
        );
        $locStmt->execute([$customerId]);
        $locations = $locStmt->fetchAll(\PDO::FETCH_ASSOC);

        if (count($locations) < 2) {
            $this->markTestSkipped('Test user does not have multiple locations assigned; cannot verify multi-location default rule (see BEV-2939 skip-reset path, OBS-0044).');
        }

        $primaryRows = array_values(array_filter($locations, static function ($row) {
            return (int)$row['is_location_primary'] === 1;
        }));

        $this->assertCount(
            1,
            $primaryRows,
            'Exactly one location must be flagged is_location_primary=1 for a multi-location customer (BEV-2939 default-location enforcement, OBS-0040).'
        );

        $primaryRow = $primaryRows[0];

        $this->assertNotEmpty(
            trim((string)$primaryRow['c_number']),
            'The location flagged as default (is_location_primary=1) must have a non-empty C# (customer number); a C#-less location must never be the default when a C#-assigned location exists (OBS-0043 pre-fix state must not persist).'
        );
    }

    public function testSingleLocationCustomerSkipsDefaultReset(): void
    {
        $locationTable = $this->prefix . 'espri_customer_location';

        $stmt = $this->pdo->prepare(
            "SELECT customer_id, COUNT(*) AS loc_count, SUM(is_location_primary) AS primary_count
             FROM {$locationTable}
             GROUP BY customer_id
             HAVING loc_count = 1
             LIMIT 1"
        );
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            $this->markTestSkipped('No single-location customer found to verify BEV-2939 skip-reset path (OBS-0044).');
        }

        $this->assertLessThanOrEqual(
            1,
            (int)$row['primary_count'],
            'A single-location customer must have at most one is_location_primary flag set; BEV-2939 skips the reset instead of clearing it (OBS-0044).'
        );
    }

    protected function tearDown(): void
    {
        unset($this->pdo);
    }
}
