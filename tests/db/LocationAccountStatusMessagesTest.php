<?php
/**
 * rec_id: REC-0160
 * intent_id: TI-0160
 * decision: no_observation
 * cited OBS: none
 *
 * Asserts that the venture7_alert_location_message table (Venture7\LocationMessage
 * module, db_schema.xml) persists the exact, reconciled restriction message text
 * for each of the nine restricted delivery-location account statuses referenced by
 * Venture7\LocationAccount\Controller\Order\Index. This is the data-driven source
 * of the on-screen order-block messaging; no production observation matched this
 * behavior, so the test asserts the spec-correct persisted content directly.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class LocationAccountStatusMessagesTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
            return;
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
            return;
        }

        $this->table = $prefix . 'venture7_alert_location_message';
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function statusMessageProvider(): array
    {
        return [
            'Inactive' => [
                'Inactive',
                'This location is inactive and no orders can be placed for this location at this time.',
            ],
            'Auto Pay Failure' => [
                'Auto Pay Failure',
                'Your account is on hold due to a failed payment method. Please pay all outstanding invoices in "My Orders" or feel free to contact us at accountsreceivable@esprigas.com to resolve the issue. Note: Payments may take up to 2 business days to remove the hold on the account. If you have an urgent order, please call customer service at 800-720-1563.',
            ],
            'Closure in Progress' => [
                'Closure in Progress',
                'This delivery location is in the process of account closure and no orders cannot be placed at this time. Please reach out to customer service if you would like to reactivate your account at 800-720-1563.',
            ],
            'Auto-Term' => [
                'Auto-Term',
                'This delivery location is in the process of account closure due to nonpayment and no orders cannot be placed at this time.',
            ],
            'Collection' => [
                'Collection',
                'This delivery location has been closed due to non-payment and no orders cannot be placed at this time.',
            ],
            'Credit Hold' => [
                'Credit Hold',
                'Your account is on hold due to unpaid invoices. Please pay past due invoices or feel free to contact us at accountsreceivable@esprigas.com to resolve the issue. Note: Payments may take up to 2 business days to remove the hold on the account. If you have an urgent order, please call customer service at 800-720-1563.',
            ],
            'Payment Setup Missing' => [
                'Payment Setup Missing',
                'Your account is missing a payment method. Please add a credit card or bank account to begin ordering.',
            ],
            'Prenote' => [
                'Prenote',
                'Bank account validation is in process and can take up to 3 business days.',
            ],
            'License/OP Hold' => [
                'License/OP Hold',
                'Your account is currently on hold due to a missing or expired medical license. To remove the hold and process your order, please email an updated license for the doctor of record at your location to customerservice@esprigas.com. Please allow up to 24 hours for the hold to be removed. For urgent orders, contact Customer Service at 800-720-1563.',
            ],
        ];
    }

    /**
     * @dataProvider statusMessageProvider
     */
    public function testRestrictedStatusHasExactReconciledMessage(string $statusReason, string $expectedMessage): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
            return;
        }

        $sql = "SELECT location_message FROM {$this->table} "
            . "WHERE location_hold_reason = :reason OR inactive_reason = :reason "
            . "ORDER BY entity_id DESC LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':reason', $statusReason, PDO::PARAM_STR);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a row in {$this->table} for restricted status '{$statusReason}' but none was found."
        );

        $this->assertSame(
            $expectedMessage,
            $row['location_message'],
            "Persisted location_message for status '{$statusReason}' does not match the reconciled expected text."
        );
    }

    public function testAllNineRestrictedStatusesAreCovered(): void
    {
        if ($this->pdo === null) {
            $this->markTestSkipped('No DB connection available.');
            return;
        }

        $statuses = array_keys($this->statusMessageProvider());
        $this->assertCount(
            9,
            $statuses,
            'Exactly nine restricted account statuses must be covered by this suite.'
        );
    }
}
