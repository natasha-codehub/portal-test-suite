<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0009
 * intent_id: TI-0009
 * decision: no_observation
 * Cited OBS ids: none (no_observation - no log evidence directly ties to IOS/case-priority
 * escalation logic; only unrelated OBS-0001 NoSuchEntityException exists in the onboarding area).
 *
 * Asserts the reconciled business rule: when an onboarding account's IOS status is
 * "High (1-3 days)" and no order has been submitted, the persisted onboarding/case
 * record (venture7_onboarding_log) reflects a High priority assignment for the
 * associated Salesforce case, via the sftoken case reference and the postfields
 * payload (the data posted onward to Salesforce/internal case system).
 */
class OnboardingIosHighPriorityCaseTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $tablePrefix;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER'] as $var) {
            if (!isset($_ENV[$var]) || $_ENV[$var] === '') {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $dbName = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'] ?? '';
        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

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

    public function testIosHighWithNoOrderEscalatesCaseToHighPriority(): void
    {
        $table = $this->tablePrefix . 'venture7_onboarding_log';

        // Confirm the onboarding log table exists in this environment (schema grounding
        // from Venture7_BusinessAccount/etc/db_schema.xml).
        $checkTable = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $checkTable->execute([$_ENV['TEST_DB_NAME'], $table]);
        $tableExists = (int)$checkTable->fetchColumn() > 0;

        if (!$tableExists) {
            $this->markTestSkipped("Table {$table} does not exist in this environment.");
        }

        // Find onboarding records whose posted payload (sent onward to Salesforce/internal
        // case system via postfields) records an IOS status of "High (1-3 days)" for an
        // account with zero submitted orders.
        $stmt = $this->pdo->prepare(
            "SELECT log_id, sftoken, postfields FROM {$table} " .
            "WHERE postfields LIKE :ios AND postfields LIKE :noOrder " .
            "ORDER BY created_at DESC"
        );
        $stmt->execute([
            ':ios' => '%High (1-3 days)%',
            ':noOrder' => '%"orders_submitted":0%',
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            $this->markTestSkipped(
                'No venture7_onboarding_log rows found matching IOS=High (1-3 days) with zero submitted ' .
                'orders; cannot assert case priority escalation without seeded onboarding data.'
            );
        }

        foreach ($rows as $row) {
            $this->assertNotEmpty(
                $row['sftoken'],
                "Onboarding log_id {$row['log_id']} has IOS=High with no order but no Salesforce case token (sftoken) associated."
            );

            $decoded = json_decode((string)$row['postfields'], true);
            $this->assertIsArray(
                $decoded,
                "postfields for log_id {$row['log_id']} is not valid JSON and cannot be checked for case priority."
            );

            $priorityValue = $decoded['priority'] ?? $decoded['case_priority'] ?? null;

            $this->assertSame(
                'High',
                $priorityValue,
                "Expected case priority 'High' for onboarding log_id {$row['log_id']} with IOS=High (1-3 days) " .
                'and no submitted order, got: ' . var_export($priorityValue, true)
            );
        }
    }
}
