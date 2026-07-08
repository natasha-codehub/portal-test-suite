<?php
/**
 * rec_id: REC-0084
 * intent_id: TI-0084
 * decision: no_observation
 * cited_obs: none (matched_observations empty; no production log evidence tags this exact BP-item-fallback scenario)
 *
 * Asserts the reconciled expected behavior: an order with a valid NAV item + valid SKU but an
 * INVALID/incorrect BP item number still results in (a) a persisted Magento sales_invoice row and
 * (b) a successful NAV write-back entry in venture7_nav_invoice_download_log
 * (app/code/Venture7/NavOrderInvoice/etc/db_schema.xml), i.e. the invalid BP item number is
 * tolerated/ignored rather than blocking invoice creation.
 *
 * Requires a pre-provisioned fixture order (increment_id) in the test environment whose line item
 * has nav_item=Correct, sku=Correct, bp_item=Incorrect, exposed via TEST_NAV_BP_FALLBACK_ORDER_INCREMENT_ID.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class NavInvoiceBpItemFallbackTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    /** @var string */
    private $incrementId;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->incrementId = $_ENV['TEST_NAV_BP_FALLBACK_ORDER_INCREMENT_ID'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set.');
        }

        if (!$this->incrementId) {
            $this->markTestSkipped('TEST_NAV_BP_FALLBACK_ORDER_INCREMENT_ID not set: no fixture order (valid NAV item/SKU, invalid BP item) available.');
        }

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

    public function testInvoiceCreatedInMagentoDespiteInvalidBpItemNumber(): void
    {
        $orderTable = $this->prefix . 'sales_order';

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id FROM {$orderTable} WHERE increment_id = :incrementId LIMIT 1"
        );
        $stmt->execute(['incrementId' => $this->incrementId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $order,
            "Expected fixture order {$this->incrementId} (valid NAV item/SKU, invalid BP item) to exist in {$orderTable}."
        );

        $orderEntityId = $order['entity_id'];

        $invoiceTable = $this->prefix . 'sales_invoice';
        $invStmt = $this->pdo->prepare(
            "SELECT entity_id, order_id, increment_id, state FROM {$invoiceTable} WHERE order_id = :orderId LIMIT 1"
        );
        $invStmt->execute(['orderId' => $orderEntityId]);
        $invoice = $invStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $invoice,
            "Expected a sales_invoice row for order {$this->incrementId} despite the invalid BP item number " .
            "(fallback to valid NAV item/SKU should still allow invoice creation)."
        );
        $this->assertNotEmpty(
            $invoice['increment_id'],
            'Invoice row is missing an increment_id, indicating invoice creation did not complete correctly.'
        );

        $navLogTable = $this->prefix . 'venture7_nav_invoice_download_log';
        $logStmt = $this->pdo->prepare(
            "SELECT nav_invoice_number, bp_order_number, status, response " .
            "FROM {$navLogTable} WHERE bp_order_number = :incrementId ORDER BY entity_id DESC LIMIT 1"
        );
        $logStmt->execute(['incrementId' => $this->incrementId]);
        $navLog = $logStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $navLog,
            "Expected a venture7_nav_invoice_download_log entry referencing order {$this->incrementId}, " .
            "confirming NAV write-back was attempted/recorded despite the invalid BP item number."
        );

        $status = strtolower((string) $navLog['status']);
        $this->assertNotSame(
            'error',
            $status,
            "NAV invoice log status for order {$this->incrementId} should not be 'error' -- " .
            "the invalid BP item number is expected to be tolerated by falling back to the valid NAV item/SKU."
        );

        $this->assertNotEmpty(
            $navLog['nav_invoice_number'],
            "Expected nav_invoice_number to be populated for order {$this->incrementId}, " .
            "confirming the invoice was successfully reflected in NAV despite the invalid BP item number."
        );
    }
}
