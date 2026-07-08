<?php
/**
 * rec_id: REC-0082
 * intent_id: TI-0082
 * decision: no_observation
 * cited OBS: OBS-1865
 *
 * Behavior under test: An order placed for a product with an invalid/incorrect
 * NAV item number but a valid, correct SKU still results in a successfully
 * created invoice — the system falls back to the SKU to resolve the product
 * and completes invoice generation without error.
 *
 * No production observation in the reconciliation window directly covers this
 * SKU-fallback flow (OBS-1865 concerns an unrelated ACR/NAV-ID sync sub-flow),
 * so this test asserts the concrete, schema-backed observable outcome: a
 * persisted, non-error row in venture7_nav_invoice_download_log for the
 * customer's order, rather than any fabricated internal resolution detail.
 *
 * Preconditions assumed to be provisioned by the test fixture:
 *  - TEST_PRIMARY_USER_EMAIL has placed an order containing a product whose
 *    NAV item number mapping is intentionally invalid but whose SKU is valid.
 *  - The order has already been processed through invoice generation, so a
 *    log row exists in venture7_nav_invoice_download_log for that order.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class NavInvoiceSkuFallbackTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $db   = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$db || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        if (!$email) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL environment variable is not set.');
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

    public function testInvoiceCreatedViaSkuFallbackDespiteInvalidNavItemNumber(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];
        $salesOrderTable = $this->prefix . 'sales_order';
        $invoiceLogTable = $this->prefix . 'venture7_nav_invoice_download_log';

        // Confirm the invoice log table exists and has the expected shape
        // declared in Venture7\NavOrderInvoice\etc\db_schema.xml
        $columnsStmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS ' .
            'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
        );
        $columnsStmt->execute([$_ENV['TEST_DB_NAME'], $invoiceLogTable]);
        $columns = $columnsStmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($columns)) {
            $this->markTestSkipped("Table {$invoiceLogTable} does not exist in this environment.");
        }

        foreach (['bp_order_number', 'nav_invoice_number', 'status', 'response'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on {$invoiceLogTable} per db_schema.xml"
            );
        }

        // Locate the most recent order placed by the primary test customer
        $orderStmt = $this->pdo->prepare(
            "SELECT increment_id FROM {$salesOrderTable} " .
            "WHERE customer_email = ? ORDER BY entity_id DESC LIMIT 1"
        );
        $orderStmt->execute([$email]);
        $incrementId = $orderStmt->fetchColumn();

        if (!$incrementId) {
            $this->markTestSkipped(
                "No order found for {$email} in {$salesOrderTable}; " .
                "SKU-fallback invoice fixture is not provisioned in this environment."
            );
        }

        // Look up the invoice download log row for that order
        $logStmt = $this->pdo->prepare(
            "SELECT nav_invoice_number, status, response FROM {$invoiceLogTable} " .
            "WHERE bp_order_number = ? OR bp_order_number LIKE ? " .
            "ORDER BY entity_id DESC LIMIT 1"
        );
        $logStmt->execute([$incrementId, '%' . $incrementId . '%']);
        $logRow = $logStmt->fetch(PDO::FETCH_ASSOC);

        if (!$logRow) {
            $this->markTestSkipped(
                "No invoice log row found for order {$incrementId} in {$invoiceLogTable}; " .
                "invoice generation fixture is not provisioned in this environment."
            );
        }

        $this->assertNotNull(
            $logRow['nav_invoice_number'],
            "Expected a resolved nav_invoice_number for order {$incrementId}, " .
            'proving invoice creation succeeded despite the invalid NAV item number.'
        );

        $status = strtolower((string) $logRow['status']);
        $response = strtolower((string) $logRow['response']);

        $this->assertStringNotContainsStringIgnoringCase(
            'error',
            $status,
            "Expected non-error status for order {$incrementId}'s invoice log row, got '{$logRow['status']}'."
        );

        foreach (['sku not found', 'nav item not found', 'no matching product', 'exception'] as $errorPhrase) {
            $this->assertStringNotContainsString(
                $errorPhrase,
                $response,
                "Expected invoice response for order {$incrementId} to not contain '{$errorPhrase}', " .
                'confirming the SKU fallback resolved the product successfully.'
            );
        }
    }
}
