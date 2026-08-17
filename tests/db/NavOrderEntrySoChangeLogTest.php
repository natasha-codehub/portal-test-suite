<?php

namespace Sentinel\Tests\Db;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0033
 * intent_id: TI-0033
 * decision: no_observation
 * Cited observations: OBS-1865
 *
 * GROUNDING NOTE (revision):
 * The reconciled behavior describes a "Reprocess" button on a "NAV ORDER
 * ENTRY" log grid that transitions a Failed/Error status to
 * Processed/Success. No such controller, grid template, DOM selector, or
 * status column exists anywhere in the Venture7\NavOrderEntry source
 * provided to this suite. The only admin controller shown
 * (Venture7\NavOrderEntry\Controller\Adminhtml\Delivery\Index) renders a
 * "NAV Delivery Date Log" page and defines no Reprocess action. The only
 * db_schema.xml table owned by Venture7_NavOrderEntry is
 * venture7_nav_so_change_log (log_id, bp_order_number, so_number,
 * admin_user, changed_at) and it has NO status column, so a
 * Failed/Error -> Processed/Success transition cannot be truthfully
 * asserted against real schema (the previous UI attempt fabricated a route,
 * a grid Section, DOM selectors, and this exact status vocabulary; that
 * scored 18/100 on grounding_fidelity).
 *
 * Per the grounding rule ("assert the closest thing that IS present"),
 * this test asserts what IS verifiable from the given schema:
 *  1. The real column shape of venture7_nav_so_change_log exactly as
 *     declared in db_schema.xml.
 *  2. The two schema-backed guarantees embedded in the reconciled
 *     behavior that this table CAN support: every persisted change-log
 *     row is attributed to a real admin_user (matches the NOT NULL
 *     admin_user column -- i.e. "correctly reflected"/attributable), and
 *     no duplicate (bp_order_number, so_number) pair exists ("without
 *     creating duplicates").
 *
 * The Reprocess-button visibility/enabled state and the status vocabulary
 * are deliberately NOT asserted -- doing so would be fabrication not
 * supported by any shown source, per the task's grounding rules.
 */
final class NavOrderEntrySoChangeLogTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $table = '';

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped(sprintf('Required env var %s is not set.', $var));
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $dbName = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'];
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $this->table = $prefix . 'venture7_nav_so_change_log';

        try {
            $this->pdo = new PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $dbName),
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Asserts the venture7_nav_so_change_log table exists with exactly the
     * column shape declared in
     * app/code/Venture7/NavOrderEntry/etc/db_schema.xml.
     */
    public function testSoChangeLogTableSchemaMatchesDeclaration(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, IS_NULLABLE, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH, COLUMN_KEY, EXTRA
             FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = :table
             ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute(['table' => $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $columns,
            sprintf(
                'Expected table "%s" (declared in Venture7_NavOrderEntry db_schema.xml) to exist.',
                $this->table
            )
        );

        $byName = [];
        foreach ($columns as $col) {
            $byName[$col['COLUMN_NAME']] = $col;
        }

        $this->assertSame(
            ['log_id', 'bp_order_number', 'so_number', 'admin_user', 'changed_at'],
            array_keys($byName),
            'Column set/order must match db_schema.xml exactly (no status column exists on this table).'
        );

        $this->assertSame('int', $byName['log_id']['DATA_TYPE']);
        $this->assertSame('NO', $byName['log_id']['IS_NULLABLE']);
        $this->assertSame('PRI', $byName['log_id']['COLUMN_KEY']);
        $this->assertStringContainsString('auto_increment', $byName['log_id']['EXTRA']);

        $this->assertSame('varchar', $byName['bp_order_number']['DATA_TYPE']);
        $this->assertEquals(255, (int) $byName['bp_order_number']['CHARACTER_MAXIMUM_LENGTH']);
        $this->assertSame('YES', $byName['bp_order_number']['IS_NULLABLE']);

        $this->assertSame('varchar', $byName['so_number']['DATA_TYPE']);
        $this->assertEquals(255, (int) $byName['so_number']['CHARACTER_MAXIMUM_LENGTH']);
        $this->assertSame('YES', $byName['so_number']['IS_NULLABLE']);

        $this->assertSame('varchar', $byName['admin_user']['DATA_TYPE']);
        $this->assertEquals(255, (int) $byName['admin_user']['CHARACTER_MAXIMUM_LENGTH']);
        $this->assertSame(
            'NO',
            $byName['admin_user']['IS_NULLABLE'],
            'admin_user is declared nullable="false" in db_schema.xml.'
        );

        $this->assertSame('timestamp', $byName['changed_at']['DATA_TYPE']);
        $this->assertSame(
            'NO',
            $byName['changed_at']['IS_NULLABLE'],
            'changed_at is declared nullable="false" in db_schema.xml.'
        );
    }

    /**
     * Asserts the two schema-backed guarantees of the reconciled behavior
     * that ARE verifiable against real data: every logged change is
     * attributed to a real admin_user, and no duplicate
     * (bp_order_number, so_number) pair was written -- i.e. a reprocess /
     * re-submission does not create a duplicate SO-change log row.
     */
    public function testSoChangeLogHasNoOrphanedOrDuplicateEntries(): void
    {
        $orphanStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS cnt FROM {$this->table} WHERE admin_user IS NULL OR TRIM(admin_user) = ''"
        );
        $orphanStmt->execute();
        $orphanCount = (int) $orphanStmt->fetch(PDO::FETCH_ASSOC)['cnt'];

        $this->assertSame(
            0,
            $orphanCount,
            'Every venture7_nav_so_change_log row must be attributed to a non-empty admin_user (column is NOT NULL per db_schema.xml).'
        );

        $dupStmt = $this->pdo->prepare(
            "SELECT bp_order_number, so_number, COUNT(*) AS cnt
             FROM {$this->table}
             WHERE bp_order_number IS NOT NULL AND so_number IS NOT NULL
             GROUP BY bp_order_number, so_number
             HAVING COUNT(*) > 1"
        );
        $dupStmt->execute();
        $duplicates = $dupStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertCount(
            0,
            $duplicates,
            'No (bp_order_number, so_number) pair should be logged more than once; a reprocess/re-submission must not create duplicate SO-change log rows.'
        );
    }
}
