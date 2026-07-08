<?php
/**
 * rec_id: REC-0028
 * intent_id: TI-0028
 * decision: no_observation
 * cited OBS: none (no matched observations; SF Account creation flow occurs entirely in Salesforce, outside Magento log surface)
 *
 * The reconciled behavior (Parent + Location account creation and hierarchy linking in Salesforce)
 * is not directly testable from the Magento portal, since account creation happens natively in
 * Salesforce. The only Magento-native, source-grounded assertion available is that the
 * Venture7_Salesforce integration config (app/code/Venture7/Salesforce/etc/adminhtml/system.xml,
 * section v7salesforce/general) is populated -- this is the precondition stated in the intent
 * ('Salesforce-to-Magento integration is active and configured') that must hold for the created
 * accounts to be 'available for downstream sync to the Magento B2B portal for company/account
 * onboarding'.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceAccountSyncIntegrationConfigTest extends TestCase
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

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass ?? '',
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
     * Fetch a config value from core_config_data for the given path, default scope.
     */
    private function fetchConfigValue(string $path): ?string
    {
        $table = $this->tablePrefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path AND scope = 'default' AND scope_id = 0 LIMIT 1"
        );
        $stmt->bindValue(':path', $path);
        $stmt->execute();

        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $row['value'] : null;
    }

    /**
     * Config path asserted: v7salesforce/general/username
     * Declared in app/code/Venture7/Salesforce/etc/adminhtml/system.xml
     * (section v7salesforce, group general, field username).
     */
    public function testSalesforceUsernameConfiguredForAccountSync(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection not available.');
        }

        $value = $this->fetchConfigValue('v7salesforce/general/username');

        $this->assertNotNull(
            $value,
            'Expected core_config_data to contain a row for path v7salesforce/general/username ' .
            '(Venture7_Salesforce system.xml) so the Salesforce integration used to sync newly ' .
            'created Parent/Location accounts to the Magento B2B portal is configured.'
        );
        $this->assertNotSame(
            '',
            trim((string) $value),
            'Expected v7salesforce/general/username to be a non-empty value, confirming the ' .
            'Salesforce-to-Magento integration is active per the intent preconditions.'
        );
    }

    /**
     * Config path asserted: v7salesforce/general/apiurl
     * Declared in app/code/Venture7/Salesforce/etc/adminhtml/system.xml
     * (section v7salesforce, group general, field apiurl - 'Read Object API URL').
     */
    public function testSalesforceApiUrlConfiguredForDownstreamAccountSync(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection not available.');
        }

        $value = $this->fetchConfigValue('v7salesforce/general/apiurl');

        $this->assertNotNull(
            $value,
            'Expected core_config_data to contain a row for path v7salesforce/general/apiurl ' .
            '(Venture7_Salesforce system.xml) so that Parent/Location accounts created in ' .
            'Salesforce are reachable for downstream sync into the Magento B2B portal.'
        );
        $this->assertNotSame(
            '',
            trim((string) $value),
            'Expected v7salesforce/general/apiurl to be a non-empty API endpoint, confirming ' .
            'the read-object integration needed for company/account onboarding sync is configured.'
        );
    }
}
