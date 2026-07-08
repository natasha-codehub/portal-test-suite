<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0102
 * intent_id: TI-0102
 * decision: no_observation
 * cited OBS: none (matched_observations empty; OBS-0006/0007/0013/0016/0017 considered but not confidently tied)
 *
 * No direct controller/model source could be resolved for the 'Transaction Failed'
 * email dispatch flow, and no production log observation confirms or contradicts
 * that the notification is actually sent. Per routing rules for no_observation with
 * no resolvable trigger source, this test asserts the observable, persisted fact
 * that the 'Transaction Failed' email template exists in the Magento email_template
 * table with the exact reconciled body content, so the sanity check can at least
 * confirm the template content is correctly configured for automatic dispatch.
 */
class TransactionFailedEmailTemplateTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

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

    public function testTransactionFailedEmailTemplateContainsExactExpectedMessage(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
            return;
        }

        $table = $this->tablePrefix . 'email_template';

        // Confirm the email_template table exists in this Magento instance.
        $checkTableStmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $checkTableStmt->execute([$_ENV['TEST_DB_NAME'], $table]);
        $tableExists = (int)$checkTableStmt->fetchColumn() > 0;

        $this->assertTrue(
            $tableExists,
            "Expected core Magento table '{$table}' to exist to hold transactional email templates."
        );

        $expectedMessage = 'Login here to update your credit card and pay outstanding invoices to continue receiving orders. If you have recently updated your default credit card, please note that your account will be brought current within 2-3 business days.';

        $stmt = $this->pdo->prepare(
            "SELECT template_code, template_subject, template_text
             FROM {$table}
             WHERE template_code LIKE :codeLike
                OR template_subject LIKE :subjectLike
                OR template_text LIKE :textLike"
        );
        $stmt->execute([
            ':codeLike' => '%Transaction Failed%',
            ':subjectLike' => '%Transaction Failed%',
            ':textLike' => '%Login here to update your credit card%',
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $rows,
            "Expected a 'Transaction Failed' row to exist in '{$table}' but none was found. " .
            "The reconciled behavior requires this template to be configured for automatic dispatch on default card payment failure."
        );

        $matchFound = false;
        foreach ($rows as $row) {
            $haystack = (string)($row['template_text'] ?? '') . ' ' . (string)($row['template_subject'] ?? '');
            // Normalize whitespace for a resilient substring match on stored HTML/plain content.
            $normalized = preg_replace('/\s+/', ' ', strip_tags($haystack));
            $normalizedExpected = preg_replace('/\s+/', ' ', $expectedMessage);

            if (strpos($normalized, $normalizedExpected) !== false) {
                $matchFound = true;
                break;
            }
        }

        $this->assertTrue(
            $matchFound,
            "None of the matched 'Transaction Failed' email_template rows contained the exact expected message: \"{$expectedMessage}\""
        );
    }
}
