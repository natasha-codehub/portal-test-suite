<?php
/**
 * rec_id: REC-0226
 * intent_id: TI-0226
 * decision: no_observation
 * cited OBS: (none matched — OBS-1865 is an unrelated NAV ACR sync cluster)
 *
 * The reconciled behavior asserts internal NAV 'By Pass Hold' and Business Central
 * 'Hold Code' values for a rush order placed against an already-active location.
 * Neither field is present in any table (venture7_nav_so_change_log,
 * venture7_nav_invoice_download_log) or system.xml shown for the
 * Venture7\NavOrderEntry / Venture7\NavOrderInvoice modules — those fields live
 * entirely inside the external NAV/Business Central systems and are not
 * observable from the Magento schema we were given. Per grounding rules, we
 * assert the one concrete, schema-backed prerequisite instead of a fabricated
 * internal: the Create Order API endpoint (venture7_navorder/createnavorder/create_order_apiurl)
 * declared in app/code/Venture7/NavOrderEntry/etc/adminhtml/system.xml must be
 * configured, since without this endpoint no rush-order payload — and therefore
 * no By Pass Hold / Hold Code decision — can ever reach NAV/BC.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class NavCreateOrderApiConfigTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $configTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER not set; skipping config db test.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass ?? '',
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test DB: ' . $e->getMessage());
        }

        $this->configTable = $prefix . 'core_config_data';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Asserts the exact config path 'venture7_navorder/createnavorder/create_order_apiurl'
     * (grounded in Venture7\NavOrderEntry\etc\adminhtml\system.xml, group id="createnavorder",
     * field id="create_order_apiurl") is present in core_config_data with a non-empty value.
     * This is the mandatory transport for rush-order Create Order API requests referenced
     * by TI-0226's test_data_hints; without it, the NAV By Pass Hold / BC Hold Code 'ED'
     * business rule for active-location rush orders cannot be exercised at all.
     */
    public function testCreateOrderApiUrlIsConfigured(): void
    {
        $configPath = 'venture7_navorder/createnavorder/create_order_apiurl';

        $sql = "SELECT value FROM {$this->configTable} "
            . "WHERE path = :path AND scope = 'default' AND scope_id = 0 "
            . "ORDER BY config_id DESC LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['path' => $configPath]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected a core_config_data row for path '{$configPath}' (default scope) "
            . "declared by Venture7_NavOrderEntry system.xml group 'createnavorder', field 'create_order_apiurl'."
        );

        $this->assertNotEmpty(
            trim((string) $row['value']),
            "Config path '{$configPath}' must hold a non-empty Create Order API URL; "
            . "without it, rush-order payloads (including active-location By Pass Hold / "
            . "BC Hold Code 'ED' handling) cannot be sent to NAV/Business Central."
        );
    }

    /**
     * Sanity check that the ATLAS API section itself (venture7_navorder) is present in
     * core_config_data at all, confirming the module's config surface used to route
     * Create Order API requests is installed/configured in this environment.
     */
    public function testNavOrderSectionHasAtLeastOneConfiguredPath(): void
    {
        $sql = "SELECT COUNT(*) AS cnt FROM {$this->configTable} WHERE path LIKE 'venture7_navorder/%'";
        $stmt = $this->pdo->query($sql);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertGreaterThan(
            0,
            (int) $row['cnt'],
            "Expected at least one configured path under 'venture7_navorder/%' "
            . "(section declared in Venture7_NavOrderEntry etc/adminhtml/system.xml)."
        );
    }
}
