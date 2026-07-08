<?php
/**
 * rec_id: REC-0130
 * intent_id: TI-0130
 * decision: no_observation
 * cited_obs_ids: []
 *
 * Reconciled behavior (TI-0130 / REC-0130): Submitting the Portal onboarding form triggers creation of a
 * Salesforce Case, Parent + Location accounts, Contact, AccountContactRelation records, and a CSJ record.
 * No log observations matched this specific flow (decision = no_observation), so this test asserts the
 * concrete, source-grounded Magento-side infrastructure that underlies and is a precondition for that
 * sync chain: the Venture7_ContactPortalSalesforce audit-log table shape (db_schema.xml) and the
 * Salesforce integration config endpoints (system.xml paths) being present/configured — rather than
 * fabricating unverifiable Salesforce-internal object assertions.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class PortalOnboardingSalesforceSyncTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $dbName;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $this->dbName = $dbName;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass ?? ''
            );
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Asserts the BP-to-SF contact/onboarding audit log table declared in
     * Venture7\ContactPortalSalesforce\etc\db_schema.xml exists with the columns
     * required to record the outcome of a Portal onboarding -> Salesforce sync attempt
     * (customer_id, email, firstname, lastname, parameters, response, api_url, action_type, status, created_at).
     */
    public function testBpToSfContactLogTableShapeExists(): void
    {
        $table = $this->prefix . 'venture7_bp_sf_contact_log';

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$table}' (declared in Venture7_ContactPortalSalesforce db_schema.xml) to exist so onboarding-to-Salesforce sync attempts can be audited."
        );

        $expectedColumns = [
            'entity_id',
            'customer_id',
            'email',
            'firstname',
            'lastname',
            'parameters',
            'response',
            'api_url',
            'action_type',
            'status',
            'created_at',
        ];

        foreach ($expectedColumns as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on '{$table}' to support logging the Portal onboarding -> Salesforce Contact sync outcome."
            );
        }
    }

    /**
     * Asserts the Salesforce read-object API endpoint (Venture7\Salesforce\etc\adminhtml\system.xml,
     * path v7salesforce/general/apiurl) is configured, confirming the Salesforce integration precondition
     * ('Salesforce integration is configured and active for the environment under test') holds.
     */
    public function testSalesforceGeneralApiUrlIsConfigured(): void
    {
        $value = $this->fetchDefaultConfigValue('v7salesforce/general/apiurl');

        $this->assertNotNull(
            $value,
            "Expected core_config_data to contain a value for path 'v7salesforce/general/apiurl' (Venture7_Salesforce system.xml), confirming the Salesforce integration is configured."
        );
        $this->assertNotSame(
            '',
            trim((string) $value),
            "Expected 'v7salesforce/general/apiurl' to be a non-empty endpoint so the onboarding sync chain can reach Salesforce."
        );
    }

    /**
     * Asserts the Portal-to-Salesforce Case/Contact create endpoint (Venture7\ContactPortalSalesforce\etc\adminhtml\system.xml,
     * path venture7_navorder/contact_bp_sf/create_url) is configured, which is the concrete endpoint the
     * onboarding form submission uses to trigger creation of the Salesforce Case/Contact chain.
     */
    public function testContactBpToSfCreateUrlIsConfigured(): void
    {
        $value = $this->fetchDefaultConfigValue('venture7_navorder/contact_bp_sf/create_url');

        $this->assertNotNull(
            $value,
            "Expected core_config_data to contain a value for path 'venture7_navorder/contact_bp_sf/create_url' (Venture7_ContactPortalSalesforce system.xml), confirming the Portal onboarding -> Salesforce create endpoint is configured."
        );
        $this->assertNotSame(
            '',
            trim((string) $value),
            "Expected 'venture7_navorder/contact_bp_sf/create_url' to be a non-empty endpoint so the onboarding form can trigger Salesforce Case/Contact creation."
        );
    }

    private function fetchDefaultConfigValue(string $path)
    {
        $table = $this->prefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path AND scope = 'default' ORDER BY config_id DESC LIMIT 1"
        );
        $stmt->execute([':path' => $path]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $row['value'] : null;
    }
}
