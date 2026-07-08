<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0319
 * intent_id: TI-0319
 * decision: no_observation
 * cited OBS ids: (none — no matched observations)
 *
 * TI-0319 / REC-0319 asserts PCI DSS compliance of the Legacy API v2019-05 module
 * post-upgrade: no cardholder data (PAN/CVV/track data) stored in plaintext in the
 * database or logs. No production log observations matched this intent, and no
 * Legacy API source/schema was resolvable, so this test grounds the assertion in
 * the observable, persisted-data outcome using Magento's standard payment
 * persistence table rather than inventing Legacy API internals.
 */
class LegacyApiPciCompliancePlaintextCardDataTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $paymentTable;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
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
            return;
        }

        $this->paymentTable = $prefix . 'sales_order_payment';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Sanity check: the payment table this compliance check depends on must exist
     * in the connected schema, otherwise the plaintext-PAN assertion below would be
     * a false pass.
     */
    public function testPaymentTableExists(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
        }

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables ' .
            'WHERE table_schema = ? AND table_name = ?'
        );
        $stmt->execute([$_ENV['TEST_DB_NAME'], $this->paymentTable]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse($row, 'Failed to query information_schema.tables.');
        $this->assertSame(
            1,
            (int) $row['cnt'],
            sprintf('Expected table %s to exist in schema %s.', $this->paymentTable, $_ENV['TEST_DB_NAME'])
        );
    }

    /**
     * Core PCI DSS assertion: no full PAN (cc_number) or CVV (cc_cid) is persisted
     * in plaintext in the payment table used by orders placed via the Legacy API.
     */
    public function testNoPlaintextCardholderDataPersisted(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
        }

        // Confirm the columns we are checking actually exist before asserting
        // on their contents, so a schema drift produces a clear skip, not a
        // false-positive pass.
        $colStmt = $this->pdo->prepare(
            'SELECT column_name FROM information_schema.columns ' .
            'WHERE table_schema = ? AND table_name = ? AND column_name IN (\'cc_number\', \'cc_cid\')'
        );
        $colStmt->execute([$_ENV['TEST_DB_NAME'], $this->paymentTable]);
        $foundColumns = $colStmt->fetchAll(PDO::FETCH_COLUMN);

        if (count($foundColumns) === 0) {
            $this->markTestSkipped(
                sprintf('Neither cc_number nor cc_cid column present on %s; cannot assert plaintext-PAN absence.', $this->paymentTable)
            );
        }

        $conditions = [];
        if (in_array('cc_number', $foundColumns, true)) {
            $conditions[] = "(cc_number IS NOT NULL AND cc_number <> '')";
        }
        if (in_array('cc_cid', $foundColumns, true)) {
            $conditions[] = "(cc_cid IS NOT NULL AND cc_cid <> '')";
        }

        $sql = sprintf(
            'SELECT COUNT(*) AS cnt FROM `%s` WHERE %s',
            $this->paymentTable,
            implode(' OR ', $conditions)
        );

        $stmt = $this->pdo->query($sql);
        $this->assertNotFalse($stmt, 'Failed to execute plaintext cardholder data query.');
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertSame(
            0,
            (int) $row['cnt'],
            sprintf(
                'Found %d row(s) in %s with a non-empty plaintext cc_number/cc_cid value; ' .
                'PCI DSS requires PAN and CVV to never be stored in plaintext.',
                (int) $row['cnt'],
                $this->paymentTable
            )
        );
    }
}
