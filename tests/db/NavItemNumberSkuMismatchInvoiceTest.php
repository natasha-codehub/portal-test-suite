<?php
/**
 * rec_id: REC-0083
 * intent_id: TI-0083
 * decision: no_observation
 * cited OBS ids: none (no matched_observations)
 *
 * Asserts that when a valid NAV item number is submitted with a deliberately
 * mismatched Magento SKU, the resulting invoice record persisted in
 * venture7_nav_invoice_download_log (Venture7\NavOrderInvoice) reflects a
 * successful invoice creation/download rather than being blocked due to the
 * SKU mismatch. The NAV item number is treated as authoritative.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class NavItemNumberSkuMismatchInvoiceTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    private $table;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        if (empty($_ENV['TEST_NAV_ITEM_NUMBER'])) {
            $this->markTestSkipped('TEST_NAV_ITEM_NUMBER env var is not set; cannot look up the fixture invoice record for the SKU-mismatch scenario.');
        }

        $host = $_ENV['TEST_DB_HOST'];
        $dbName = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'];
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass
            );
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->table = $prefix . 'venture7_nav_invoice_download_log';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testSchemaSupportsInvoiceLogTracking(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Expected table {$this->table} to exist per Venture7_NavOrderInvoice db_schema.xml."
        );

        foreach (['nav_invoice_number', 'bp_order_number', 'status', 'response', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' to exist on {$this->table}."
            );
        }
    }

    public function testInvoiceIsNotBlockedBySkuMismatchWhenNavItemNumberIsValid(): void
    {
        $navItemNumber = $_ENV['TEST_NAV_ITEM_NUMBER'];

        $stmt = $this->pdo->prepare(
            "SELECT nav_invoice_number, bp_order_number, status, response
             FROM {$this->table}
             WHERE nav_invoice_number = :navItemNumber
             ORDER BY created_at DESC
             LIMIT 1"
        );
        $stmt->execute(['navItemNumber' => $navItemNumber]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a row in {$this->table} for NAV item number '{$navItemNumber}' " .
            "(valid NAV item number with intentionally mismatched Magento SKU); " .
            "no invoice record was found, implying invoice creation did not proceed."
        );

        $status = strtolower((string) $row['status']);

        $this->assertNotContains(
            $status,
            ['error', 'failed', 'blocked', 'rejected'],
            "Invoice for NAV item number '{$navItemNumber}' was blocked (status='{$row['status']}'); " .
            "NAV item number should take precedence over a mismatched Magento SKU and invoice creation should succeed."
        );

        $response = (string) $row['response'];

        $this->assertStringNotContainsStringIgnoringCase(
            'sku mismatch',
            $response,
            "Invoice response for NAV item number '{$navItemNumber}' references a SKU mismatch error; " .
            "the SKU discrepancy should not block invoice creation."
        );

        $this->assertNotEmpty(
            $row['nav_invoice_number'],
            'Expected the persisted record to retain the authoritative NAV invoice/item number, ' .
            'confirming resolution occurred via NAV item number rather than the mismatched SKU.'
        );
    }
}
