<?php
/**
 * rec_id: REC-0102
 * intent_id: TI-0102
 * decision: human_review
 * cited observations: OBS-0016, OBS-4132, OBS-0007, OBS-0013, OBS-0017
 *
 * Reconciled behavior under test: when a user's default credit card fails to process,
 * Magento must automatically send the 'Transaction Failed' email to the affected user
 * containing the exact 'Login here to update your credit card...' message, with no manual
 * intervention.
 *
 * Frequent Stripe CardException / wallet decline events (OBS-4132, OBS-0007, OBS-0013,
 * OBS-0017) confirm the trigger condition fires regularly in production. Separately,
 * OBS-0016 shows SendGrid rejecting outbound mail with a 550 'from address does not match
 * a verified Sender Identity' error, which would silently suppress ANY transactional email
 * -- including this one -- regardless of whether Magento correctly attempted to send it.
 *
 * A full black-box assertion of email delivery/content is out of reach without a mail
 * capture harness, so this test asserts the single most concrete, DB-observable
 * precondition implicated by the cited evidence: that Magento's transactional sender
 * identity (trans_email/ident_general/email) is configured with a valid, non-empty
 * address. If this config is empty/invalid, the 'Transaction Failed' notification cannot
 * be delivered, reproducing the exact failure mode suggested by OBS-0016. A human should
 * still verify end-to-end (SendGrid dashboard verified-sender status + actual email
 * receipt) per the reconciled record's human_review flag.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class TransactionFailedEmailSenderConfigTest extends TestCase
{
    /** @var PDO|null */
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
            return;
        }

        $this->configTable = $prefix . 'core_config_data';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Config path asserted: trans_email/ident_general/email (default scope, scope_id=0)
     *
     * This is the sender identity Magento's transactional mail transport uses for
     * outbound notification emails. A missing/invalid value here is a necessary (though
     * not sufficient) condition for the SendGrid 550 'Sender Identity' rejection observed
     * in OBS-0016, which could be silently suppressing the 'Transaction Failed' email
     * required by REC-0102 / TI-0102.
     */
    public function testTransactionalSenderIdentityIsConfiguredAndValid(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
            return;
        }

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$this->configTable} " .
            "WHERE path = :path AND scope = 'default' AND scope_id = 0 " .
            "ORDER BY config_id DESC LIMIT 1"
        );
        $stmt->execute([':path' => 'trans_email/ident_general/email']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a core_config_data row for path 'trans_email/ident_general/email' " .
            "(default scope) to exist; without a configured sender identity, transactional " .
            "emails such as 'Transaction Failed' cannot be sent."
        );

        $senderEmail = trim((string) $row['value']);

        $this->assertNotSame(
            '',
            $senderEmail,
            "trans_email/ident_general/email must not be empty; an empty sender identity " .
            "would prevent the 'Transaction Failed' notification from being dispatched."
        );

        $this->assertMatchesRegularExpression(
            '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
            $senderEmail,
            "trans_email/ident_general/email value '{$senderEmail}' does not look like a " .
            "syntactically valid email address, which is consistent with the sender-identity " .
            "mismatch (550 error) observed in OBS-0016 and would silently block the " .
            "'Transaction Failed' email."
        );
    }

    /**
     * Sanity check: the core_config_data table itself must exist with a 'value' and
     * 'path' column shape, per Magento's own db_schema for core config storage. This
     * guards the test itself against schema drift silently producing a false pass.
     */
    public function testCoreConfigDataTableShapeExists(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
            return;
        }

        $dbName = $_ENV['TEST_DB_NAME'];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS ' .
            'WHERE TABLE_SCHEMA = :schema AND TABLE_NAME = :table'
        );
        $stmt->execute([':schema' => $dbName, ':table' => $this->configTable]);
        $columns = array_map(static function ($r) {
            return $r['COLUMN_NAME'];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$this->configTable}' to exist in schema '{$dbName}'."
        );
        $this->assertContains('path', $columns, "Expected column 'path' on {$this->configTable}.");
        $this->assertContains('value', $columns, "Expected column 'value' on {$this->configTable}.");
        $this->assertContains('scope', $columns, "Expected column 'scope' on {$this->configTable}.");
    }
}
