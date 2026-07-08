<?php
/**
 * rec_id: REC-0073
 * intent_id: TI-0073
 * decision: no_observation
 * cited_observations: none (OBS-0008, OBS-0009, OBS-0012 evaluated and excluded as unrelated to BC/NAV chargeback sync)
 *
 * Asserts that after a Business Central (BC/NAV) chargeback is processed for a previously
 * 'Closed' invoice, the corresponding Magento sales_invoice record (and its grid mirror)
 * reflects the reopened 'Open' state (Magento\Sales\Model\Order\Invoice::STATE_OPEN = 1),
 * and that the entity table and grid table remain consistent.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class InvoiceChargebackStatusTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    /** Magento\Sales\Model\Order\Invoice::STATE_OPEN */
    private const STATE_OPEN = 1;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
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

    public function testChargedBackInvoiceIsReopenedAndConsistentWithGrid(): void
    {
        $incrementId = $_ENV['TEST_CHARGEBACK_INVOICE_INCREMENT_ID'] ?? null;
        if (!$incrementId) {
            $this->markTestSkipped('TEST_CHARGEBACK_INVOICE_INCREMENT_ID is not set; no known BC-charged-back invoice fixture available.');
        }

        $invoiceTable = $this->prefix . 'sales_invoice';
        $gridTable = $this->prefix . 'sales_invoice_grid';

        // Assert the invoice entity exists and is present in the DB after sync.
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id, state, `order_id` FROM {$invoiceTable} WHERE increment_id = :increment_id LIMIT 1"
        );
        $stmt->execute(['increment_id' => $incrementId]);
        $invoiceRow = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $invoiceRow,
            "Expected invoice with increment_id {$incrementId} to exist in {$invoiceTable} after BC chargeback sync."
        );

        $this->assertEquals(
            self::STATE_OPEN,
            (int) $invoiceRow['state'],
            "Expected invoice {$incrementId} state to be reverted to Open (" . self::STATE_OPEN . ") after chargeback processing in BC, got state={$invoiceRow['state']}."
        );

        // Assert the grid mirror table (storefront/admin listing source) is consistent with the entity table.
        $gridStmt = $this->pdo->prepare(
            "SELECT entity_id, increment_id, state FROM {$gridTable} WHERE increment_id = :increment_id LIMIT 1"
        );
        $gridStmt->execute(['increment_id' => $incrementId]);
        $gridRow = $gridStmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $gridRow,
            "Expected invoice with increment_id {$incrementId} to exist in {$gridTable} (grid mirror) after BC chargeback sync."
        );

        $this->assertEquals(
            (int) $invoiceRow['entity_id'],
            (int) $gridRow['entity_id'],
            'Expected sales_invoice and sales_invoice_grid entity_id to reference the same invoice.'
        );

        $this->assertEquals(
            self::STATE_OPEN,
            (int) $gridRow['state'],
            "Expected sales_invoice_grid state for invoice {$incrementId} to match the reopened 'Open' state, keeping listing/history consistent with the entity table."
        );
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }
}
