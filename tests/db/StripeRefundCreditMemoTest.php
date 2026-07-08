<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0185
 * intent_id: TI-0185
 * decision: no_observation
 * cited OBS ids: (none)
 *
 * Verifies that after a Stripe refund is processed (via Admin or Stripe Dashboard
 * webhook/API callback), Magento persists the correct order status transition
 * ('closed' for full refund, 'processing' for partial refund) and creates a
 * corresponding sales_creditmemo row with state = REFUNDED (2) and an accurate
 * refunded amount.
 *
 * Because no production observation or resolvable Stripe-Core source exists for
 * this flow, this test relies on a known fixture order (set via
 * TEST_STRIPE_REFUNDED_ORDER_INCREMENT_ID) that has already had a Stripe refund
 * applied to it in the test environment. If that fixture or DB connection info
 * is not configured, the test is marked skipped (not-applicable) rather than
 * failing, per the reconciled behavior's requirement that unsupported/untestable
 * scenarios surface a clear notice instead of a silent failure.
 */
class StripeRefundCreditMemoTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not configured; skipping DB-level Stripe refund check.');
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

    public function testStripeRefundReflectsCreditMemoAndOrderStatus(): void
    {
        $incrementId = $_ENV['TEST_STRIPE_REFUNDED_ORDER_INCREMENT_ID'] ?? null;

        if (!$incrementId) {
            $this->markTestSkipped(
                'Not applicable: no TEST_STRIPE_REFUNDED_ORDER_INCREMENT_ID fixture configured. ' .
                'A Stripe-refunded order must be provisioned in the test environment to exercise this flow; ' .
                'marking not-applicable rather than failing silently.'
            );
            return;
        }

        $orderTable = $this->prefix . 'sales_order';
        $creditmemoTable = $this->prefix . 'sales_creditmemo';

        $orderStmt = $this->pdo->prepare(
            "SELECT entity_id, status, state, base_total_refunded, total_refunded FROM {$orderTable} WHERE increment_id = :increment_id LIMIT 1"
        );
        $orderStmt->execute(['increment_id' => $incrementId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            $this->markTestSkipped("Not applicable: fixture order {$incrementId} not found in {$orderTable}.");
            return;
        }

        $allowedStatuses = ['closed', 'processing'];
        $this->assertContains(
            $order['status'],
            $allowedStatuses,
            "Expected order {$incrementId} status to reflect a Stripe refund outcome " .
            "('closed' for full refund or 'processing' for partial refund), got '{$order['status']}'."
        );

        $this->assertGreaterThan(
            0,
            (float) $order['total_refunded'],
            "Expected order {$incrementId} total_refunded to be greater than 0 after Stripe refund callback."
        );

        $cmStmt = $this->pdo->prepare(
            "SELECT entity_id, state, grand_total, base_grand_total, order_id FROM {$creditmemoTable} WHERE order_id = :order_id"
        );
        $cmStmt->execute(['order_id' => $order['entity_id']]);
        $creditMemos = $cmStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $creditMemos,
            "Expected at least one sales_creditmemo row linked to order_id {$order['entity_id']} " .
            "after the Stripe refund webhook/API callback processed the refund."
        );

        // Magento \Magento\Sales\Model\Order\Creditmemo::STATE_REFUNDED === 2
        $refundedStateFound = false;
        $totalCreditMemoAmount = 0.0;
        foreach ($creditMemos as $creditMemo) {
            if ((int) $creditMemo['state'] === 2) {
                $refundedStateFound = true;
            }
            $totalCreditMemoAmount += (float) $creditMemo['grand_total'];
        }

        $this->assertTrue(
            $refundedStateFound,
            "Expected at least one credit memo for order {$incrementId} to have state = 2 (REFUNDED)."
        );

        $expectedRefundAmount = $_ENV['TEST_STRIPE_REFUND_AMOUNT'] ?? null;
        if ($expectedRefundAmount !== null) {
            $this->assertEqualsWithDelta(
                (float) $expectedRefundAmount,
                $totalCreditMemoAmount,
                0.01,
                "Expected total credit memo amount for order {$incrementId} to match the refunded amount reported by Stripe."
            );
        }
    }
}
