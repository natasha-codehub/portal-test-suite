<?php
/**
 * rec_id: REC-0082
 * intent_id: TI-0082
 * decision: behavior_regressed
 * cited_observations: OBS-0005
 *
 * Regression this test targets:
 *   Venture7\AutoInvoice\Model\InvoiceManagement.php threw
 *   "TypeError: Magento\Sales\Model\Order\Invoice\Item::setOrderItem(): Argument #1 ($item)
 *   must be of type Magento\Sales\Model\Order\Item, null given" (Relation.php:54) when a
 *   product's mapped NAV item number was invalid, instead of falling back to the SKU and
 *   completing invoice generation. This test asserts the reconciled correct behavior:
 *   for an order placed against such a product, a persisted sales_invoice row exists and
 *   every one of its sales_invoice_item rows is correctly linked to a real sales_order_item
 *   (i.e. order_item_id is never null / dangling), which is exactly what would fail if the
 *   TypeError regressed.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class AutoInvoiceNavSkuFallbackTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    /** @var string */
    private $orderIncrementId;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set.');
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        // Fixture order that was placed with a product having an invalid NAV item number
        // but a valid/correct SKU (per TI-0082 test_data_hints). Must be seeded by test data setup.
        $this->orderIncrementId = $_ENV['TEST_NAV_MISMATCH_ORDER_INCREMENT_ID'] ?? null;
        if (!$this->orderIncrementId) {
            $this->markTestSkipped('TEST_NAV_MISMATCH_ORDER_INCREMENT_ID not set; no fixture order available for invalid-NAV/valid-SKU scenario.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass
            );
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    public function testInvoiceGeneratedWithFullyLinkedItemsDespiteInvalidNavItemNumber(): void
    {
        // 1. Resolve the order
        $orderTable = $this->prefix . 'sales_order';
        $stmt = $this->pdo->prepare("SELECT entity_id, increment_id FROM {$orderTable} WHERE increment_id = :incId LIMIT 1");
        $stmt->execute(['incId' => $this->orderIncrementId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $order,
            "Fixture order {$this->orderIncrementId} was not found in {$orderTable}; test data setup is required for this behavior."
        );

        $orderId = $order['entity_id'];

        // 2. Assert an invoice exists for the order (proves invoice generation completed
        //    instead of crashing with the setOrderItem(null) TypeError from OBS-0005).
        $invoiceTable = $this->prefix . 'sales_invoice';
        $stmt = $this->pdo->prepare("SELECT entity_id FROM {$invoiceTable} WHERE order_id = :orderId");
        $stmt->execute(['orderId' => $orderId]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $invoices,
            "No sales_invoice row found for order {$this->orderIncrementId}. Invoice generation must " .
            "complete successfully by falling back to SKU when the NAV item number is invalid."
        );

        // 3. For every invoice, assert every invoice item is correctly linked to a real order item.
        //    A NULL or dangling order_item_id is the exact persisted symptom of
        //    Invoice\Item::setOrderItem() being called with null in InvoiceManagement.php.
        $invoiceItemTable = $this->prefix . 'sales_invoice_item';
        $orderItemTable = $this->prefix . 'sales_order_item';

        foreach ($invoices as $invoice) {
            $invoiceId = $invoice['entity_id'];

            $stmt = $this->pdo->prepare(
                "SELECT sii.item_id, sii.order_item_id, sii.sku, soi.item_id AS matched_order_item_id
                 FROM {$invoiceItemTable} sii
                 LEFT JOIN {$orderItemTable} soi ON soi.item_id = sii.order_item_id AND soi.order_id = :orderId
                 WHERE sii.parent_id = :invoiceId"
            );
            $stmt->execute(['invoiceId' => $invoiceId, 'orderId' => $orderId]);
            $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $this->assertNotEmpty(
                $items,
                "Invoice {$invoiceId} for order {$this->orderIncrementId} has no invoice items persisted."
            );

            foreach ($items as $item) {
                $this->assertNotNull(
                    $item['order_item_id'],
                    "sales_invoice_item {$item['item_id']} (sku={$item['sku']}) has a NULL order_item_id, " .
                    "the exact condition that causes Invoice\\Item::setOrderItem(null) to TypeError."
                );
                $this->assertNotNull(
                    $item['matched_order_item_id'],
                    "sales_invoice_item {$item['item_id']} (sku={$item['sku']}) references order_item_id " .
                    "{$item['order_item_id']} which does not resolve to a real sales_order_item row for order " .
                    "{$this->orderIncrementId}; SKU-based fallback failed to link a valid order item."
                );
            }
        }

        // 4. Cross-check the AutoInvoice log table (Venture7\AutoInvoice\etc\db_schema.xml) does not
        //    record a failure/error status for this order.
        $logTable = $this->prefix . 'venture7_invoice_log';
        $stmt = $this->pdo->prepare(
            "SELECT status FROM {$logTable} WHERE bp_order_number = :incId ORDER BY created_at DESC LIMIT 1"
        );
        $stmt->execute(['incId' => $this->orderIncrementId]);
        $logRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($logRow !== false) {
            $status = strtoupper((string) $logRow['status']);
            $this->assertNotEquals(
                'ERROR',
                $status,
                "venture7_invoice_log recorded an ERROR status for order {$this->orderIncrementId}; " .
                'invoice generation must succeed via SKU fallback when the NAV item number is invalid.'
            );
        }
    }
}
