<?php

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0101
 * intent_id: TI-0101
 * decision: no_observation
 * cited OBS ids: (none matched -- OBS-0016 considered too generic/stale, excluded)
 *
 * Grounded in: app/code/Venture7/BusinessAccount/etc/adminhtml/system.xml
 *
 * This test does NOT attempt to fabricate an internal Magento email-queue
 * mechanism that was never shown in source. Instead it asserts the one
 * concrete, observable config gate (declared in system.xml) that must be
 * enabled for the Portal_NewRegistration_custom "account activation in
 * progress" email, described in TI-0101 / REC-0101, to be dispatched at all:
 * v7businessaccount/general/is_send_email must be '1', and
 * v7businessaccount/general/email must be a non-empty configured value.
 */
class PortalNewRegistrationEmailConfigTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo;

    private $tablePrefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('Required DB env vars (TEST_DB_HOST, TEST_DB_NAME, TEST_DB_USER) are not set.');
            return;
        }

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass ?? ''
            );
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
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
            "SELECT value FROM {$table} WHERE path = :path AND scope = 'default' ORDER BY config_id ASC LIMIT 1"
        );
        $stmt->execute(['path' => $path]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? $row['value'] : null;
    }

    public function testIsSendEmailFlagIsEnabledForOnboardingActivationEmail(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('DB connection unavailable.');
            return;
        }

        $path = 'v7businessaccount/general/is_send_email';
        $value = $this->getConfigValue($path);

        $this->assertNotNull(
            $value,
            "Expected config path '{$path}' to exist in core_config_data (default scope); without it the account-activation-in-progress email cannot be gated on."
        );

        $this->assertSame(
            '1',
            $value,
            "Expected config path '{$path}' to be enabled ('1') in core_config_data (default scope) so the Portal_NewRegistration_custom activation-in-progress email can be dispatched to the registrant."
        );
    }

    public function testEmailRoutingValueIsConfiguredForOnboardingNotifications(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('DB connection unavailable.');
            return;
        }

        $path = 'v7businessaccount/general/email';
        $value = $this->getConfigValue($path);

        $this->assertNotNull(
            $value,
            "Expected config path '{$path}' to exist in core_config_data (default scope) as declared by Venture7_BusinessAccount system.xml."
        );

        $this->assertNotSame(
            '',
            trim((string) $value),
            "Expected config path '{$path}' to hold a non-empty recipient value required for onboarding notification email routing."
        );
    }
}
