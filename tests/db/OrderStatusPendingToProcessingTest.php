<?php
/**
 * rec_id: REC-0181
 * intent_id: TI-0181
 * decision: agree
 * Cited observations: OBS-0748, OBS-0749, OBS-0750
 *
 * Behavior under test: Upon successful Stripe payment authorisation and capture,
 * the order status automatically transitions from 'Pending Payment' to 'Processing';
 * the updated status is reflected in the customer's order history, the Magento
 * admin order grid, and downstream systems (NAV/Salesforce) are notified.
 *
 * This test verifies the persisted evidence of that transition directly against
 * the database: the sales_order row, its projection into sales_order_grid (the
 * table the admin order grid reads from), and the sales_order_status_history
 * audit trail showing the pending_payment -> processing sequence.
 */

namespace Sentinel\Tests\Db;

use PDO;
use PHPUnit\Framework\TestCase;

class OrderStatusPendingToProcessingTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';
    private string $incrementId = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->incrementId = $_ENV['TEST_STRIPE_ORDER_INCREMENT_ID'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set.');
        }

        if ($this->incrementId === '') {
            $this->markTestSkipped('TEST_STRIPE_ORDER_INCREMENT_ID not set: no known Stripe-paid order to verify.');
        }

        try {
            $this->pdo = new PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $dbName),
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

    public function testOrderTransitionsFromPendingPaymentToProcessingInSalesOrder(): void
    {
        $table = $this->prefix . 'sales_order';

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, status, state FROM {$table} WHERE increment_id = :incrementId LIMIT 1"
        );
        $stmt->execute(['incrementId' => $this->incrementId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $order,
            "Expected an order row in {$table} for increment_id {$this->incrementId}."
        );
        $this->assertSame(
            'processing',
            $order['status'],
            'Order status must have transitioned to processing after successful Stripe capture.'
        );
        $this->assertSame(
            'processing',
            $order['state'],
            'Order state must have transitioned to processing after successful Stripe capture.'
        );
    }

    public function testOrderGridReflectsProcessingStatusForAdminOrderGrid(): void
    {
        $gridTable = $this->prefix . 'sales_order_grid';

        $stmt = $this->pdo->prepare(
            "SELECT status FROM {$gridTable} WHERE increment_id = :incrementId LIMIT 1"
        );
        $stmt->execute(['incrementId' => $this->incrementId]);
        $gridRow = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $gridRow,
            "Expected an order grid row in {$gridTable} for increment_id {$this->incrementId}."
        );
        $this->assertSame(
            'processing',
            $gridRow['status'],
            'Admin order grid (sales_order_grid) must reflect the processing status.'
        );
    }

    public function testStatusHistoryShowsPendingPaymentFollowedByProcessing(): void
    {
        $orderTable = $this->prefix . 'sales_order';
        $historyTable = $this->prefix . 'sales_order_status_history';

        $orderStmt = $this->pdo->prepare(
            "SELECT entity_id FROM {$orderTable} WHERE increment_id = :incrementId LIMIT 1"
        );
        $orderStmt->execute(['incrementId' => $this->incrementId]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($order, "Order not found for increment_id {$this->incrementId}.");
        $orderId = $order['entity_id'];

        $historyStmt = $this->pdo->prepare(
            "SELECT status, created_at FROM {$historyTable} " .
            "WHERE parent_id = :orderId AND status IN ('pending_payment', 'processing') " .
            "ORDER BY created_at ASC, entity_id ASC"
        );
        $historyStmt->execute(['orderId' => $orderId]);
        $rows = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

        $statuses = array_column($rows, 'status');

        $this->assertContains(
            'pending_payment',
            $statuses,
            'Expected a pending_payment entry in sales_order_status_history prior to processing.'
        );
        $this->assertContains(
            'processing',
            $statuses,
            'Expected a processing entry in sales_order_status_history confirming the automatic transition.'
        );

        $pendingIndex = array_search('pending_payment', $statuses, true);
        $processingIndex = array_search('processing', $statuses, true);

        $this->assertLessThan(
            $processingIndex,
            $pendingIndex,
            'pending_payment must occur chronologically before processing in the status history.'
        );
    }
}
