<?php
/**
 * rec_id: REC-0236
 * intent_id: TI-0236
 * decision: no_observation
 * cited OBS ids: none (no matched observations for this behavior)
 *
 * Reconciled expected behavior: The Portal always reflects the current Salesforce
 * values for PO Format and PO Required for Content, both on creation and update.
 *
 * No direct source/schema for the PO Format / PO Required for Content sync flow
 * itself was resolvable. Per the intent's stated precondition ("Salesforce-to-Portal
 * integration (sync/middleware) is active and configured"), this test asserts the
 * observable, groundable prerequisite: the Venture7_Salesforce and
 * Venture7_ContactPortalSalesforce system.xml-declared configuration paths that
 * drive the SF<->Portal sync (credentials + create/update API URLs) must actually
 * be populated in core_config_data. Without these, no field (including PO Format /
 * PO Required for Content) could ever sync between Salesforce and the Portal.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforcePortalSyncConfigTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $tablePrefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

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
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Fetch the value for a given config path at default scope (scope_id = 0),
     * falling back to the most specific row found if multiple scopes exist.
     */
    private function fetchConfigValue(string $path): ?string
    {
        $table = $this->tablePrefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path AND scope = 'default' AND scope_id = 0 LIMIT 1"
        );
        $stmt->execute(['path' => $path]);
        $value = $stmt->fetchColumn();

        if ($value === false) {
            return null;
        }

        return $value;
    }

    public function testSalesforceGeneralCredentialsAreConfigured(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
        }

        $username = $this->fetchConfigValue('v7salesforce/general/username');
        $apiUrl = $this->fetchConfigValue('v7salesforce/general/apiurl');

        $this->assertNotNull(
            $username,
            'Expected config path v7salesforce/general/username to have a stored row in core_config_data; without Salesforce credentials, PO Format/PO Required for Content can never sync from SF to the Portal.'
        );
        $this->assertNotSame(
            '',
            trim((string) $username),
            'Expected v7salesforce/general/username to be non-empty.'
        );

        $this->assertNotNull(
            $apiUrl,
            'Expected config path v7salesforce/general/apiurl (Read Object API URL) to have a stored row in core_config_data.'
        );
        $this->assertNotSame(
            '',
            trim((string) $apiUrl),
            'Expected v7salesforce/general/apiurl to be non-empty.'
        );
    }

    public function testContactBpToSfSyncEndpointsAreConfigured(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
        }

        $createUrl = $this->fetchConfigValue('venture7_navorder/contact_bp_sf/create_url');
        $updateUrl = $this->fetchConfigValue('venture7_navorder/contact_bp_sf/update_url');

        $this->assertNotNull(
            $createUrl,
            'Expected config path venture7_navorder/contact_bp_sf/create_url to have a stored row in core_config_data; this is the endpoint used for the initial Portal creation flow (which must carry PO Format and PO Required for Content from Salesforce).'
        );
        $this->assertNotSame(
            '',
            trim((string) $createUrl),
            'Expected venture7_navorder/contact_bp_sf/create_url to be non-empty.'
        );

        $this->assertNotNull(
            $updateUrl,
            'Expected config path venture7_navorder/contact_bp_sf/update_url to have a stored row in core_config_data; this is the endpoint used for the subsequent update flow that must keep PO Format and PO Required for Content in sync with Salesforce.'
        );
        $this->assertNotSame(
            '',
            trim((string) $updateUrl),
            'Expected venture7_navorder/contact_bp_sf/update_url to be non-empty.'
        );
    }
}
