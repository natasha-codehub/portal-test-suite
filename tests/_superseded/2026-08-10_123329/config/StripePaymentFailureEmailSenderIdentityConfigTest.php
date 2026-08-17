<?php

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0190
 * intent_id: TI-0190
 * decision: behavior_regressed
 * cited OBS: OBS-0006, OBS-0007, OBS-0016
 *
 * OBS-0006 / OBS-0007 confirm the Stripe CardException decline path
 * (unsupported card type, insufficient funds) is live in
 * StripeIntegration/Payments/Model/PaymentElement.php, which means a
 * payment-failure notification email must be queued and delivered.
 *
 * OBS-0016 shows that outbound transactional email is being rejected by
 * SendGrid with SMTP 550 "The from address does not match a verified
 * Sender Identity" (6 occurrences). This is a store-configuration defect:
 * the value stored at core_config_data path 'trans_email/ident_general/email'
 * (the default sender used by all transactional emails, including payment
 * failure notifications) does not match a SendGrid-verified Sender
 * Identity, so any failure email queued through it will be silently
 * dropped. This test asserts the configuration is correct so that the
 * regression described in OBS-0016 is caught at the config layer, before
 * it manifests as a missing customer email.
 */
class StripePaymentFailureEmailSenderIdentityConfigTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $tablePrefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS are not set.');
        }

        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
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

    public function testTransactionalEmailSenderMatchesVerifiedSendGridIdentity(): void
    {
        $verifiedSender = $_ENV['TEST_VERIFIED_SENDGRID_SENDER_EMAIL'] ?? null;
        if (!$verifiedSender) {
            $this->markTestSkipped(
                'TEST_VERIFIED_SENDGRID_SENDER_EMAIL is not set; cannot verify the configured sender ' .
                'identity matches the address verified in SendGrid.'
            );
        }

        $table = $this->tablePrefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path AND scope = 'default' AND scope_id = 0 LIMIT 1"
        );
        $stmt->execute(['path' => 'trans_email/ident_general/email']);
        $senderEmail = $stmt->fetchColumn();

        $this->assertNotFalse(
            $senderEmail,
            "No core_config_data row found for path 'trans_email/ident_general/email' at default scope. " .
            'Without a configured sender address, transactional emails (including Stripe payment-failure ' .
            'notifications) cannot be sent.'
        );

        $this->assertNotEmpty(
            trim((string) $senderEmail),
            "The 'trans_email/ident_general/email' config value is empty, so payment-failure emails cannot be dispatched."
        );

        $this->assertMatchesRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            (string) $senderEmail,
            "The configured transactional sender address '{$senderEmail}' is not a well-formed email address."
        );

        $this->assertSame(
            strtolower($verifiedSender),
            strtolower((string) $senderEmail),
            "Regression (OBS-0016): the configured transactional sender address '{$senderEmail}' does not match " .
            "the SendGrid-verified Sender Identity '{$verifiedSender}'. This causes SendGrid to reject outbound " .
            "mail with SMTP 550 'The from address does not match a verified Sender Identity', silently dropping " .
            'payment-failure notification emails that must be sent after a Stripe CardException decline ' .
            '(see OBS-0006, OBS-0007).'
        );

        // Sanity check: the sender name field should also be configured, since a blank From-name
        // combined with an unverified From-address compounds delivery failures.
        $stmtName = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path AND scope = 'default' AND scope_id = 0 LIMIT 1"
        );
        $stmtName->execute(['path' => 'trans_email/ident_general/name']);
        $senderName = $stmtName->fetchColumn();

        $this->assertNotEmpty(
            trim((string) $senderName),
            "The 'trans_email/ident_general/name' config value is empty; the default sender identity used for " .
            'payment-failure notification emails must have both a name and a verified address configured.'
        );
    }
}
