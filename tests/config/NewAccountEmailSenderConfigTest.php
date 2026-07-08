<?php

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * REC-0106 / TI-0106 / decision=behavior_regressed / OBS-0016
 *
 * OBS-0016 recorded a SendGrid SMTP 550 rejection ("550 The from address does not
 * match a verified Sender Identity. Mail cannot be sent until this error is
 * resolved.") fired 6 times on 2026-06-23. This silently blocks the new-account
 * credential email that TI-0106 requires to reach every newly onboarded Primary
 * User. The email dispatch for onboarding is gated behind
 * Venture7_BusinessAccount's system.xml switch (v7businessaccount/general/is_send_email)
 * and its configured notification/sender address (v7businessaccount/general/email).
 *
 * This test asserts:
 *  (1) the email-dispatch switch is enabled in core_config_data,
 *  (2) the configured sender/notification address(es) are present and well-formed
 *      (a malformed/misconfigured From address is exactly the class of defect that
 *      produces a SendGrid "unverified Sender Identity" 550, per OBS-0016), and
 *  (3) account creation actually completed, evidenced by a row in
 *      venture7_onboarding_log (declared in Venture7/BusinessAccount/etc/db_schema.xml)
 *      for the configured primary test user's email.
 *
 * Together these confirm that, once the sender identity is properly verified in
 * SendGrid, delivery of the new-account email has no remaining configuration
 * blocker on the Magento side.
 */
class NewAccountEmailSenderConfigTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('TEST_DB_HOST / TEST_DB_NAME / TEST_DB_USER env vars are not set.');
            return;
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass ?? '',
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

    public function testNewAccountEmailSenderIdentityConfigIsEnabledAndValid(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('Database connection was not established.');
            return;
        }

        // (1) Email dispatch switch must be enabled: v7businessaccount/general/is_send_email
        $stmt = $this->pdo->prepare(
            "SELECT `value` FROM `{$this->prefix}core_config_data` WHERE `path` = :path ORDER BY scope_id ASC LIMIT 1"
        );
        $stmt->execute(['path' => 'v7businessaccount/general/is_send_email']);
        $isSendEmail = $stmt->fetchColumn();

        $this->assertNotFalse(
            $isSendEmail,
            'Expected core_config_data to contain a row for path "v7businessaccount/general/is_send_email".'
        );
        $this->assertSame(
            '1',
            (string)$isSendEmail,
            'v7businessaccount/general/is_send_email must be enabled ("1") for the new-account notification email to be dispatched at all.'
        );

        // (2) Sender/notification address must be configured and well-formed: v7businessaccount/general/email
        $stmt = $this->pdo->prepare(
            "SELECT `value` FROM `{$this->prefix}core_config_data` WHERE `path` = :path ORDER BY scope_id ASC LIMIT 1"
        );
        $stmt->execute(['path' => 'v7businessaccount/general/email']);
        $emailConfig = $stmt->fetchColumn();

        $this->assertNotFalse(
            $emailConfig,
            'Expected core_config_data to contain a row for path "v7businessaccount/general/email".'
        );
        $this->assertNotSame('', trim((string)$emailConfig), 'v7businessaccount/general/email must not be empty.');

        $addresses = array_filter(array_map('trim', explode(';', (string)$emailConfig)));
        $this->assertNotEmpty($addresses, 'At least one semicolon-separated email address must be configured in v7businessaccount/general/email.');

        foreach ($addresses as $address) {
            $this->assertMatchesRegularExpression(
                '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
                $address,
                "Configured address \"{$address}\" in v7businessaccount/general/email is not a well-formed email; "
                . 'a malformed or unverified From address is exactly the class of misconfiguration that produced '
                . 'the SendGrid 550 "unverified Sender Identity" rejection observed in OBS-0016.'
            );
        }

        // (3) Account creation must actually have completed: an onboarding log row must exist
        // for the primary test user (Venture7\BusinessAccount\etc\db_schema.xml -> venture7_onboarding_log).
        $primaryEmail = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        if (!$primaryEmail) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL not set; cannot verify onboarding log row for account creation.');
            return;
        }

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `{$this->prefix}venture7_onboarding_log` WHERE `customer_email` = :email"
        );
        $stmt->execute(['email' => $primaryEmail]);
        $count = (int)$stmt->fetchColumn();

        $this->assertGreaterThan(
            0,
            $count,
            "Expected at least one row in venture7_onboarding_log for {$primaryEmail}, proving account creation "
            . 'completed and a new-account email dispatch should have been triggered as a result.'
        );
    }
}
