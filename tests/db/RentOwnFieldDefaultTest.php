<?php
/**
 * rec_id: REC-0229
 * intent_id: TI-0229
 * decision: no_observation
 * cited OBS: none (no matched observations; asserting reconciled spec behavior directly)
 *
 * Verifies that the Rent/Own field logged in the Venture7 BP-to-Salesforce contact log
 * (venture7_bp_sf_contact_log.parameters) defaults to 'Own' for Heartland Affiliate
 * Request Service submissions and 'Rent' for all other affiliate submissions.
 *
 * Requires test fixtures to have already been seeded (per TI-0229 preconditions):
 * a Heartland Affiliate account and at least one non-Heartland affiliate account must
 * each have submitted the Request Service form at least once prior to running this test,
 * identified via TEST_HEARTLAND_AFFILIATE_EMAIL and TEST_OTHER_AFFILIATE_EMAIL.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class RentOwnFieldDefaultTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $logTable;

    protected function setUp(): void
    {
        $host   = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user   = $_ENV['TEST_DB_USER'] ?? null;
        $pass   = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        if (empty($_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL']) || empty($_ENV['TEST_OTHER_AFFILIATE_EMAIL'])) {
            $this->markTestSkipped(
                'TEST_HEARTLAND_AFFILIATE_EMAIL and/or TEST_OTHER_AFFILIATE_EMAIL are not set; ' .
                'seeded affiliate test data required for this behavior is unavailable.'
            );
        }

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

        $this->logTable = $prefix . 'venture7_bp_sf_contact_log';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Fetch the most recent logged Salesforce payload for a given email and
     * extract the Rent/Own value from the JSON 'parameters' column.
     */
    private function fetchLatestRentOwnValue(string $email): ?string
    {
        $sql = "SELECT parameters FROM {$this->logTable} WHERE email = :email "
             . "ORDER BY created_at DESC, entity_id DESC LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || empty($row['parameters'])) {
            return null;
        }

        $decoded = json_decode($row['parameters'], true);

        if (is_array($decoded)) {
            foreach ($decoded as $key => $value) {
                if (stripos((string)$key, 'rent') !== false && stripos((string)$key, 'own') !== false) {
                    return is_string($value) ? $value : null;
                }
            }
        }

        // Fall back to a raw substring search in case the payload is a flat string
        // rather than a nested structure the json_decode pass above could walk.
        if (preg_match('/"[^"]*rent[_\\s]*own[^"]*"\s*:\s*"(Own|Rent)"/i', (string)$row['parameters'], $m)) {
            return $m[1];
        }

        return null;
    }

    public function testHeartlandAffiliateDefaultsRentOwnToOwn(): void
    {
        $email = $_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL'];

        $value = $this->fetchLatestRentOwnValue($email);

        $this->assertNotNull(
            $value,
            "Expected a logged Salesforce payload for Heartland affiliate email {$email} " .
            "in table {$this->logTable} containing a Rent/Own field value, but none was found."
        );

        $this->assertSame(
            'Own',
            $value,
            'Rent/Own field for a Heartland Affiliate Request Service submission must default to "Own".'
        );
    }

    public function testNonHeartlandAffiliateDefaultsRentOwnToRent(): void
    {
        $email = $_ENV['TEST_OTHER_AFFILIATE_EMAIL'];

        $value = $this->fetchLatestRentOwnValue($email);

        $this->assertNotNull(
            $value,
            "Expected a logged Salesforce payload for non-Heartland affiliate email {$email} " .
            "in table {$this->logTable} containing a Rent/Own field value, but none was found."
        );

        $this->assertSame(
            'Rent',
            $value,
            'Rent/Own field for a non-Heartland affiliate Request Service submission must default to "Rent".'
        );
    }
}
