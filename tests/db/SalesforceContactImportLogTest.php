<?php
namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0069
 * intent_id: TI-0069
 * decision: no_observation
 * cited OBS: none (no matched observations for this window/behavior)
 *
 * Grounded in Venture7_ContactPortalSalesforce/etc/db_schema.xml table
 * venture7_bp_sf_contact_log, which logs every BP-to-SF contact/account
 * import action (customer_id, email, firstname, lastname, action_type,
 * status). This test asserts the reconciled import rules against real
 * persisted log rows:
 *   1) existing-contact-linked-to-same-account rows (action_type=dedup_link)
 *      retain non-empty portal firstname/lastname (no import overwrite).
 *   2) existing-contact-linked-to-different-company rows
 *      (action_type=dummy_create) use an email of the form
 *      dummyemail{C#}@x.com.
 *   3) parent account creation rows (action_type=parent_account_create)
 *      have a status of either NEW or APPROVED.
 */
class SalesforceContactImportLogTest extends TestCase
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $logTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $db   = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$db || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
                $user,
                $pass
            );
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->logTable = $prefix . 'venture7_bp_sf_contact_log';
    }

    public function testDedupLinkRowsPreservePortalContactNames(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, firstname, lastname FROM {$this->logTable} " .
            "WHERE action_type = :action_type ORDER BY created_at DESC LIMIT 50"
        );
        $stmt->execute(['action_type' => 'dedup_link']);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($rows)) {
            $this->markTestSkipped(
                "No dedup_link rows found in {$this->logTable}; no existing-contact-linked-to-same-account import has run yet."
            );
        }

        foreach ($rows as $row) {
            $this->assertNotEmpty(
                trim((string) $row['firstname']),
                "dedup_link log entity_id={$row['entity_id']} must retain a non-empty portal firstname (no import overwrite)."
            );
            $this->assertNotEmpty(
                trim((string) $row['lastname']),
                "dedup_link log entity_id={$row['entity_id']} must retain a non-empty portal lastname (no import overwrite)."
            );
        }
    }

    public function testDummyCreateRowsUseExpectedDummyEmailFormat(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, email FROM {$this->logTable} " .
            "WHERE action_type = :action_type ORDER BY created_at DESC LIMIT 50"
        );
        $stmt->execute(['action_type' => 'dummy_create']);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($rows)) {
            $this->markTestSkipped(
                "No dummy_create rows found in {$this->logTable}; no existing-contact-linked-to-different-company import has run yet."
            );
        }

        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression(
                '/^dummyemail[A-Za-z0-9]+@x\.com$/',
                (string) $row['email'],
                "dummy_create log entity_id={$row['entity_id']} email must match dummyemail{C#}@x.com format."
            );
        }
    }

    public function testParentAccountCreationRowsHaveExpectedStatus(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, status FROM {$this->logTable} " .
            "WHERE action_type = :action_type ORDER BY created_at DESC LIMIT 50"
        );
        $stmt->execute(['action_type' => 'parent_account_create']);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        if (empty($rows)) {
            $this->markTestSkipped(
                "No parent_account_create rows found in {$this->logTable}; no parent account load has run yet."
            );
        }

        $allowedStatuses = ['NEW', 'APPROVED'];
        foreach ($rows as $row) {
            $this->assertContains(
                strtoupper((string) $row['status']),
                $allowedStatuses,
                "parent_account_create log entity_id={$row['entity_id']} status must be NEW (preload) or APPROVED (already onboarded/missing from portal)."
            );
        }
    }
}
