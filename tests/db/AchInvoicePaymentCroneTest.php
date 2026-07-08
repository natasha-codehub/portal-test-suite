<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0063
 * intent_id: TI-0063
 * decision: no_observation
 * cited OBS ids: none (OBS-0013, OBS-0017, OBS-0020, OBS-0021, OBS-0022, OBS-0033, OBS-0034, OBS-0038 were reviewed
 * and excluded — they all reference Stripe card-decline errors, not ACH bank-transfer processing).
 *
 * This test asserts the reconciled expected behavior directly against persisted data:
 * for the Crone company account, an invoice tied to one of its orders has moved to
 * the 'Paid' state and a capture-type payment transaction exists for that order,
 * i.e. the ACH payment was processed and recorded without errors.
 */
class AchInvoicePaymentCroneTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $db   = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$db || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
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

    public function testAchPaymentIsRecordedAsPaidInvoiceForCroneAccount(): void
    {
        $companyTable      = $this->prefix . 'company';
        $companyCustomer   = $this->prefix . 'company_customer';
        $salesOrder        = $this->prefix . 'sales_order';
        $salesInvoice      = $this->prefix . 'sales_invoice';
        $paymentTxnTable   = $this->prefix . 'sales_payment_transaction';

        // 1. Resolve the Crone company account.
        $stmt = $this->pdo->prepare(
            "SELECT entity_id FROM {$companyTable} WHERE company_name = :name LIMIT 1"
        );
        $stmt->execute(['name' => 'Crone']);
        $company = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$company) {
            $this->markTestSkipped('Crone company account not found in company table; cannot verify ACH payment behavior.');
        }
        $companyId = $company['entity_id'];

        // 2. Resolve customers belonging to the Crone company.
        $stmt = $this->pdo->prepare(
            "SELECT customer_id FROM {$companyCustomer} WHERE company_id = :company_id"
        );
        $stmt->execute(['company_id' => $companyId]);
        $customerIds = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'customer_id');

        if (empty($customerIds)) {
            $this->markTestSkipped('No customers are linked to the Crone company account.');
        }

        $placeholders = implode(',', array_fill(0, count($customerIds), '?'));

        // 3. Resolve orders placed by Crone company customers.
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id FROM {$salesOrder} WHERE customer_id IN ({$placeholders})"
        );
        $stmt->execute($customerIds);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($orders)) {
            $this->markTestSkipped('No orders found for the Crone company account customers.');
        }

        $orderIds = array_column($orders, 'entity_id');
        $orderPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));

        // 4. Assert at least one invoice for these orders is in the Paid state (state = 2).
        $invoiceStmt = $this->pdo->prepare(
            "SELECT entity_id, order_id, state, grand_total FROM {$salesInvoice} "
            . "WHERE order_id IN ({$orderPlaceholders}) AND state = 2"
        );
        $invoiceStmt->execute($orderIds);
        $paidInvoices = $invoiceStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $paidInvoices,
            'Expected at least one Paid (state=2) invoice for the Crone company account orders, ' .
            'confirming the ACH payment updated the invoice status to Paid.'
        );

        // 5. Assert a capture-type payment transaction exists for the corresponding order,
        //    confirming the ACH transaction was recorded against the account.
        $paidOrderIds = array_unique(array_column($paidInvoices, 'order_id'));
        $paidOrderPlaceholders = implode(',', array_fill(0, count($paidOrderIds), '?'));

        $txnStmt = $this->pdo->prepare(
            "SELECT transaction_id, order_id, txn_type FROM {$paymentTxnTable} "
            . "WHERE order_id IN ({$paidOrderPlaceholders}) AND txn_type = 'capture'"
        );
        $txnStmt->execute(array_values($paidOrderIds));
        $captureTxns = $txnStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $captureTxns,
            'Expected a capture-type payment transaction recorded for the paid Crone invoice order, ' .
            'confirming the ACH payment was reflected in the payment history without errors.'
        );
    }
}
