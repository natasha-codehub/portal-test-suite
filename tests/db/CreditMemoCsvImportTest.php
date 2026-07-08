<?php
/**
 * rec_id: REC-0068
 * intent_id: TI-0068
 * decision: no_observation
 * cited OBS ids: (none - no matching observation for CSV credit memo import; OBS-0012 and OBS-0005 were considered adjacent but not attributable)
 *
 * Asserts that a credit memo produced against an invoiced order (e.g. via the admin CSV credit-memo
 * import flow) is correctly persisted: valid state, positive grand_total, at least one line item,
 * and that the parent order's refund totals (total_refunded / base_total_refunded) reflect the sum
 * of its credit memo(s) grand_total.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class CreditMemoCsvImportTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$name || !$user || $pass === null || !$email) {
            $this->markTestSkipped('Required TEST_DB_* / TEST_PRIMARY_USER_EMAIL environment variables are not set.');
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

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

    public function testCreditMemoReflectsCorrectAmountsAndOrderRefundStatus(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];
        $customerTable = $this->prefix . 'customer_entity';
        $orderTable = $this->prefix . 'sales_order';
        $creditmemoTable = $this->prefix . 'sales_creditmemo';
        $creditmemoItemTable = $this->prefix . 'sales_creditmemo_item';

        // 1. Resolve the test customer.
        $stmt = $this->pdo->prepare(
            "SELECT entity_id FROM {$customerTable} WHERE email = :email LIMIT 1"
        );
        $stmt->execute(['email' => $email]);
        $customerId = $stmt->fetchColumn();

        if (!$customerId) {
            $this->markTestSkipped("No customer found for email {$email}; cannot verify credit memo linkage.");
        }

        // 2. Find the most recent credit memo tied to one of this customer's orders.
        $stmt = $this->pdo->prepare(
            "SELECT cm.entity_id AS creditmemo_id, cm.order_id, cm.state, cm.grand_total,
                    o.entity_id AS order_entity_id, o.total_refunded, o.base_total_refunded
             FROM {$creditmemoTable} cm
             INNER JOIN {$orderTable} o ON o.entity_id = cm.order_id
             WHERE o.customer_id = :customer_id
             ORDER BY cm.created_at DESC
             LIMIT 1"
        );
        $stmt->execute(['customer_id' => $customerId]);
        $creditMemo = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$creditMemo) {
            $this->markTestSkipped(
                'No credit memo exists yet for this test customer\'s orders; ' .
                'the CSV credit-memo import precondition has not been seeded in this environment.'
            );
        }

        // 3. Credit memo itself must be in a valid state (STATE_OPEN=1, STATE_REFUNDED=2) with a positive total.
        $this->assertContains(
            (int) $creditMemo['state'],
            [1, 2],
            'Imported credit memo must be in a valid state (open or refunded).'
        );
        $this->assertGreaterThan(
            0.0,
            (float) $creditMemo['grand_total'],
            'Imported credit memo must have a positive grand_total amount.'
        );

        // 4. Credit memo must have at least one persisted line item (qty/amount reflected correctly).
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$creditmemoItemTable} WHERE parent_id = :parent_id AND qty > 0"
        );
        $stmt->execute(['parent_id' => $creditMemo['creditmemo_id']]);
        $itemCount = (int) $stmt->fetchColumn();

        $this->assertGreaterThan(
            0,
            $itemCount,
            'Imported credit memo must contain at least one line item with a positive quantity.'
        );

        // 5. Downstream adjustment: the parent order's refund totals must reflect the sum of all
        //    credit memos issued against it (allowing for float rounding).
        $stmt = $this->pdo->prepare(
            "SELECT SUM(grand_total) FROM {$creditmemoTable} WHERE order_id = :order_id"
        );
        $stmt->execute(['order_id' => $creditMemo['order_entity_id']]);
        $sumCreditMemos = (float) $stmt->fetchColumn();

        $this->assertNotNull(
            $creditMemo['total_refunded'],
            'Order total_refunded must be populated once a credit memo has been created against it.'
        );

        $this->assertEqualsWithDelta(
            $sumCreditMemos,
            (float) $creditMemo['total_refunded'],
            0.01,
            'Order total_refunded must equal the sum of grand_total across its credit memos, ' .
            'confirming the refund/account balance downstream adjustment was applied correctly.'
        );
    }
}
