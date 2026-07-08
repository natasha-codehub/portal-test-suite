<?php
/**
 * rec_id: REC-0321
 * intent_id: TI-0321
 * decision: no_observation
 * cited OBS: none (OBS-0028 explicitly excluded as unrelated outbound Braintree SSL error)
 *
 * Behavior under test: All checkout pages (cart, shipping, payment, order review) must be
 * served exclusively over HTTPS, with plain HTTP requests redirected to HTTPS, and no
 * mixed-content resources. This is controlled by the Magento web/secure/* configuration
 * (Stores > Configuration > Web > Base URLs (Secure)). Legacy API v2019-05 calls initiated
 * from checkout inherit the same secure base URL.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class CheckoutHttpsEnforcedConfigTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $configTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        $this->configTable = $prefix . 'core_config_data';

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
     * Fetch the effective config value for a path, preferring the most specific scope
     * (store/website) but falling back to default scope, matching Magento's config
     * resolution precedence for scalar comparison purposes in this read-only test.
     */
    private function fetchConfigValue(string $path): ?string
    {
        $stmt = $this->pdo->prepare(
            "SELECT `value`, `scope`, `scope_id` FROM `{$this->configTable}` " .
            "WHERE `path` = :path ORDER BY FIELD(`scope`, 'stores', 'websites', 'default') ASC LIMIT 1"
        );
        $stmt->execute(['path' => $path]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $row['value'] : null;
    }

    public function testSecureBaseUrlIsHttps(): void
    {
        $value = $this->fetchConfigValue('web/secure/base_url');

        $this->assertNotNull(
            $value,
            "Expected config path 'web/secure/base_url' to be present in {$this->configTable}; " .
            "without it Magento cannot serve checkout pages over HTTPS."
        );

        $this->assertStringStartsWith(
            'https://',
            $value,
            "Config path 'web/secure/base_url' must be an https:// URL so that checkout " .
            "(cart, shipping, payment, order review) is served exclusively over HTTPS."
        );
    }

    public function testUseSecureUrlsInFrontendIsEnabled(): void
    {
        $value = $this->fetchConfigValue('web/secure/use_in_frontend');

        $this->assertNotNull(
            $value,
            "Expected config path 'web/secure/use_in_frontend' to be present in {$this->configTable}."
        );

        $this->assertSame(
            '1',
            $value,
            "Config path 'web/secure/use_in_frontend' must be enabled ('1') so that all storefront " .
            "checkout URLs (cart, shipping, payment, order review) resolve to the HTTPS base URL, " .
            "preventing plain-HTTP checkout access and mixed-content resources."
        );
    }

    public function testUnsecureAndSecureBaseUrlsDoNotMismatchScheme(): void
    {
        $secure = $this->fetchConfigValue('web/secure/base_url');
        $unsecure = $this->fetchConfigValue('web/unsecure/base_url');

        if ($secure === null || $unsecure === null) {
            $this->markTestSkipped('web/secure/base_url or web/unsecure/base_url not configured.');
            return;
        }

        // The unsecure base URL is legitimately http://, but it must never itself declare
        // an https scheme pointing at a different/stale host than the secure base URL,
        // which would indicate a broken or partial HTTPS migration causing mixed content.
        $secureHost = parse_url($secure, PHP_URL_HOST);
        $unsecureHost = parse_url($unsecure, PHP_URL_HOST);

        $this->assertSame(
            $secureHost,
            $unsecureHost,
            'web/secure/base_url and web/unsecure/base_url must reference the same host so that ' .
            'redirect-to-HTTPS behavior and Legacy API v2019-05 endpoint resolution remain consistent.'
        );
    }
}
