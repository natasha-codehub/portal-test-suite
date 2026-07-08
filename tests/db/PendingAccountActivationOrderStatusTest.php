<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0014
 * intent_id: TI-0014
 * decision: no_observation
 * cited OBS: none
 *
 * Verifies the reconciled behavior for TI-0014: an order placed while the
 * customer account is still pending activation is accepted and created,
 * but persisted with an order status whose label is 'Pending Account
 * Activation'. This is asserted directly against the sales_order and
 * sales_order_status(_label) tables since no direct controller/source for
 * the status-assignment logic was resolvable and no observation cites a bug.
 */
class PendingAccountActivationOrderStatusTest extends TestCase
{
    private ?\PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        $required = [
            'TEST_DB_HOST',
            'TEST_DB_NAME',
            'TEST_DB_USER',
            'TEST_DB_PASS',
            'TEST_PRIMARY_USER_EMAIL',
        ];

        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required environment variable {$var} is not set.");
            }
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $dsn = sprintf(
                'mysql:host=%s;dbname=%s;charset=utf8mb4',
                $_ENV['TEST_DB_HOST'],
                $_ENV['TEST_DB_NAME']
            );
            $this->pdo = new \PDO($dsn, $_ENV['TEST_DB_USER'], $_ENV['TEST_DB_PASS'], [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            ]);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testOrderPlacedByPendingActivationCustomerHasPendingAccountActivationStatus(): void
    {
        $salesOrderTable = $this->prefix . 'sales_order';
        $statusTable = $this->prefix . 'sales_order_status';
        $statusLabelTable = $this->prefix . 'sales_order_status_label';

        // Confirm the sales_order table exists and has a status column (schema sanity check).
        $columnCheck = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.columns '
            . 'WHERE table_schema = ? AND table_name = ? AND column_name = ?'
        );
        $columnCheck->execute([$_ENV['TEST_DB_NAME'], $salesOrderTable, 'status']);
        $this->assertGreaterThan(
            0,
            (int)$columnCheck->fetchColumn(),
            "Expected column 'status' to exist on table {$salesOrderTable}."
        );

        // Find the most recent order placed by the pending-activation test customer.
        $orderStmt = $this->pdo->prepare(
            "SELECT entity_id, status FROM {$salesOrderTable} "
            . 'WHERE customer_email = ? ORDER BY entity_id DESC LIMIT 1'
        );
        $orderStmt->execute([$_ENV['TEST_PRIMARY_USER_EMAIL']]);
        $order = $orderStmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $order,
            'Expected at least one persisted sales_order row for the pending-activation test customer email '
            . '(order must be accepted/created even though the account is not yet activated).'
        );

        $statusCode = $order['status'];
        $this->assertNotEmpty($statusCode, 'Persisted order must have a non-empty status code.');

        // Resolve the human-readable label for that status code, preferring a
        // store-specific override in sales_order_status_label, falling back to
        // the default label in sales_order_status.
        $labelStmt = $this->pdo->prepare(
            "SELECT label FROM {$statusLabelTable} WHERE status = ? LIMIT 1"
        );
        $labelStmt->execute([$statusCode]);
        $label = $labelStmt->fetchColumn();

        if ($label === false) {
            $defaultLabelStmt = $this->pdo->prepare(
                "SELECT label FROM {$statusTable} WHERE status = ? LIMIT 1"
            );
            $defaultLabelStmt->execute([$statusCode]);
            $label = $defaultLabelStmt->fetchColumn();
        }

        $this->assertNotFalse(
            $label,
            "Expected status code '{$statusCode}' to have a configured label in {$statusTable} or {$statusLabelTable}."
        );

        $this->assertSame(
            'Pending Account Activation',
            $label,
            'Order placed before account activation must be assigned the "Pending Account Activation" status label.'
        );
    }
}
