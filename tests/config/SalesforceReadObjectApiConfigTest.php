<?php
/**
 * rec_id: REC-0029
 * intent_id: TI-0029
 * decision: no_observation
 * cited OBS ids: (none - matched_observations empty; OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 were considered and excluded as unrelated Salesforce Case priority logs)
 *
 * Rationale: The reconciled behavior concerns the NAV ID field on a Salesforce Account
 * record being populated from Microsoft Dynamics Business Central. That field/value lives
 * entirely inside Salesforce/BC and is not represented anywhere in the Magento portal's
 * database or Monolog output. The only Magento-native, groundable artifact touching this
 * data flow is the Venture7_Salesforce 'Read Object API URL' integration config
 * (system.xml path v7salesforce/general/*), which the portal uses to read Salesforce
 * Account objects (including BC-sourced fields such as NAV ID). This test asserts that
 * integration is actually configured (present, non-blank, non-placeholder) rather than
 * fabricating an assertion about Salesforce/BC internals we were not shown.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceReadObjectApiConfigTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $tablePrefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $db   = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$db || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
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
     * Fetches the value for a given config path at default scope (scope_id = 0).
     */
    private function fetchDefaultScopeValue(string $path): ?string
    {
        $table = $this->tablePrefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path AND scope = 'default' AND scope_id = 0 LIMIT 1"
        );
        $stmt->execute(['path' => $path]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row['value'] ?? null;
    }

    /**
     * Asserts the Salesforce 'Read Object API URL' config path (v7salesforce/general/apiurl)
     * is present and configured with a real, non-placeholder value at default scope.
     */
    public function testSalesforceReadObjectApiUrlIsConfigured(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('Database connection unavailable.');
        }

        $path = 'v7salesforce/general/apiurl';
        $value = $this->fetchDefaultScopeValue($path);

        $this->assertNotNull(
            $value,
            "Expected config path '{$path}' to exist in core_config_data (default scope) so the Salesforce Account/NAV ID integration can function."
        );

        $trimmed = trim((string) $value);

        $this->assertNotSame('', $trimmed, "Config path '{$path}' must not be blank.");
        $this->assertNotEquals(
            strtolower($trimmed),
            'placeholder',
            "Config path '{$path}' must not contain a placeholder value."
        );
        $this->assertMatchesRegularExpression(
            '#^https?://#i',
            $trimmed,
            "Config path '{$path}' is expected to hold a real API URL (http/https), not a locally generated or dummy value."
        );
    }

    /**
     * Asserts the Salesforce integration username (v7salesforce/general/username) needed
     * to authenticate the Read Object API call is present and non-blank.
     */
    public function testSalesforceGeneralUsernameIsConfigured(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('Database connection unavailable.');
        }

        $path = 'v7salesforce/general/username';
        $value = $this->fetchDefaultScopeValue($path);

        $this->assertNotNull(
            $value,
            "Expected config path '{$path}' to exist in core_config_data (default scope)."
        );

        $this->assertNotSame(
            '',
            trim((string) $value),
            "Config path '{$path}' must not be blank -- without valid credentials the Account/NAV ID read integration cannot be exercised."
        );
    }
}
