<?php
namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0231
 * intent_id: TI-0231
 * decision: no_observation
 * cited OBS: (none - no matched observations; grounded solely in real schema)
 *
 * Verifies that the Rent/Own value actually persisted in the BP->Salesforce
 * contact sync log (venture7_bp_sf_contact_log.parameters, per
 * app/code/Venture7/ContactPortalSalesforce/etc/db_schema.xml) matches the
 * expected mapping: Heartland Affiliate accounts sync 'Own', all other
 * affiliates sync 'Rent'.
 */
class RentOwnSalesforceLogTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Missing required env var: {$var}");
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $db   = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'];
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $this->table = $prefix . 'venture7_bp_sf_contact_log';

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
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
     * Recursively flattens a decoded JSON structure and returns all scalar
     * leaf values as strings, for a needle-agnostic search of the field
     * value without assuming an exact Salesforce field/key name.
     *
     * @param mixed $data
     * @return string[]
     */
    private function flattenScalarValues($data): array
    {
        $values = [];

        if (is_array($data)) {
            foreach ($data as $item) {
                $values = array_merge($values, $this->flattenScalarValues($item));
            }
        } elseif (is_scalar($data)) {
            $values[] = (string)$data;
        }

        return $values;
    }

    private function fetchLatestLogRowForEmail(string $email): ?array
    {
        $sql = "SELECT email, parameters, status, action_type, created_at "
             . "FROM {$this->table} WHERE email = :email "
             . "ORDER BY created_at DESC LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $row : null;
    }

    private function assertRentOwnValuePresent(array $row, string $expectedValue, string $accountLabel): void
    {
        $this->assertNotEmpty(
            $row['parameters'],
            "Expected a non-empty synced 'parameters' payload for the {$accountLabel} account log row."
        );

        $decoded = json_decode($row['parameters'], true);

        $this->assertNotNull(
            $decoded,
            "Expected 'parameters' column for the {$accountLabel} account to contain valid JSON, got: " . $row['parameters']
        );

        $leafValues = $this->flattenScalarValues($decoded);
        $normalized = array_map('strtolower', $leafValues);

        $this->assertContains(
            strtolower($expectedValue),
            $normalized,
            "Expected the synced Salesforce payload for the {$accountLabel} account to contain a Rent/Own value of '{$expectedValue}', but none of the synced field values matched. Payload values: " . implode(', ', $leafValues)
        );
    }

    public function testHeartlandAffiliateRentOwnFieldSyncsAsOwn(): void
    {
        if (empty($_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL'])) {
            $this->markTestSkipped('Missing required env var: TEST_HEARTLAND_AFFILIATE_EMAIL');
        }

        $email = $_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL'];
        $row = $this->fetchLatestLogRowForEmail($email);

        $this->assertNotNull(
            $row,
            "Expected at least one row in {$this->table} for Heartland Affiliate email '{$email}' following onboarding submission."
        );

        $this->assertRentOwnValuePresent($row, 'Own', 'Heartland Affiliate');
    }

    public function testNonHeartlandAffiliateRentOwnFieldSyncsAsRent(): void
    {
        if (empty($_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'])) {
            $this->markTestSkipped('Missing required env var: TEST_NON_HEARTLAND_AFFILIATE_EMAIL');
        }

        $email = $_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'];
        $row = $this->fetchLatestLogRowForEmail($email);

        $this->assertNotNull(
            $row,
            "Expected at least one row in {$this->table} for non-Heartland affiliate email '{$email}' following onboarding submission."
        );

        $this->assertRentOwnValuePresent($row, 'Rent', 'non-Heartland affiliate');
    }
}
