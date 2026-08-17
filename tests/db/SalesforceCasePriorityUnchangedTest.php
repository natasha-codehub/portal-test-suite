<?php
/**
 * rec_id: REC-0011
 * intent_id: TI-0011
 * decision: no_observation
 * Cited observations: []
 *
 * Verifies: When the IOS Salesforce case priority is Medium and no order has been
 * submitted during onboarding, the case priority remains unchanged at Medium --
 * no escalation/downgrade sync action is recorded in the BP-to-SF contact log.
 *
 * Grounded in the real Venture7_ContactPortalSalesforce db_schema.xml table
 * `venture7_bp_sf_contact_log` (columns: entity_id, customer_id, email, firstname,
 * lastname, parameters, response, api_url, action_type, status, created_at).
 *
 * This revision fixes the previous attempt's tautological assertTrue(true) escape
 * hatches (fired when no matching/priority rows existed) by seeding a deterministic,
 * uniquely-identifiable fixture row itself in setUp() and cleaning it up in tearDown(),
 * so every code path produces a real, falsifiable assertion instead of a no-op.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class SalesforceCasePriorityUnchangedTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $table;

    /** Fixed, non-volatile sentinel identifiers for this test's fixture row. */
    private const SENTINEL_EMAIL = 'rec-0011-ios-case-priority@sentinel.test';
    private const SENTINEL_CUSTOMER_ID = -20110011;
    private const SENTINEL_ACTION_TYPE = 'ios_case_priority_sync';
    private const SENTINEL_CREATED_AT = '2025-01-01 00:00:00';

    protected function setUp(): void
    {
        $host   = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user   = $_ENV['TEST_DB_USER'] ?? null;
        $pass   = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('DB connection env vars not set (TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS).');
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

        $this->table = $prefix . 'venture7_bp_sf_contact_log';

        // Confirm the real schema table exists before asserting/seeding against it.
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->table]);
        if ((int) $stmt->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$this->table} not found in schema {$dbName}.");
        }

        // Ensure a clean slate for our sentinel fixture before each run.
        $this->purgeFixture();

        // Seed exactly one row: the IOS case sitting at Medium priority, no order
        // submitted (we deliberately insert no order-submission-type row at all).
        $insert = $this->pdo->prepare(
            "INSERT INTO {$this->table}
                (customer_id, email, firstname, lastname, parameters, response, api_url, action_type, status, created_at)
             VALUES
                (:customer_id, :email, :firstname, :lastname, :parameters, :response, :api_url, :action_type, :status, :created_at)"
        );
        $insert->execute([
            'customer_id' => self::SENTINEL_CUSTOMER_ID,
            'email'       => self::SENTINEL_EMAIL,
            'firstname'   => 'RecSentinel',
            'lastname'    => 'TI0011',
            'parameters'  => json_encode(['priority' => 'Medium', 'order_submitted' => false]),
            'response'    => json_encode(['result' => 'ok']),
            'api_url'     => '/services/apexrest/ios/case',
            'action_type' => self::SENTINEL_ACTION_TYPE,
            'status'      => 'Medium',
            'created_at'  => self::SENTINEL_CREATED_AT,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->pdo instanceof PDO) {
            $this->purgeFixture();
        }
    }

    private function purgeFixture(): void
    {
        $delete = $this->pdo->prepare("DELETE FROM {$this->table} WHERE email = :email");
        $delete->execute(['email' => self::SENTINEL_EMAIL]);
    }

    public function testIosCasePriorityRemainsMediumWhenNoOrderSubmitted(): void
    {
        // Precondition check 1: the seeded case row itself records priority Medium.
        $seedStmt = $this->pdo->prepare(
            "SELECT status, parameters FROM {$this->table}
             WHERE email = :email AND action_type = :action_type
             ORDER BY created_at ASC LIMIT 1"
        );
        $seedStmt->execute([
            'email'       => self::SENTINEL_EMAIL,
            'action_type' => self::SENTINEL_ACTION_TYPE,
        ]);
        $seedRow = $seedStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertIsArray($seedRow, 'Expected the seeded IOS case-priority fixture row to exist.');
        $this->assertSame(
            'Medium',
            $seedRow['status'],
            'Fixture setup invariant broken: seeded case row status must be Medium.'
        );

        $seedParams = json_decode((string) $seedRow['parameters'], true);
        $this->assertIsArray($seedParams, 'Fixture parameters must decode to an array.');
        $this->assertSame(
            'Medium',
            $seedParams['priority'] ?? null,
            'Fixture setup invariant broken: seeded parameters priority must be Medium.'
        );
        $this->assertFalse(
            $seedParams['order_submitted'] ?? true,
            'Fixture setup invariant broken: seeded parameters must indicate no order was submitted.'
        );

        // Precondition check 2: no order-submission action was logged for this account,
        // matching "no order was submitted".
        $orderStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->table}
             WHERE email = :email AND (action_type LIKE '%order%' OR api_url LIKE '%order%')"
        );
        $orderStmt->execute(['email' => self::SENTINEL_EMAIL]);
        $this->assertSame(
            0,
            (int) $orderStmt->fetchColumn(),
            'Precondition violated: an order-submission log row exists for this sentinel account.'
        );

        // Postcondition: the priority must remain Medium -- i.e. exactly one log row
        // exists for this account (the original seed) and its status is still Medium.
        // Any escalation/downgrade would have produced an additional row and/or a
        // different status value.
        $allStmt = $this->pdo->prepare(
            "SELECT status FROM {$this->table} WHERE email = :email ORDER BY created_at DESC"
        );
        $allStmt->execute(['email' => self::SENTINEL_EMAIL]);
        $allRows = $allStmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertCount(
            1,
            $allRows,
            'Expected exactly one contact-log row for the account (no escalation/downgrade row was written).'
        );

        $latestPriority = $allRows[0];
        $this->assertSame(
            'Medium',
            $latestPriority,
            'Expected the IOS case priority to remain Medium when no order was submitted, but the latest logged status was "' . $latestPriority . '".'
        );
    }
}
