<?php
/**
 * rec_id: REC-0228
 * intent_id: TI-0228
 * decision: no_observation
 * cited OBS ids: none (no matched_observations; only unrelated INFO-level SF case-priority clusters OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 were reviewed and found irrelevant)
 *
 * Verifies that the Rent/Own field submitted to Salesforce during onboarding
 * (persisted in venture7_bp_sf_contact_log.parameters, per
 * Venture7\ContactPortalSalesforce\etc\db_schema.xml) defaults to 'Own' for
 * Heartland Affiliate submissions and 'Rent' for all other (non-Heartland)
 * affiliate submissions.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceRentOwnFieldDefaultTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $tableName;

    /** @var string */
    private $rentOwnFieldName;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('DB connection env vars (TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS) are not set.');
        }

        if (empty($_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL']) || empty($_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'])) {
            $this->markTestSkipped('TEST_HEARTLAND_AFFILIATE_EMAIL and TEST_NON_HEARTLAND_AFFILIATE_EMAIL must be set to pre-submitted onboarding test accounts.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Unable to connect to test database: ' . $e->getMessage());
        }

        $this->tableName = $prefix . 'venture7_bp_sf_contact_log';
        $this->rentOwnFieldName = $_ENV['TEST_RENT_OWN_FIELD_API_NAME'] ?? 'Rent_Own__c';
    }

    private function fetchLatestLogRowForEmail(string $email): ?array
    {
        $sql = "SELECT entity_id, email, parameters, response, status, created_at "
            . "FROM {$this->tableName} "
            . "WHERE email = :email "
            . "ORDER BY created_at DESC, entity_id DESC "
            . "LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private function extractRentOwnValue(string $parametersRaw): ?string
    {
        $decoded = json_decode($parametersRaw, true);

        if (is_array($decoded)) {
            // Direct key match (case-insensitive) on the configured API field name.
            foreach ($decoded as $key => $value) {
                if (strcasecmp((string) $key, $this->rentOwnFieldName) === 0 && is_scalar($value)) {
                    return (string) $value;
                }
            }
            // Fallback: look for any key containing 'rent' and 'own' semantics.
            foreach ($decoded as $key => $value) {
                if (stripos((string) $key, 'rent') !== false && is_scalar($value)) {
                    return (string) $value;
                }
            }
        }

        // Fallback: raw text search for the configured field name followed by its value.
        if (preg_match('/"' . preg_quote($this->rentOwnFieldName, '/') . '"\s*:\s*"([^"]+)"/i', $parametersRaw, $matches)) {
            return $matches[1];
        }

        return null;
    }

    public function testHeartlandAffiliateOnboardingDefaultsRentOwnFieldToOwn(): void
    {
        $email = $_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL'];
        $row = $this->fetchLatestLogRowForEmail($email);

        $this->assertNotNull(
            $row,
            "Expected a row in {$this->tableName} for Heartland Affiliate onboarding email {$email}, but none was found."
        );

        $this->assertNotEmpty(
            $row['parameters'],
            "Expected non-empty 'parameters' payload logged for Heartland Affiliate onboarding submission."
        );

        $rentOwnValue = $this->extractRentOwnValue($row['parameters']);

        $this->assertNotNull(
            $rentOwnValue,
            "Could not locate Rent/Own field ('{$this->rentOwnFieldName}') in logged parameters for Heartland Affiliate submission."
        );

        $this->assertEqualsIgnoringCase(
            'Own',
            $rentOwnValue,
            "Expected Rent/Own field to default to 'Own' for a Heartland Affiliate onboarding submission, got '{$rentOwnValue}'."
        );
    }

    public function testNonHeartlandAffiliateOnboardingDefaultsRentOwnFieldToRent(): void
    {
        $email = $_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'];
        $row = $this->fetchLatestLogRowForEmail($email);

        $this->assertNotNull(
            $row,
            "Expected a row in {$this->tableName} for non-Heartland Affiliate onboarding email {$email}, but none was found."
        );

        $this->assertNotEmpty(
            $row['parameters'],
            "Expected non-empty 'parameters' payload logged for non-Heartland Affiliate onboarding submission."
        );

        $rentOwnValue = $this->extractRentOwnValue($row['parameters']);

        $this->assertNotNull(
            $rentOwnValue,
            "Could not locate Rent/Own field ('{$this->rentOwnFieldName}') in logged parameters for non-Heartland Affiliate submission."
        );

        $this->assertEqualsIgnoringCase(
            'Rent',
            $rentOwnValue,
            "Expected Rent/Own field to default to 'Rent' for a non-Heartland Affiliate onboarding submission, got '{$rentOwnValue}'."
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
