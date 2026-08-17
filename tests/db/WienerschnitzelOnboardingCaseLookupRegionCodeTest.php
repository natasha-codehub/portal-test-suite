<?php

declare(strict_types=1);

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0086
 * intent_id: TI-0086
 * decision: behavior_regressed
 * cited observations: OBS-4137
 *
 * OBS-4137 reported: Warning: Undefined array key "region_code" in
 * app/code/Venture7/BusinessAccount/Model/CaseLookup.php on line 179 (4x, 2026-08-05).
 * This indicates the payload persisted for the Wienerschnitzel onboarding /
 * Salesforce case-creation flow (venture7_onboarding_log.postfields) is missing
 * the region_code field. This test asserts the reconciled/correct behavior:
 * the persisted case-lookup payload for a Wienerschnitzel-affiliate onboarding
 * MUST include a fully-populated, non-empty region_code, so this test will FAIL
 * against the regressed system that produces incomplete payloads.
 */
final class WienerschnitzelOnboardingCaseLookupRegionCodeTest extends TestCase
{
    private ?\PDO $pdo = null;
    private string $table = 'venture7_onboarding_log';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$name || !$user || $pass === null || !$email) {
            $this->markTestSkipped('Required TEST_DB_* / TEST_PRIMARY_USER_EMAIL env vars are not set.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->table = $prefix . 'venture7_onboarding_log';

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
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

    public function testOnboardingLogTableExists(): void
    {
        $schemaStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $schemaStmt->execute([$this->table]);
        $row = $schemaStmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'Failed to query information_schema.tables.');
        $this->assertSame(
            '1',
            (string) $row['cnt'],
            sprintf('Expected table "%s" (declared by Venture7/BusinessAccount/etc/db_schema.xml) to exist.', $this->table)
        );
    }

    public function testWienerschnitzelCaseLookupPayloadIncludesRegionCode(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $stmt = $this->pdo->prepare(
            "SELECT log_id, affiliate_type, customer_email, postfields 
             FROM {$this->table}
             WHERE customer_email = :email
               AND affiliate_type = :affiliate
             ORDER BY log_id DESC
             LIMIT 1"
        );
        $stmt->execute([
            ':email' => $email,
            ':affiliate' => 'wienerschnitzel',
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            sprintf(
                'Expected an onboarding log row in "%s" for customer "%s" with affiliate_type="wienerschnitzel".',
                $this->table,
                $email
            )
        );

        $this->assertArrayHasKey('postfields', $row);
        $this->assertNotEmpty(
            $row['postfields'],
            'Expected postfields column (case-lookup payload) to be populated for the onboarding log row.'
        );

        $payload = json_decode((string) $row['postfields'], true);

        $this->assertIsArray(
            $payload,
            'Expected postfields to decode into a valid JSON array/object representing the case-lookup payload.'
        );

        $this->assertArrayHasKey(
            'region_code',
            $payload,
            'Regression check for OBS-4137: case-lookup payload is missing the "region_code" key, ' .
            'which caused "Undefined array key region_code" warnings in Venture7\\BusinessAccount\\Model\\CaseLookup.php.'
        );

        $this->assertNotEmpty(
            $payload['region_code'],
            'Regression check for OBS-4137: "region_code" is present but empty in the persisted case-lookup payload; ' .
            'it must be correctly populated for Salesforce case creation (SOP "Implementation of Service", Owner "Bottler Setups").'
        );
    }
}
