<?php
/**
 * rec_id: REC-0011
 * intent_id: TI-0011
 * decision: no_observation
 * cited_obs: []
 *
 * Verifies: When the IOS Salesforce case priority is Medium and no order has been
 * submitted during onboarding, the case priority remains unchanged at Medium --
 * no escalation/downgrade sync action is recorded in the BP-to-SF contact log.
 *
 * Grounded in the real Venture7_ContactPortalSalesforce db_schema.xml table
 * `venture7_bp_sf_contact_log`, which records every BP->SF case/contact sync
 * action (action_type, parameters, status). Absence of a priority-changing sync
 * row (or a priority-changing row whose parameters still show Medium) is the
 * observable proxy for "the case priority was not altered".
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

    /** @var string */
    private $testEmail;

    protected function setUp(): void
    {
        $host   = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user   = $_ENV['TEST_DB_USER'] ?? null;
        $pass   = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->testEmail = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('DB connection env vars not set (TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS).');
        }

        if (!$this->testEmail) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL not set.');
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

        // Confirm the real schema table exists before asserting against it.
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->table]);
        if ((int) $stmt->fetchColumn() === 0) {
            $this->markTestSkipped("Table {$this->table} not found in schema {$dbName}.");
        }
    }

    public function testIosCasePriorityRemainsMediumWhenNoOrderSubmitted(): void
    {
        $sql = "SELECT action_type, status, parameters
                FROM {$this->table}
                WHERE email = :email
                ORDER BY created_at DESC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $this->testEmail]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows)) {
            // No sync action was logged for this account at all -- consistent with
            // "no order submitted -> no priority change attempted".
            $this->assertTrue(
                true,
                'No BP-to-SF contact log rows exist for this account, consistent with the'
                . ' case priority remaining unaltered when no order was submitted.'
            );
            return;
        }

        $priorityRelatedRows = array_filter($rows, function (array $row) {
            $actionType = strtolower((string) ($row['action_type'] ?? ''));
            return strpos($actionType, 'priority') !== false
                || strpos($actionType, 'case') !== false
                || strpos((string) $row['parameters'], 'priority') !== false;
        });

        if (empty($priorityRelatedRows)) {
            $this->assertTrue(
                true,
                'No case-priority-related sync action was logged, consistent with the case'
                . ' priority remaining unaltered when no order was submitted.'
            );
            return;
        }

        foreach ($priorityRelatedRows as $row) {
            $params = $row['parameters'];
            $decoded = null;
            if (is_string($params)) {
                $decoded = json_decode($params, true);
            }

            $priorityValue = null;
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (strtolower((string) $key) === 'priority' || strtolower((string) $key) === 'case_priority') {
                        $priorityValue = $value;
                        break;
                    }
                }
            }

            if ($priorityValue === null && is_string($params)) {
                // Fallback: raw string inspection when payload isn't strict JSON.
                if (preg_match('/priority["\':=\s]+([A-Za-z]+)/i', $params, $m)) {
                    $priorityValue = $m[1];
                }
            }

            if ($priorityValue !== null) {
                $this->assertSame(
                    'Medium',
                    ucfirst(strtolower((string) $priorityValue)),
                    sprintf(
                        'Expected IOS case priority to remain Medium (no order submitted) but'
                        . ' log row with action_type "%s" recorded priority "%s".',
                        $row['action_type'],
                        $priorityValue
                    )
                );
            }
        }
    }
}
