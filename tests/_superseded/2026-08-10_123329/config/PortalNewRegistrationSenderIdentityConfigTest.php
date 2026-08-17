<?php

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0101
 * intent_id: TI-0101
 * decision: behavior_regressed
 * Cited observations: OBS-0016 (SendGrid 550 'from address does not match a verified Sender Identity',
 *                      6 occurrences on 2026-06-23), OBS-0001 (47 CRITICAL NoSuchEntityException in
 *                      onboarding customer-registry lookup, 2026-06-20..2026-06-27)
 *
 * This test guards the config-level root cause behind the regression: if the store's outbound
 * sender identity (trans_email/ident_general/email) is unset, blank, or drifts from the SendGrid
 * verified sender, the Portal_NewRegistration_custom activation email
 * ('Your account activation is in progress and you will receive another email when your account
 * is ready to go') will be silently rejected by SendGrid with a 550 error and never reach the
 * registrant's inbox. It also asserts the Venture7_BusinessAccount onboarding-email switch
 * (v7businessaccount/general/is_send_email) and recipient list (v7businessaccount/general/email)
 * declared in app/code/Venture7/BusinessAccount/etc/adminhtml/system.xml are correctly persisted.
 */
class PortalNewRegistrationSenderIdentityConfigTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $db   = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$db || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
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

    private function tableName(string $bareName): string
    {
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        return $prefix . $bareName;
    }

    private function getConfigValue(string $path, string $scope = 'default', int $scopeId = 0): ?string
    {
        $table = $this->tableName('core_config_data');
        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} WHERE path = :path AND scope = :scope AND scope_id = :scope_id LIMIT 1"
        );
        $stmt->execute([
            ':path' => $path,
            ':scope' => $scope,
            ':scope_id' => $scopeId,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['value'] : null;
    }

    public function testSendGridSenderIdentityEmailIsConfiguredAndNonEmpty(): void
    {
        $senderEmail = $this->getConfigValue('trans_email/ident_general/email');

        $this->assertNotNull(
            $senderEmail,
            'trans_email/ident_general/email is not present in core_config_data; without a configured ' .
            'sender identity, outbound mail (including Portal_NewRegistration_custom) will be rejected ' .
            'by SendGrid as observed in OBS-0016 (550 sender identity not verified).'
        );

        $this->assertNotSame(
            '',
            trim((string)$senderEmail),
            'trans_email/ident_general/email is blank; SendGrid will reject the activation email as an ' .
            'unverified sender identity (OBS-0016), silently suppressing the ' .
            "'Your account activation is in progress...' email."
        );

        $this->assertMatchesRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            $senderEmail,
            'trans_email/ident_general/email does not look like a valid email address.'
        );

        $expectedVerifiedSender = $_ENV['SENDGRID_VERIFIED_SENDER_EMAIL'] ?? null;
        if ($expectedVerifiedSender === null) {
            $this->markTestIncomplete(
                'SENDGRID_VERIFIED_SENDER_EMAIL env var not provided; skipping strict match against the ' .
                'SendGrid-verified Sender Identity, but confirmed the store from-address is configured and non-empty.'
            );
            return;
        }

        $this->assertSame(
            strtolower($expectedVerifiedSender),
            strtolower($senderEmail),
            'The store\'s configured from-address (trans_email/ident_general/email) does not match the ' .
            'SendGrid-verified Sender Identity. This mismatch reproduces the OBS-0016 regression: SendGrid ' .
            'returns "550 The from address does not match a verified Sender Identity" and the ' .
            'Portal_NewRegistration_custom activation email is never delivered.'
        );
    }

    public function testOnboardingEmailSendingIsEnabledForActivationNotifications(): void
    {
        $isSendEmail = $this->getConfigValue('v7businessaccount/general/is_send_email');

        $this->assertNotNull(
            $isSendEmail,
            'v7businessaccount/general/is_send_email (declared in Venture7_BusinessAccount system.xml) is ' .
            'not present in core_config_data; onboarding activation emails cannot be dispatched.'
        );

        $this->assertSame(
            '1',
            (string)$isSendEmail,
            'v7businessaccount/general/is_send_email must be enabled ("1") for the Portal_NewRegistration_custom ' .
            'activation email to be sent after Affiliate onboarding completes.'
        );
    }

    public function testOnboardingNotificationRecipientListIsConfigured(): void
    {
        $isSendEmail = $this->getConfigValue('v7businessaccount/general/is_send_email');
        if ($isSendEmail !== '1') {
            $this->markTestSkipped('v7businessaccount/general/is_send_email is not enabled; recipient list is not applicable.');
            return;
        }

        $emails = $this->getConfigValue('v7businessaccount/general/email');

        $this->assertNotNull(
            $emails,
            'v7businessaccount/general/email (Send Emails To, declared in Venture7_BusinessAccount system.xml) ' .
            'is not configured despite is_send_email being enabled.'
        );

        $this->assertNotSame(
            '',
            trim((string)$emails),
            'v7businessaccount/general/email is blank; no recipients are configured to receive onboarding ' .
            'notification copies alongside the registrant activation email.'
        );
    }
}
