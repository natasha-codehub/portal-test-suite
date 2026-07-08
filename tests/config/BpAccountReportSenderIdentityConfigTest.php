<?php
/**
 * rec_id: REC-0104
 * intent_id: TI-0104
 * decision: behavior_regressed
 * cited observations: OBS-0016
 *
 * OBS-0016 recorded a SendGrid 550 rejection: "The from address does not match a
 * verified Sender Identity. Mail cannot be sent until this error is resolved."
 * This would silently block the BP Account Report onboarding email. This test
 * asserts the underlying store configuration that governs (a) whether the
 * BP Account Report dispatch is enabled, (b) the recipient config for the
 * account report notification, and (c) the transactional 'from' sender
 * identity is configured to a well-formed, non-placeholder address consistent
 * with a verified SendGrid Sender Identity.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class BpAccountReportSenderIdentityConfigTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $tablePrefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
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
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    private function getConfigValue(string $path): ?string
    {
        $table = $this->tablePrefix . 'core_config_data';
        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path ORDER BY scope_id ASC LIMIT 1"
        );
        $stmt->execute(['path' => $path]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['value'] : null;
    }

    /**
     * Guards the reconciled expectation that the onboarding flow's BP Account
     * Report dispatch is actually enabled at the config level
     * (path: v7businessaccount/general/is_send_email).
     */
    public function testBpAccountReportEmailDispatchIsEnabled(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection unavailable.');
        }

        $value = $this->getConfigValue('v7businessaccount/general/is_send_email');

        $this->assertNotNull(
            $value,
            "Config path 'v7businessaccount/general/is_send_email' is not set; BP Account Report emails cannot be dispatched."
        );
        $this->assertEquals(
            '1',
            (string)$value,
            "Config path 'v7businessaccount/general/is_send_email' must be enabled (1) for the BP Account Report email to be sent after onboarding activation."
        );
    }

    /**
     * Guards that a recipient/notification address is configured for the
     * BP Account Report flow (path: v7businessaccount/general/email).
     */
    public function testBpAccountReportRecipientConfigIsPresent(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection unavailable.');
        }

        $value = $this->getConfigValue('v7businessaccount/general/email');

        $this->assertNotNull(
            $value,
            "Config path 'v7businessaccount/general/email' must be set so the BP Account Report notification has a destination."
        );
        $this->assertNotSame(
            '',
            trim((string)$value),
            "Config path 'v7businessaccount/general/email' must not be an empty string."
        );
    }

    /**
     * Directly targets OBS-0016's cited bug: the transactional 'from' sender
     * identity used to dispatch platform emails (including BP Account Report)
     * must be a well-formed, non-placeholder address -- a proxy for a
     * verified SendGrid Sender Identity being configured. An empty,
     * malformed, or default-placeholder value here is consistent with the
     * SendGrid 550 'from address does not match a verified Sender Identity'
     * rejection observed in production.
     */
    public function testTransactionalFromSenderIdentityIsConfiguredAndVerifiedLooking(): void
    {
        if (!$this->pdo) {
            $this->markTestSkipped('DB connection unavailable.');
        }

        $fromEmail = $this->getConfigValue('trans_email/ident_general/email');

        $this->assertNotNull(
            $fromEmail,
            "Config path 'trans_email/ident_general/email' (transactional sender identity) is not set; this is the 'from' address SendGrid rejected in OBS-0016."
        );

        $this->assertNotSame(
            '',
            trim((string)$fromEmail),
            "Config path 'trans_email/ident_general/email' must not be empty."
        );

        $this->assertMatchesRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            (string)$fromEmail,
            "Config path 'trans_email/ident_general/email' value '{$fromEmail}' is not a well-formed email address."
        );

        $placeholderDomains = ['example.com', 'localhost', 'localhost.localdomain', 'magento.com'];
        $domain = strtolower(substr((string)$fromEmail, strpos((string)$fromEmail, '@') + 1));

        $this->assertNotContains(
            $domain,
            $placeholderDomains,
            "Config path 'trans_email/ident_general/email' resolves to a placeholder domain ('{$domain}'); this is consistent with an unverified SendGrid Sender Identity causing the OBS-0016 550 rejection and would silently block the BP Account Report email."
        );
    }
}
