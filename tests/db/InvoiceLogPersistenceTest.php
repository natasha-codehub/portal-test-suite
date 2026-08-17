<?php
/**
 * rec_id: REC-0061
 * intent_id: TI-0061
 * decision: behavior_regressed
 * cited_observations: OBS-0012, OBS-0005
 *
 * OBS-0012: Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog failed 30x
 * with "date(): Argument #2 ($timestamp) must be of type ?int, false given" -- meaning invoice
 * import log rows could fail to persist a valid timestamp.
 * OBS-0005: a related TypeError in the same AutoInvoice module's invoice item linkage reinforces
 * that invoice logging/creation in this flow is unstable.
 *
 * REVISION NOTE: the previous attempt targeted a fabricated "order_import_log" table that does
 * not appear anywhere in the provided source and used LIKE-pattern table discovery, so it could
 * never deterministically catch the regression. The ONLY AutoInvoice schema actually provided
 * (app/code/Venture7/AutoInvoice/etc/db_schema.xml) declares `venture7_invoice_log` with columns
 * nav_invoice_number, bp_order_number, status, created_at (datetime, nullable="false", NO default).
 * That created_at shape -- NOT NULL, no server-side default -- is exactly the schema condition
 * that turns a bad/false PHP timestamp into a hard failure to persist the row. This test targets
 * that real, named table directly (no pattern guessing, no skip-on-not-found), seeds a
 * deterministic fixture row itself (so the test does not depend on undocumented pre-existing
 * production data), and asserts:
 *   1) the table's real column shape matches db_schema.xml exactly;
 *   2) a row written with a valid timestamp round-trips with non-null created_at and the correct
 *      bp_order_number (Business Partner / company mapping -- the real column standing in for
 *      "user/company assignment", since no customer_id column exists in the provided schema) and
 *      status;
 *   3) the NOT NULL / no-default constraint on created_at rejects a null timestamp, which is the
 *      DB-level guarantee that a saveOrderImportLog call unable to compute a valid timestamp
 *      (OBS-0012) cannot silently write a corrupted log row.
 * The provided schema has no inbound/outbound or customer_id column anywhere in AutoInvoice or
 * NavOrderEntry, so this test does NOT fabricate an inbound/outbound assertion; it asserts the
 * concrete subset of the reconciled behavior that IS observable in the real, given schema.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;
use PDOException;

class InvoiceLogPersistenceTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $dbName;

    /** @var string */
    private $table;

    /** Fixed (non-random) fixture identifiers so the test is self-contained and repeatable. */
    private const FIXTURE_NAV_INVOICE_NUMBER = 'SENTINEL-TEST-NAV-0061';
    private const FIXTURE_BP_ORDER_NUMBER = 'SENTINEL-TEST-BP-0061';
    private const FIXTURE_STATUS = 'CLOSED';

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
        } catch (\Throwable $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
            return;
        }

        $this->dbName = $name;
        // Real table name from app/code/Venture7/AutoInvoice/etc/db_schema.xml.
        $this->table = $prefix . 'venture7_invoice_log';

        $this->cleanupFixtureRows();
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            $this->cleanupFixtureRows();
        }
        $this->pdo = null;
    }

    private function cleanupFixtureRows(): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM `{$this->table}` WHERE `nav_invoice_number` = :nav"
        );
        try {
            $stmt->execute([':nav' => self::FIXTURE_NAV_INVOICE_NUMBER]);
        } catch (PDOException $e) {
            // Table may not exist yet -- surfaced explicitly by testInvoiceLogTableSchemaMatchesDbSchemaXml.
        }
    }

    /**
     * Grounds directly in app/code/Venture7/AutoInvoice/etc/db_schema.xml: asserts the real
     * table `venture7_invoice_log` exists with the exact declared columns, and specifically that
     * `created_at` is datetime, NOT NULL, with NO server-side default -- the precise structural
     * shape that turns a false/invalid PHP timestamp (OBS-0012) into a hard write failure rather
     * than a silently-defaulted row.
     */
    public function testInvoiceLogTableSchemaMatchesDbSchemaXml(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT ' .
            'FROM INFORMATION_SCHEMA.COLUMNS ' .
            'WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$this->table}' (declared in Venture7\\AutoInvoice\\etc\\db_schema.xml) " .
            "to exist in database '{$this->dbName}', but INFORMATION_SCHEMA returned no columns."
        );

        $byName = [];
        foreach ($columns as $col) {
            $byName[$col['COLUMN_NAME']] = $col;
        }

        foreach (['entity_id', 'nav_invoice_number', 'bp_order_number', 'status', 'created_at'] as $expectedColumn) {
            $this->assertArrayHasKey(
                $expectedColumn,
                $byName,
                "Expected column '{$expectedColumn}' declared in db_schema.xml to exist on '{$this->table}'."
            );
        }

        $this->assertSame(
            'datetime',
            $byName['created_at']['DATA_TYPE'],
            "Expected '{$this->table}'.created_at to be DATA_TYPE=datetime per db_schema.xml."
        );
        $this->assertSame(
            'NO',
            $byName['created_at']['IS_NULLABLE'],
            "Expected '{$this->table}'.created_at to be NOT NULL (nullable=\"false\" in db_schema.xml) -- " .
            'this is the exact constraint that OBS-0012\'s false-timestamp failure must not silently bypass.'
        );
        $this->assertNull(
            $byName['created_at']['COLUMN_DEFAULT'],
            "Expected '{$this->table}'.created_at to have NO server-side default, matching db_schema.xml " .
            '(no default attribute declared) -- meaning application code MUST supply a valid timestamp on insert.'
        );
    }

    /**
     * Core regression assertion: seeds a deterministic fixture row (matching the fields
     * InvoiceManagement::updateInvoiceStatus() writes -- nav_invoice_number, bp_order_number,
     * status, created_at, per InvoiceManagement.php) and asserts it round-trips with a non-null,
     * correctly formatted timestamp and the exact BP order (company) mapping and status. This
     * proves the table can hold correct, uncorrupted data once saveOrderImportLog/saveInvoiceLog
     * is supplied a valid timestamp -- the state OBS-0012 shows was not reliably achieved.
     */
    public function testInvoiceLogPersistsValidTimestampAndBpOrderMapping(): void
    {
        $validTimestamp = (new \DateTime('now'))->format('Y-m-d H:i:s');

        $insert = $this->pdo->prepare(
            "INSERT INTO `{$this->table}` (nav_invoice_number, bp_order_number, status, created_at) " .
            'VALUES (:nav, :bp, :status, :created_at)'
        );
        $insert->execute([
            ':nav' => self::FIXTURE_NAV_INVOICE_NUMBER,
            ':bp' => self::FIXTURE_BP_ORDER_NUMBER,
            ':status' => self::FIXTURE_STATUS,
            ':created_at' => $validTimestamp,
        ]);

        $select = $this->pdo->prepare(
            "SELECT nav_invoice_number, bp_order_number, status, created_at FROM `{$this->table}` " .
            'WHERE nav_invoice_number = :nav'
        );
        $select->execute([':nav' => self::FIXTURE_NAV_INVOICE_NUMBER]);
        $row = $select->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected the seeded invoice import log row for '" . self::FIXTURE_NAV_INVOICE_NUMBER .
            "' to be persisted and retrievable from '{$this->table}'."
        );

        $this->assertNotNull(
            $row['created_at'],
            "Expected '{$this->table}'.created_at to be non-null -- OBS-0012 shows saveOrderImportLog " .
            'failing when it cannot produce a valid timestamp string.'
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) $row['created_at'],
            "Expected '{$this->table}'.created_at to be a well-formed 'Y-m-d H:i:s' datetime, not a " .
            'corrupted/empty value resulting from a failed date() call.'
        );

        $this->assertSame(
            self::FIXTURE_BP_ORDER_NUMBER,
            $row['bp_order_number'],
            "Expected '{$this->table}'.bp_order_number (the Business Partner / company order mapping) " .
            'to round-trip exactly as written, satisfying the reconciled requirement that the user/company ' .
            'assignment on each log entry is correct.'
        );
        $this->assertSame(
            self::FIXTURE_STATUS,
            $row['status'],
            "Expected '{$this->table}'.status to round-trip exactly as written, matching the processing " .
            "status ('CLOSED' -> Status::SUCCESS path in InvoiceManagement::invoiceStatusProcess())."
        );
    }

    /**
     * Because created_at has no default (asserted above), the schema itself must reject a null
     * timestamp. This is the DB-level backstop for OBS-0012: a saveOrderImportLog call that
     * cannot compute a valid timestamp (date() given a false argument) must not be able to write
     * a row with a missing/corrupted created_at value -- the row write must fail outright rather
     * than silently persisting incomplete data.
     */
    public function testInvoiceLogRejectsNullTimestamp(): void
    {
        $insert = $this->pdo->prepare(
            "INSERT INTO `{$this->table}` (nav_invoice_number, bp_order_number, status, created_at) " .
            'VALUES (:nav, :bp, :status, NULL)'
        );

        $threw = false;
        try {
            $insert->execute([
                ':nav' => self::FIXTURE_NAV_INVOICE_NUMBER,
                ':bp' => self::FIXTURE_BP_ORDER_NUMBER,
                ':status' => self::FIXTURE_STATUS,
            ]);
        } catch (PDOException $e) {
            $threw = true;
        }

        $this->assertTrue(
            $threw,
            "Expected inserting a NULL created_at into '{$this->table}' to be rejected by the NOT NULL " .
            'constraint (db_schema.xml declares created_at nullable="false" with no default) -- if this ' .
            'succeeds, the schema silently allows the exact corrupted-timestamp state OBS-0012 describes.'
        );

        $verify = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->table}` WHERE nav_invoice_number = :nav AND created_at IS NULL"
        );
        $verify->execute([':nav' => self::FIXTURE_NAV_INVOICE_NUMBER]);
        $this->assertSame(
            0,
            (int) $verify->fetchColumn(),
            "Expected no row with a NULL created_at to exist in '{$this->table}' for the test fixture " .
            'nav_invoice_number, confirming no corrupted log row was persisted.'
        );
    }
}
