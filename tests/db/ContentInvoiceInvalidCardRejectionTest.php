<?php
/**
 * rec_id: REC-0058
 * intent_id: TI-0058
 * decision: no_observation
 * cited OBS ids: (none matched)
 *
 * Verifies the reconciled behavior for TI-0058 / REC-0058:
 * "The system detects the invalid card details during CSV-based invoice creation
 *  and rejects the transaction with a clear, descriptive error message; no Content
 *  Invoice is successfully created or posted against the order, and the order's
 *  invoice status remains unchanged."
 *
 * Grounded in:
 *  - app/code/Venture7/AutoInvoice/etc/db_schema.xml
 *      (venture7_invoice_log: entity_id, nav_invoice_number, bp_order_number, status, created_at)
 *      (venture7_payment_message: entity_id, stripe_message, display_message)
 *  - core Magento sales_order table (total_invoiced) as the observable "invoice status unchanged" signal.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class ContentInvoiceInvalidCardRejectionTest extends TestCase
{
    /** @var \PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    /** @var string */
    private $orderIncrementId;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $db   = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        // Order-under-test must be supplied out-of-band by the test data setup
        // (an existing invoiceable order that a CSV Content Invoice import with an
        // invalid card was attempted against). This is a test-data hint from TI-0058,
        // not a volatile/generated value.
        $this->orderIncrementId = $_ENV['TEST_INVOICE_ORDER_INCREMENT_ID'] ?? null;

        if (!$host || !$db || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set.');
        }

        if (!$this->orderIncrementId) {
            $this->markTestSkipped('TEST_INVOICE_ORDER_INCREMENT_ID not set; no target order provided for CSV invoice test.');
        }

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$db};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    /**
     * No Content Invoice was successfully created/posted for the order: there must be
     * no row in venture7_invoice_log for this order with a "success"/"posted" style status.
     */
    public function testNoSuccessfulInvoiceLogRowExistsForOrder(): void
    {
        $table = $this->prefix . 'venture7_invoice_log';

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, status, nav_invoice_number
             FROM {$table}
             WHERE bp_order_number = :orderNumber
               AND LOWER(status) IN ('success', 'posted', 'complete', 'created')"
        );
        $stmt->execute(['orderNumber' => $this->orderIncrementId]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(
            0,
            $rows,
            sprintf(
                'Expected no successfully posted Content Invoice log row for order %s, found: %s',
                $this->orderIncrementId,
                json_encode($rows)
            )
        );
    }

    /**
     * A clear, descriptive rejection message referencing the invalid card must have been
     * recorded in venture7_payment_message (display_message is the customer-facing text).
     */
    public function testDescriptiveInvalidCardRejectionMessageIsRecorded(): void
    {
        $messageTable = $this->prefix . 'venture7_payment_message';

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, stripe_message, display_message
             FROM {$messageTable}
             WHERE display_message IS NOT NULL
               AND (
                    LOWER(display_message) LIKE '%card%'
                    OR LOWER(display_message) LIKE '%invalid%'
                    OR LOWER(display_message) LIKE '%declin%'
               )
             ORDER BY entity_id DESC
             LIMIT 5"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertGreaterThan(
            0,
            count($rows),
            'Expected at least one recorded rejection message referencing the invalid/declined card in venture7_payment_message.'
        );

        foreach ($rows as $row) {
            $this->assertNotEmpty(
                trim((string) $row['display_message']),
                'display_message must be a non-empty, human-readable rejection message, entity_id=' . $row['entity_id']
            );
        }
    }

    /**
     * The order's invoice status remains unchanged: no invoice was posted against it,
     * so total_invoiced on sales_order must still be zero/null for this order.
     */
    public function testOrderInvoiceTotalsRemainUnchanged(): void
    {
        $ordersTable = $this->prefix . 'sales_order';

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id, status, total_invoiced
             FROM {$ordersTable}
             WHERE increment_id = :orderNumber"
        );
        $stmt->execute(['orderNumber' => $this->orderIncrementId]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $order,
            sprintf('Expected order %s to exist in %s.', $this->orderIncrementId, $ordersTable)
        );

        $totalInvoiced = $order['total_invoiced'];

        $this->assertTrue(
            $totalInvoiced === null || (float) $totalInvoiced === 0.00,
            sprintf(
                'Expected order %s total_invoiced to remain unchanged (0.00/NULL) after rejected CSV invoice import, got: %s',
                $this->orderIncrementId,
                var_export($totalInvoiced, true)
            )
        );
    }
}
