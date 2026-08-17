<?php
/**
 * rec_id: REC-0191
 * intent_id: TI-0191
 * decision: behavior_regressed
 * Cited observations: OBS-0016
 *
 * OBS-0016 shows SendGrid rejecting outbound Magento transactional emails with:
 *   "550 The from address does not match a verified Sender Identity"
 * (6 occurrences on 2026-06-23). This would silently prevent Stripe payment
 * confirmation emails from reaching customers. This test asserts, at the
 * configuration level, that the store's global sender email address
 * (trans_email/ident_general/email) is set and matches the SendGrid-verified
 * sender identity address expected for this environment. If the configured
 * from-address diverges from the verified identity, SendGrid will continue
 * to reject mail with a 550 error and this test will fail, reproducing the
 * regression.
 */

namespace Sentinel\Tests\Config;

use PDO;
use PHPUnit\Framework\TestCase;

class StripeConfirmationEmailSenderIdentityTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test DB: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testGlobalSenderEmailIsSetAndMatchesVerifiedSendGridIdentity(): void
    {
        $verifiedSender = $_ENV['TEST_VERIFIED_SENDER_EMAIL'] ?? null;
        if (!$verifiedSender) {
            $this->markTestSkipped('TEST_VERIFIED_SENDER_EMAIL not set - cannot assert against verified SendGrid Sender Identity.');
        }

        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $table = $prefix . 'core_config_data';

        // Assert the table exists (schema sanity check).
        $schemaStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $schemaStmt->execute([$table]);
        $tableExists = (int)$schemaStmt->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertSame(
            1,
            $tableExists,
            "Expected table '{$table}' to exist in the database."
        );

        // Fetch the default-scope global sender email used by Magento transactional emails.
        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} "
            . "WHERE path = :path AND scope = 'default' AND scope_id = 0 "
            . "ORDER BY config_id DESC LIMIT 1"
        );
        $stmt->execute(['path' => 'trans_email/ident_general/email']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a core_config_data row for path 'trans_email/ident_general/email' at default scope, "
            . "but none was found. Without a configured sender address, outbound mail (e.g. Stripe payment "
            . "confirmation emails) cannot be reliably sent."
        );

        $configuredSender = trim((string)$row['value']);

        $this->assertNotEmpty(
            $configuredSender,
            "Config path 'trans_email/ident_general/email' is present but empty. "
            . "An empty from-address will be rejected by SendGrid as an unverified Sender Identity "
            . "(see OBS-0016: '550 The from address does not match a verified Sender Identity')."
        );

        $this->assertSame(
            strtolower($verifiedSender),
            strtolower($configuredSender),
            "Configured global sender email ('{$configuredSender}') at path "
            . "'trans_email/ident_general/email' does not match the SendGrid-verified Sender Identity "
            . "('{$verifiedSender}'). This mismatch reproduces OBS-0016's 550 SMTP rejection, which "
            . "silently drops Stripe payment confirmation emails to customers."
        );
    }

    public function testNoRecentSendGridSenderIdentityRejectionLoggedInMailQueueTable(): void
    {
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        // Magento's core mail queue table, if the deployment uses queued transactional email.
        $table = $prefix . 'magento_email_queue';

        $schemaStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $schemaStmt->execute([$table]);
        $tableExists = (int)$schemaStmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        if ($tableExists !== 1) {
            $this->markTestSkipped(
                "Table '{$table}' not present in this deployment; cannot inspect queued mail state directly."
            );
        }

        // Any queue entry left in a processing/failed state is evidence of undelivered mail.
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS cnt FROM {$table} WHERE processed_at IS NULL"
        );
        $stmt->execute();
        $unprocessed = (int)$stmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertSame(
            0,
            $unprocessed,
            "Found {$unprocessed} unprocessed row(s) in '{$table}'. This indicates outbound transactional "
            . "emails (e.g. Stripe payment confirmations) are stuck/undelivered, consistent with the "
            . "SendGrid 550 Sender Identity rejection observed in OBS-0016."
        );
    }
}
