<?php

namespace Sentinel\Tests\Config;

/**
 * rec_id: REC-0190
 * intent_id: TI-0190
 * decision: human_review
 * Cited OBS: OBS-4132, OBS-0007, OBS-4138, OBS-0006, OBS-4131, OBS-0013,
 *            OBS-0017, OBS-0020, OBS-0021, OBS-0022, OBS-4149, OBS-0033,
 *            OBS-0034, OBS-0038, OBS-0016
 *
 * Background:
 *   - Stripe CardException handling (StripeIntegration\Payments\Model\PaymentElement)
 *     is confirmed by production logs to correctly reject invalid/declined cards
 *     (card_declined, insufficient_funds, incorrect_number, unsupported purchase
 *     type, expired card, etc.) rather than falsely succeeding.
 *   - What is NOT confirmed is that the corresponding payment-failure/decline
 *     notification email is reliably delivered. OBS-0016 shows a SendGrid 550
 *     'The from address does not match a verified Sender Identity' failure that
 *     would block ANY transactional email (including decline notices) sent from
 *     a misconfigured 'From' address.
 *
 * This test asserts, at the configuration level, that the Magento transactional
 * email sender identities used for order/payment notification emails
 * (trans_email/ident_general/email, trans_email/ident_sales/email) are present
 * and well-formed in core_config_data, which is the concrete, DB-observable
 * precondition for decline emails to have any chance of passing SendGrid's
 * Sender Identity verification instead of bouncing with a 550 as seen in OBS-0016.
 */
class PaymentFailureEmailSenderIdentityConfigTest extends \PHPUnit\Framework\TestCase
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $configTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set; skipping config DB test.');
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

        $this->configTable = $prefix . 'core_config_data';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    private function fetchConfigValue(string $path, string $scope = 'default', int $scopeId = 0): ?string
    {
        $sql = "SELECT value FROM {$this->configTable} WHERE path = :path AND scope = :scope AND scope_id = :scope_id LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':path' => $path,
            ':scope' => $scope,
            ':scope_id' => $scopeId,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row['value'] ?? null;
    }

    /**
     * Config path: trans_email/ident_general/email
     * This is Magento's "General Contact" sender identity, commonly used as the
     * From address for system/transactional emails including payment failures.
     */
    public function testGeneralIdentitySenderEmailIsConfiguredAndValid(): void
    {
        $value = $this->fetchConfigValue('trans_email/ident_general/email');

        $this->assertNotNull(
            $value,
            "Expected core_config_data row for path 'trans_email/ident_general/email' " .
            "(default scope) to exist. Without a configured sender identity, outbound " .
            "payment-failure notification emails cannot pass mail-relay Sender Identity " .
            "verification (cf. OBS-0016 SendGrid 550 error)."
        );

        $this->assertNotSame('', trim((string) $value), "trans_email/ident_general/email must not be empty.");

        $this->assertMatchesRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            (string) $value,
            "trans_email/ident_general/email must be a syntactically valid email address, got: '{$value}'."
        );
    }

    /**
     * Config path: trans_email/ident_sales/email
     * Sales-department identity, typically used as the From/Reply-To for order
     * and payment status emails (order confirmation, invoice, payment failure).
     */
    public function testSalesIdentitySenderEmailIsConfiguredAndValid(): void
    {
        $value = $this->fetchConfigValue('trans_email/ident_sales/email');

        $this->assertNotNull(
            $value,
            "Expected core_config_data row for path 'trans_email/ident_sales/email' " .
            "(default scope) to exist, since sales-related payment failure emails " .
            "typically originate from this identity."
        );

        $this->assertNotSame('', trim((string) $value), "trans_email/ident_sales/email must not be empty.");

        $this->assertMatchesRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            (string) $value,
            "trans_email/ident_sales/email must be a syntactically valid email address, got: '{$value}'."
        );
    }

    /**
     * If an expected verified sender domain is provided via env (e.g. the domain
     * whitelisted with SendGrid as a verified Sender Identity), assert the
     * configured general sender identity matches that domain. This directly
     * targets the regression class seen in OBS-0016 where the 'From' address
     * did NOT match a verified Sender Identity, causing a 550 bounce that would
     * have silently dropped a card-decline notification email.
     */
    public function testGeneralSenderDomainMatchesVerifiedSendGridSenderIdentityDomain(): void
    {
        $expectedDomain = $_ENV['TEST_VERIFIED_SENDER_DOMAIN'] ?? null;

        if (!$expectedDomain) {
            $this->markTestSkipped(
                'TEST_VERIFIED_SENDER_DOMAIN not set; cannot verify sender domain matches ' .
                'the SendGrid-verified Sender Identity domain implicated by OBS-0016.'
            );
        }

        $value = $this->fetchConfigValue('trans_email/ident_general/email');

        $this->assertNotNull($value, "trans_email/ident_general/email must be configured to validate its domain.");

        $parts = explode('@', (string) $value);
        $actualDomain = strtolower(trim($parts[1] ?? ''));
        $expectedDomain = strtolower(trim($expectedDomain));

        $this->assertSame(
            $expectedDomain,
            $actualDomain,
            "The configured general sender identity domain ('{$actualDomain}') must match " .
            "the SendGrid-verified Sender Identity domain ('{$expectedDomain}'). A mismatch " .
            "reproduces the OBS-0016 550 'from address does not match a verified Sender " .
            "Identity' failure, which would silently drop payment-decline notification emails."
        );
    }
}
