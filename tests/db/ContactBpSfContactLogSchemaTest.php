<?php
/**
 * rec_id: REC-0030
 * intent_id: TI-0030
 * decision: no_observation
 * cited OBS: none (OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 excluded as unrelated INFO Case-priority noise; OBS-0001, OBS-0016 excluded as untraceable to this flow)
 *
 * No direct production observation or ACR-creation controller/API source was resolvable for this intent.
 * This test grounds the reconciled expected behavior (an ACR record is created with required fields saved
 * and a status reflecting the correct initial state, enabling downstream onboarding processing) against
 * the one concretely observable, non-volatile artifact declared for this feature: the
 * venture7_bp_sf_contact_log table from Venture7_ContactPortalSalesforce/etc/db_schema.xml, which persists
 * BP-to-SF contact/account creation attempts (action_type, status, response, parameters).
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class ContactBpSfContactLogSchemaTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $dbName;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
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

        $this->dbName = $name;
        $this->table = $prefix . 'venture7_bp_sf_contact_log';
    }

    public function testContactBpSfContactLogTableExists(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables '
            . 'WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $this->table]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'Failed to query information_schema.tables.');
        $this->assertEquals(
            1,
            (int) $row['cnt'],
            sprintf('Expected table %s to exist per Venture7_ContactPortalSalesforce/etc/db_schema.xml.', $this->table)
        );
    }

    /**
     * @depends testContactBpSfContactLogTableExists
     */
    public function testContactBpSfContactLogHasRequiredColumns(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.columns '
            . 'WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $this->table]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $columnsByName = [];
        foreach ($rows as $r) {
            $columnsByName[$r['COLUMN_NAME']] = $r['DATA_TYPE'];
        }

        $expectedColumns = [
            'entity_id'    => ['int'],
            'customer_id'  => ['int'],
            'email'        => ['varchar'],
            'firstname'    => ['varchar'],
            'lastname'     => ['varchar'],
            'parameters'   => ['text', 'mediumtext', 'longtext'],
            'response'     => ['text', 'mediumtext', 'longtext'],
            'api_url'      => ['varchar'],
            'action_type'  => ['varchar'],
            'status'       => ['varchar'],
            'created_at'   => ['datetime', 'timestamp'],
        ];

        foreach ($expectedColumns as $columnName => $allowedTypes) {
            $this->assertArrayHasKey(
                $columnName,
                $columnsByName,
                sprintf(
                    'Column %s is required on %s to persist ACR creation parameters/response/status per db_schema.xml.',
                    $columnName,
                    $this->table
                )
            );

            $this->assertContains(
                $columnsByName[$columnName],
                $allowedTypes,
                sprintf(
                    'Column %s on %s has unexpected data type %s (expected one of: %s).',
                    $columnName,
                    $this->table,
                    $columnsByName[$columnName],
                    implode(', ', $allowedTypes)
                )
            );
        }
    }

    /**
     * The 'status' column is the persisted representation of the ACR's initial/current state
     * (e.g. success/pending/error) referenced by the reconciled expected behavior. Assert it is
     * nullable-but-present and of sufficient length to hold a status token, without asserting any
     * volatile row value (no specific run's data is guaranteed to exist).
     */
    public function testStatusColumnCanRepresentInitialState(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.columns '
            . 'WHERE table_schema = :schema AND table_name = :table AND COLUMN_NAME = :col'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $this->table, ':col' => 'status']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'status column metadata not found.');
        $this->assertGreaterThanOrEqual(
            10,
            (int) $row['CHARACTER_MAXIMUM_LENGTH'],
            'status column must be wide enough to store a status token such as "Pending" or "Success".'
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
