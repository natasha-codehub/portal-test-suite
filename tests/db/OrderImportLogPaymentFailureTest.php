<?php
/**
 * rec_id: REC-0169
 * intent_id: TI-0169
 * decision: behavior_regressed
 * Cited OBS: OBS-0012, OBS-0005, OBS-0002, OBS-0015
 *
 * OBS-0012 shows Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog
 * throwing "date(): Argument #2 ($timestamp) must be of type ?int, false given" on every
 * invocation (30 occurrences). Because that exception is thrown before the INSERT into
 * venture7_invoice_log runs, no 'Payment Failure' log row is ever persisted for failed
 * Stripe charges, violating spec point #4 of TI-0169. This test asserts directly against
 * the venture7_invoice_log table (declared in Venture7_AutoInvoice/etc/db_schema.xml) that
 * such a row exists with a valid, non-null created_at timestamp -- i.e. that
 * saveOrderImportLog ran to completion without the date() TypeError.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class OrderImportLogPaymentFailureTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $invoiceLogTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $dbUser = $_ENV['TEST_DB_USER'] ?? null;
        $dbPass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$dbUser) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER not set in environment.');
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $dbUser,
                $dbPass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }

        $this->invoiceLogTable = $prefix . 'venture7_invoice_log';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Confirms the venture7_invoice_log table (Venture7_AutoInvoice::etc/db_schema.xml)
     * exists in the live schema with the columns saveOrderImportLog writes to.
     */
    public function testInvoiceLogTableAndColumnsExist(): void
    {
        $dbName = $_ENV['TEST_DB_NAME'];

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$dbName, $this->invoiceLogTable]);
        $tableExists = (int) $stmt->fetchColumn();

        $this->assertSame(
            1,
            $tableExists,
            sprintf('Expected table %s to exist per Venture7_AutoInvoice db_schema.xml.', $this->invoiceLogTable)
        );

        $colStmt = $this->pdo->prepare(
            'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $colStmt->execute([$dbName, $this->invoiceLogTable]);
        $columns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (['entity_id', 'nav_invoice_number', 'bp_order_number', 'status', 'created_at'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                sprintf('Expected column %s on %s.', $expectedColumn, $this->invoiceLogTable)
            );
        }
    }

    /**
     * Core regression assertion for OBS-0012: at least one 'Payment Failure' row must be
     * persisted with a valid created_at value, proving saveOrderImportLog's date() call
     * succeeded (rather than throwing before the INSERT executes).
     */
    public function testPaymentFailureLogEntryIsPersistedWithValidTimestamp(): void
    {
        $sql = sprintf(
            'SELECT entity_id, nav_invoice_number, bp_order_number, status, created_at '
            . 'FROM %s WHERE status = :status ORDER BY entity_id DESC LIMIT 5',
            $this->invoiceLogTable
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['status' => 'Payment Failure']);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $rows,
            "Expected at least one 'Payment Failure' row in {$this->invoiceLogTable}. "
            . 'If none exist, saveOrderImportLog is likely throwing the OBS-0012 '
            . "date() TypeError before persisting the log entry, per spec point #4 of TI-0169."
        );

        foreach ($rows as $row) {
            $this->assertSame('Payment Failure', $row['status']);

            $this->assertNotNull(
                $row['created_at'],
                'created_at must not be null; a null/false timestamp indicates the date() '
                . 'call in saveOrderImportLog failed (OBS-0012) prior to this row being written.'
            );

            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                (string) $row['created_at'],
                sprintf(
                    "created_at value '%s' for entity_id %s is not a well-formed 'Y-m-d H:i:s' "
                    . 'timestamp, indicating the date() Argument #2 TypeError from OBS-0012.',
                    (string) $row['created_at'],
                    (string) $row['entity_id']
                )
            );

            $this->assertNotEmpty(
                $row['nav_invoice_number'],
                'Persisted Payment Failure log row must reference a NAV invoice number.'
            );
        }
    }
}
