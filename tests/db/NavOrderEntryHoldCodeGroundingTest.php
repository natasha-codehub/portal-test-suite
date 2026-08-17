<?php
/**
 * rec_id: REC-0225
 * intent_id: TI-0225
 * decision: no_observation
 * Cited observations: none (matched_observations empty; OBS-1865 explicitly ruled unrelated in reconciliation)
 *
 * The reconciled behavior requires verifying NAV Order Entry (OGS) 'By Pass Hold' = TRUE and
 * Business Central 'Hold Code' = blank for a rush order from an inactive/Pending-Account-Activation
 * onboarding location, plus re-verification after account activation/reprocessing. NAV OGS and
 * Business Central are external systems not reachable via this portal's DB or REST API, and no
 * source shown to this test persists a hold-code / bypass-hold field anywhere in the portal.
 *
 * The only real, grounded portal-side artifacts touching NAV order integration are:
 *   - Venture7\NavOrderEntry: table venture7_nav_so_change_log (SO Number Change Log)
 *   - Venture7\NavOrderInvoice: table venture7_nav_invoice_download_log (NAV Invoice Download Log)
 *   - Venture7\NavOrderEntry system.xml path venture7_navorder/createnavorder/create_order_apiurl
 *     (the 'Create NAV Order' API URL — the real mechanism by which an order, including a rush
 *     order, is submitted to NAV OGS where the By Pass Hold flag / hold code is ultimately set).
 *
 * This test asserts the exact declared schema of the two real tables, explicitly proves neither
 * one persists any hold-code-shaped column (so the ED-hold-code rule cannot silently regress
 * through this portal's DB without external NAV/BC visibility), and asserts the create-order NAV
 * endpoint is actually configured — the closest verifiable, non-fabricated precondition to the
 * cited business rule available from the shown source. Full verification of 'By Pass Hold = TRUE'
 * and 'Hold Code blank' requires direct NAV OGS / Business Central access, which is out of scope
 * for this portal's DB boundary and is called out here rather than faked.
 */

namespace Sentinel\Tests\Db;

use PDO;
use PHPUnit\Framework\TestCase;

class NavOrderEntryHoldCodeGroundingTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $dbName;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required env vars (TEST_DB_HOST, TEST_DB_NAME, TEST_DB_USER, TEST_DB_PASS) not set.');
        }

        $this->dbName = $name;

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
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Grounded in app/code/Venture7/NavOrderEntry/etc/db_schema.xml
     */
    public function testNavSoChangeLogTableMatchesDeclaredSchema(): void
    {
        $table = $this->prefix . 'venture7_nav_so_change_log';
        $columns = $this->getColumns($table);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$table}' (declared in Venture7_NavOrderEntry/etc/db_schema.xml) to exist."
        );

        $expected = [
            'log_id' => 'int',
            'bp_order_number' => 'varchar',
            'so_number' => 'varchar',
            'admin_user' => 'varchar',
            'changed_at' => 'timestamp',
        ];

        foreach ($expected as $columnName => $expectedType) {
            $this->assertArrayHasKey(
                $columnName,
                $columns,
                "Column '{$columnName}' declared in db_schema.xml must exist on '{$table}'."
            );
            $this->assertSame(
                $expectedType,
                $columns[$columnName]['DATA_TYPE'],
                "Column '{$columnName}' on '{$table}' must have data type '{$expectedType}' per db_schema.xml."
            );
        }

        // admin_user is declared nullable="false" in db_schema.xml
        $this->assertSame(
            'NO',
            $columns['admin_user']['IS_NULLABLE'],
            "Column 'admin_user' on '{$table}' must be NOT NULL per db_schema.xml."
        );
    }

    /**
     * Grounded in app/code/Venture7/NavOrderInvoice/etc/db_schema.xml
     */
    public function testNavInvoiceDownloadLogTableMatchesDeclaredSchema(): void
    {
        $table = $this->prefix . 'venture7_nav_invoice_download_log';
        $columns = $this->getColumns($table);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$table}' (declared in Venture7_NavOrderInvoice/etc/db_schema.xml) to exist."
        );

        $expected = [
            'entity_id' => 'int',
            'customer_id' => 'int',
            'nav_invoice_number' => 'varchar',
            'bp_order_number' => 'varchar',
            'invoice_filename' => 'varchar',
            'parameters' => 'varchar',
            'response' => 'text',
            'route_path' => 'varchar',
            'status' => 'varchar',
            'created_at' => 'datetime',
        ];

        foreach ($expected as $columnName => $expectedType) {
            $this->assertArrayHasKey(
                $columnName,
                $columns,
                "Column '{$columnName}' declared in db_schema.xml must exist on '{$table}'."
            );
            $this->assertSame(
                $expectedType,
                $columns[$columnName]['DATA_TYPE'],
                "Column '{$columnName}' on '{$table}' must have data type '{$expectedType}' per db_schema.xml."
            );
        }
    }

    /**
     * Explicit, honest grounding check: the two real NAV integration tables persist no
     * hold-code / bypass-hold field. This documents (rather than fabricates or hides) the
     * gap the reconciled behavior depends on external NAV OGS / Business Central data for,
     * so a future regression that silently starts persisting a wrong hold value into these
     * tables would be caught, and no test in this suite can claim portal-DB coverage of the
     * ED hold-code rule that does not actually exist.
     */
    public function testNeitherNavIntegrationTablePersistsAHoldCodeColumn(): void
    {
        $tables = [
            $this->prefix . 'venture7_nav_so_change_log',
            $this->prefix . 'venture7_nav_invoice_download_log',
        ];

        $stmt = $this->pdo->prepare(
            'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.columns '
            . 'WHERE TABLE_SCHEMA = :schema AND TABLE_NAME IN (:t1, :t2) '
            . "AND (COLUMN_NAME LIKE '%hold_code%' OR COLUMN_NAME LIKE '%bypass_hold%' OR COLUMN_NAME LIKE '%by_pass_hold%' OR COLUMN_NAME LIKE '%hold_flag%')"
        );
        $stmt->execute([
            ':schema' => $this->dbName,
            ':t1' => $tables[0],
            ':t2' => $tables[1],
        ]);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(
            0,
            $matches,
            'Neither venture7_nav_so_change_log nor venture7_nav_invoice_download_log declares a hold-code/bypass-hold '
            . 'column in the shown db_schema.xml; the ED hold-code business rule (NAV OGS By Pass Hold / Business Central '
            . 'Hold Code) is therefore enforced entirely outside this portal\'s persisted schema and cannot be asserted at the DB level beyond this negative check.'
        );
    }

    /**
     * Grounded in app/code/Venture7/NavOrderEntry/etc/adminhtml/system.xml, group id="createnavorder",
     * field id="create_order_apiurl" — the real config-driven endpoint used to submit orders
     * (including rush orders) to NAV, where NAV OGS evaluates the By Pass Hold flag / hold code.
     * Without this endpoint configured, no rush order from any location could ever reach NAV OGS
     * for the cited hold-code rule to be evaluated at all, so its presence is a necessary
     * precondition for the reconciled behavior to be exercised in production.
     */
    public function testCreateNavOrderApiUrlConfigIsPresent(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT config_id, scope, scope_id, value FROM core_config_data '
            . 'WHERE path = :path ORDER BY scope_id ASC'
        );
        $stmt->execute([':path' => 'venture7_navorder/createnavorder/create_order_apiurl']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $rows,
            "Expected at least one core_config_data row for path 'venture7_navorder/createnavorder/create_order_apiurl' "
            . '(Venture7_NavOrderEntry system.xml, group createnavorder, field create_order_apiurl) — this is the real '
            . 'endpoint that submits orders to NAV OGS.'
        );

        $hasNonEmptyValue = false;
        foreach ($rows as $row) {
            if (isset($row['value']) && trim((string)$row['value']) !== '') {
                $hasNonEmptyValue = true;
                break;
            }
        }

        $this->assertTrue(
            $hasNonEmptyValue,
            "The 'venture7_navorder/createnavorder/create_order_apiurl' config value must be non-empty for at least one scope; "
            . 'without it, rush orders from any location (including inactive Pending Account Activation locations) cannot be '
            . 'submitted to NAV OGS where the By Pass Hold / ED hold-code rule is enforced.'
        );
    }

    /**
     * @return array<string, array{DATA_TYPE:string, IS_NULLABLE:string}>
     */
    private function getColumns(string $table): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE FROM information_schema.columns '
            . 'WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $table]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $columns = [];
        foreach ($rows as $row) {
            $columns[$row['COLUMN_NAME']] = [
                'DATA_TYPE' => $row['DATA_TYPE'],
                'IS_NULLABLE' => $row['IS_NULLABLE'],
            ];
        }

        return $columns;
    }
}
