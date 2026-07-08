<?php
/**
 * rec_id: REC-0230
 * intent_id: TI-0230
 * decision: no_observation
 * cited OBS ids: (none matched - OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 considered and excluded as unrelated INFO-level case-priority updates)
 *
 * Verifies (against real schema table venture7_bp_sf_contact_log declared in
 * app/code/Venture7/ContactPortalSalesforce/etc/db_schema.xml, populated by the
 * BP-to-SF submission pipeline surfaced in
 * app/code/Venture7/ContactPortalSalesforce/Controller/Adminhtml/Log/Index.php)
 * that a Request Service for a new location submission logs an outbound
 * payload whose Rent/Own field is 'Own' for a Heartland Affiliate account and
 * 'Rent' for any other affiliate account.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class RentOwnFieldSalesforceLogTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    private $table;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $db   = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'];
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $this->table = $prefix . 'venture7_bp_sf_contact_log';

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
     * Recursively search a decoded JSON payload for the first key that
     * references the Rent/Own field (case-insensitive match on 'rent' or
     * 'own') and return its value.
     *
     * @param array $data
     * @return string|null
     */
    private function findRentOwnValue(array $data): ?string
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $found = $this->findRentOwnValue($value);
                if ($found !== null) {
                    return $found;
                }
            } elseif (is_string($key) && (stripos($key, 'rent') !== false || stripos($key, 'own') !== false)) {
                return is_string($value) ? $value : null;
            }
        }

        return null;
    }

    private function fetchLatestParameters(string $email): ?string
    {
        $sql = "SELECT parameters FROM {$this->table} WHERE email = :email ORDER BY created_at DESC LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row['parameters'] ?? null;
    }

    public function testHeartlandAffiliateSubmissionLogsOwnRentOwnValue(): void
    {
        if (empty($_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL'])) {
            $this->markTestSkipped('TEST_HEARTLAND_AFFILIATE_EMAIL env var is not set.');
        }

        $email = $_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL'];
        $parameters = $this->fetchLatestParameters($email);

        $this->assertNotNull(
            $parameters,
            "Expected a logged BP-to-SF submission row in {$this->table} for Heartland Affiliate account {$email}, none found."
        );

        $decoded = json_decode($parameters, true);
        $this->assertIsArray(
            $decoded,
            'Expected the logged parameters payload to be valid JSON.'
        );

        $rentOwnValue = $this->findRentOwnValue($decoded);

        $this->assertNotNull(
            $rentOwnValue,
            'Expected a Rent/Own field to be present in the logged outbound Salesforce case payload.'
        );

        $this->assertSame(
            'Own',
            $rentOwnValue,
            'Expected Rent/Own field to be "Own" for a Heartland Affiliate submission.'
        );
    }

    public function testNonHeartlandAffiliateSubmissionLogsRentRentOwnValue(): void
    {
        if (empty($_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'])) {
            $this->markTestSkipped('TEST_NON_HEARTLAND_AFFILIATE_EMAIL env var is not set.');
        }

        $email = $_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'];
        $parameters = $this->fetchLatestParameters($email);

        $this->assertNotNull(
            $parameters,
            "Expected a logged BP-to-SF submission row in {$this->table} for non-Heartland affiliate account {$email}, none found."
        );

        $decoded = json_decode($parameters, true);
        $this->assertIsArray(
            $decoded,
            'Expected the logged parameters payload to be valid JSON.'
        );

        $rentOwnValue = $this->findRentOwnValue($decoded);

        $this->assertNotNull(
            $rentOwnValue,
            'Expected a Rent/Own field to be present in the logged outbound Salesforce case payload.'
        );

        $this->assertSame(
            'Rent',
            $rentOwnValue,
            'Expected Rent/Own field to be "Rent" for a non-Heartland affiliate submission.'
        );
    }
}
