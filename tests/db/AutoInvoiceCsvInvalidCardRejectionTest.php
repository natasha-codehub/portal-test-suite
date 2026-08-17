<?php
/**
 * rec_id: REC-0058
 * intent_id: TI-0058
 * decision: behavior_regressed
 * Cited observations: OBS-0005, OBS-0012
 *
 * Regression under test: Venture7\AutoInvoice\Model\InvoiceManagement.php and
 * Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog have been observed
 * throwing uncaught TypeErrors (setOrderItem(): Argument #1 must be of type Order\Item, null
 * given) and date(): Argument #2 must be of type ?int, false given (30 occurrences) during
 * CSV Content Invoice import/logging, instead of cleanly rejecting invalid card/payment data
 * with a descriptive error. This test asserts the CORRECT reconciled behavior directly against
 * the persisted state in venture7_invoice_log (declared in
 * app/code/Venture7/AutoInvoice/etc/db_schema.xml) and sales_order: no successful invoice log
 * or order-status advancement should exist for an invalid-card CSV import attempt, and any
 * logged row must have a well-formed created_at (not corrupted/null due to the date() TypeError).
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class AutoInvoiceCsvInvalidCardRejectionTest extends TestCase
{
    private \PDO $pdo;
    private string $prefix;
    private string $orderNumber;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS', 'TEST_CSV_INVALID_CARD_ORDER_NUMBER'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Missing required env var {$var}");
            }
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->orderNumber = $_ENV['TEST_CSV_INVALID_CARD_ORDER_NUMBER'];

        try {
            $this->pdo = new \PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['TEST_DB_HOST'], $_ENV['TEST_DB_NAME']),
                $_ENV['TEST_DB_USER'],
                $_ENV['TEST_DB_PASS']
            );
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    /**
     * Asserts that after a CSV Content Invoice import against the fixture order with invalid
     * card/payment details:
     *  - no venture7_invoice_log row for that order has status SUCCESS (no invoice successfully
     *    created/posted),
     *  - any logged row that does exist has a well-formed, non-null DATETIME created_at,
     *    proving the date() Argument #2 TypeError (OBS-0012) did not silently corrupt the log
     *    write instead of surfacing a clean validation rejection,
     *  - the sales_order.status for that order was not advanced to a post-invoice state
     *    (complete / invoiced_unpaid), proving no Content Invoice was posted against the order
     *    (guarding against the null Order\Item TypeError in OBS-0005 having partially applied
     *    invoice state).
     */
    public function testInvalidCardCsvImportIsRejectedWithoutCreatingInvoiceLogOrOrder(): void
    {
        $logTable = $this->prefix . 'venture7_invoice_log';
        $orderTable = $this->prefix . 'sales_order';

        $stmt = $this->pdo->prepare(
            "SELECT entity_id, nav_invoice_number, status, created_at
             FROM {$logTable}
             WHERE bp_order_number = :orderNumber"
        );
        $stmt->execute(['orderNumber' => $this->orderNumber]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $this->assertNotSame(
                'SUCCESS',
                strtoupper((string) $row['status']),
                sprintf(
                    'Expected no SUCCESS invoice log for order %s with invalid card, found entity_id=%s',
                    $this->orderNumber,
                    $row['entity_id']
                )
            );

            $this->assertNotNull(
                $row['created_at'],
                'Invoice log row has a null created_at (date() Argument #2 TypeError regression, OBS-0012).'
            );
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                (string) $row['created_at'],
                'created_at is not a well-formed DATETIME value (date() TypeError regression, OBS-0012).'
            );
        }

        $orderStmt = $this->pdo->prepare(
            "SELECT status FROM {$orderTable} WHERE increment_id = :orderNumber"
        );
        $orderStmt->execute(['orderNumber' => $this->orderNumber]);
        $orderRow = $orderStmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse($orderRow, "Fixture order {$this->orderNumber} not found in {$orderTable}.");
        $this->assertNotSame(
            'complete',
            $orderRow['status'],
            'Order status was advanced to complete despite invalid card CSV invoice import (Content Invoice should have been rejected).'
        );
        $this->assertNotSame(
            'invoiced_unpaid',
            $orderRow['status'],
            'Order status was advanced to invoiced_unpaid despite invalid card CSV invoice import.'
        );
    }
}
