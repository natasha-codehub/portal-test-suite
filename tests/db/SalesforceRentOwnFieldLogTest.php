<?php
/**
 * rec_id: REC-0233
 * intent_id: TI-0233
 * decision: no_observation
 * cited OBS ids: (none - no matched observations)
 *
 * Verifies the reconciled expected behavior directly against persisted data:
 * the outbound BP-to-Salesforce contact payload logged in
 * venture7_bp_sf_contact_log.parameters must contain Rent_Own__c = 'Own'
 * for a Heartland affiliate account and Rent_Own__c = 'Rent' for a
 * non-Heartland affiliate account.
 *
 * Test data preconditions (per TI-0233): a Heartland affiliate test
 * account and a non-Heartland affiliate test account must already have
 * submitted an onboarding/service request so that a log row exists in
 * venture7_bp_sf_contact_log for each. Their identifying emails are
 * supplied via environment variables; the test is skipped if the
 * required env vars or DB connection details are absent, or if no log
 * row can be found for a given account (rather than failing on
 * connection/setup issues).
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceRentOwnFieldLogTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $tableName;

    protected function setUp(): void
    {
        $required = [
            'TEST_DB_HOST',
            'TEST_DB_NAME',
            'TEST_DB_USER',
            'TEST_DB_PASS',
        ];

        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        if (empty($_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL']) || empty($_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'])) {
            $this->markTestSkipped(
                'TEST_HEARTLAND_AFFILIATE_EMAIL and TEST_NON_HEARTLAND_AFFILIATE_EMAIL must be set to identify prepared test accounts.'
            );
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->tableName = $prefix . 'venture7_bp_sf_contact_log';

        try {
            $dsn = sprintf(
                'mysql:host=%s;dbname=%s;charset=utf8mb4',
                $_ENV['TEST_DB_HOST'],
                $_ENV['TEST_DB_NAME']
            );
            $this->pdo = new PDO($dsn, $_ENV['TEST_DB_USER'], $_ENV['TEST_DB_PASS'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Fetch the most recent log row's parameters payload for a given email.
     *
     * @param string $email
     * @return array|null decoded JSON parameters, or null if no row found
     */
    private function fetchLatestParameters(string $email): ?array
    {
        $sql = "SELECT parameters FROM {$this->tableName} WHERE email = :email ORDER BY created_at DESC, entity_id DESC LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || $row['parameters'] === null) {
            return null;
        }

        $decoded = json_decode($row['parameters'], true);

        return is_array($decoded) ? $decoded : null;
    }

    public function testHeartlandAffiliateRentOwnFieldIsOwn(): void
    {
        $email = $_ENV['TEST_HEARTLAND_AFFILIATE_EMAIL'];
        $parameters = $this->fetchLatestParameters($email);

        if ($parameters === null) {
            $this->markTestSkipped(
                "No venture7_bp_sf_contact_log row with decodable JSON parameters found for Heartland affiliate email {$email}."
            );
        }

        $this->assertArrayHasKey(
            'Rent_Own__c',
            $parameters,
            'Outbound Salesforce payload is missing the Rent_Own__c field for the Heartland affiliate account.'
        );

        $this->assertSame(
            'Own',
            $parameters['Rent_Own__c'],
            'Rent_Own__c must be "Own" for a Heartland affiliate account.'
        );
    }

    public function testNonHeartlandAffiliateRentOwnFieldIsRent(): void
    {
        $email = $_ENV['TEST_NON_HEARTLAND_AFFILIATE_EMAIL'];
        $parameters = $this->fetchLatestParameters($email);

        if ($parameters === null) {
            $this->markTestSkipped(
                "No venture7_bp_sf_contact_log row with decodable JSON parameters found for non-Heartland affiliate email {$email}."
            );
        }

        $this->assertArrayHasKey(
            'Rent_Own__c',
            $parameters,
            'Outbound Salesforce payload is missing the Rent_Own__c field for the non-Heartland affiliate account.'
        );

        $this->assertSame(
            'Rent',
            $parameters['Rent_Own__c'],
            'Rent_Own__c must be "Rent" for a non-Heartland affiliate account.'
        );
    }
}
