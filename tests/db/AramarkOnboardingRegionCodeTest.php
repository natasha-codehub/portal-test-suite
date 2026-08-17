<?php

namespace Sentinel\Tests\Db;

/**
 * rec_id: REC-0095
 * intent_id: TI-0095
 * decision: behavior_regressed
 * Cited observations: OBS-4137
 *
 * OBS-4137: CRITICAL 'Undefined array key "region_code"' warning thrown 4x on 2026-08-05
 * from Venture7/BusinessAccount/Model/CaseLookup.php while building the Salesforce case
 * payload (state -> region_code -> price profile). That payload is persisted verbatim into
 * venture7_onboarding_log.postfields (see Venture7/BusinessAccount/etc/db_schema.xml).
 *
 * This test asserts the persisted Aramark onboarding payload always carries a well-formed
 * region_code (state code), directly catching the regression where region_code can be
 * undefined/missing, which would break ARAMKNYC/ARAMKNE/ARAMKCTL/ARAMKS/ARAMKW price-profile
 * assignment.
 */
class AramarkOnboardingRegionCodeTest extends \PHPUnit\Framework\TestCase
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER not set in environment.');
        }

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->table = $prefix . 'venture7_onboarding_log';
    }

    public function testAramarkOnboardingPayloadHasWellFormedRegionCode(): void
    {
        $sql = "SELECT log_id, postfields, affiliate_type, created_at
                FROM {$this->table}
                WHERE affiliate_type = :affiliate_type
                ORDER BY created_at DESC
                LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['affiliate_type' => 'aramark']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            $this->markTestSkipped('No Aramark onboarding_log rows found; cannot assert region_code payload shape.');
        }

        $this->assertArrayHasKey(
            'postfields',
            $row,
            "venture7_onboarding_log.postfields column must exist per db_schema.xml."
        );
        $this->assertNotEmpty(
            $row['postfields'],
            "Persisted Salesforce case payload (postfields) for log_id={$row['log_id']} must not be empty."
        );

        $payload = json_decode($row['postfields'], true);
        $this->assertIsArray(
            $payload,
            "postfields for log_id={$row['log_id']} must decode to a valid JSON object/array."
        );

        // Directly catches OBS-4137: region_code must never be an undefined/missing array key.
        $this->assertArrayHasKey(
            'region_code',
            $payload,
            "Regression check (OBS-4137): 'region_code' key must be present in the persisted Salesforce "
            . "case payload for log_id={$row['log_id']}; CaseLookup.php must not silently omit it."
        );

        $regionCode = $payload['region_code'];

        $this->assertNotEmpty(
            $regionCode,
            "region_code for log_id={$row['log_id']} must not be empty/undefined; an empty region_code "
            . "would break state-code-to-price-profile mapping (ARAMKCTL/ARAMKNE/ARAMKNYC/ARAMKS/ARAMKW)."
        );

        $this->assertMatchesRegularExpression(
            '/^[A-Z]{2}$/',
            (string)$regionCode,
            "region_code '{$regionCode}' for log_id={$row['log_id']} must be a 2-letter state code "
            . "(state sent as state code, not full state name), per TI-0095 spec."
        );

        // If the state is NY, verify the payload carries enough information to distinguish
        // ARAMKNYC (NY + New York/NYC city) from ARAMKNE (NY only), i.e. a city field must be present.
        if ($regionCode === 'NY') {
            $this->assertArrayHasKey(
                'city',
                $payload,
                "For region_code=NY (log_id={$row['log_id']}), payload must include a 'city' field so "
                . "CaseLookup.php can correctly select ARAMKNYC (NY + New York/NYC) vs ARAMKNE (NY only)."
            );
        }
    }
}
