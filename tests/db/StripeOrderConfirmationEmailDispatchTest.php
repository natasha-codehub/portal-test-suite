<?php
/**
 * rec_id: REC-0191
 * intent_id: TI-0191
 * decision: behavior_regressed
 * Cited observations: OBS-0016
 *
 * OBS-0016: SendGrid rejected outbound Magento transactional mail with
 *   "550 The from address does not match a verified Sender Identity"
 * (6 occurrences, 2026-06-23). This is the exact transport used to deliver
 * Stripe payment/order confirmation emails.
 *
 * Magento's Magento\Sales\Model\Order\Email\Sender only persists
 * sales_order.email_sent = 1 AFTER a successful call to the mail transport
 * (Magento\Framework\Mail\TransportInterface::sendMessage()). When SendGrid
 * rejects the message with SMTP 550, the transport throws and email_sent is
 * never flipped to 1 for that order. This test asserts, directly against the
 * persisted sales_order / sales_order_payment rows for the most recent Stripe
 * order placed by the registered test customer, that:
 *   (a) the Stripe payment actually completed (order state is processing or
 *       complete, not left in pending_payment/canceled), and
 *   (b) the confirmation email was actually dispatched (email_sent = 1) —
 *       not merely queued or assumed sent.
 * It also asserts the transactional From-address
 * (trans_email/ident_general/email) — the exact setting implicated by
 * OBS-0016's "unverified Sender Identity" rejection — is configured
 * (non-empty), without comparing it to any externally invented oracle value.
 *
 * Precondition (per TI-0191 test_data_hints): a Stripe sandbox payment using
 * a test card (e.g. 4242 4242 4242 4242) has already been placed for the
 * customer identified by TEST_PRIMARY_USER_EMAIL prior to running this test.
 */

namespace Sentinel\Tests\Db;

use PDO;
use PHPUnit\Framework\TestCase;

class StripeOrderConfirmationEmailDispatchTest extends TestCase
{
    /** @var PDO|null */
    private $pdo;

    /** @var string */
    private $prefix;

    /** @var string */
    private $customerEmail;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS not set.');
        }

        if (!$email) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL not set.');
        }

        $this->customerEmail = $email;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test DB: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testMostRecentStripeOrderPaymentSucceeded(): void
    {
        $order = $this->fetchMostRecentStripeOrder();

        $this->assertNotFalse(
            $order,
            "No Stripe order found in '{$this->prefix}sales_order' joined to "
            . "'{$this->prefix}sales_order_payment' (method LIKE '%stripe%') for customer_email "
            . "'{$this->customerEmail}'. A completed Stripe sandbox payment for this customer is a "
            . 'precondition of this test (see TI-0191 test_data_hints).'
        );

        $this->assertContains(
            $order['state'],
            ['processing', 'complete'],
            "Most recent Stripe order (increment_id={$order['increment_id']}) is in state "
            . "'{$order['state']}', expected 'processing' or 'complete'. The Stripe payment did not "
            . 'complete successfully, so no confirmation email should be expected yet.'
        );
    }

    public function testMostRecentStripeOrderConfirmationEmailWasDispatched(): void
    {
        $order = $this->fetchMostRecentStripeOrder();

        $this->assertNotFalse(
            $order,
            "No Stripe order found in '{$this->prefix}sales_order' joined to "
            . "'{$this->prefix}sales_order_payment' (method LIKE '%stripe%') for customer_email "
            . "'{$this->customerEmail}'."
        );

        $this->assertSame(
            '1',
            (string)$order['email_sent'],
            "Order {$order['increment_id']} (state='{$order['state']}', payment_method='{$order['method']}') "
            . "has sales_order.email_sent = '{$order['email_sent']}', expected '1'. "
            . 'Magento only sets email_sent=1 after Magento\\Sales\\Model\\Order\\Email\\Sender successfully '
            . 'hands the message to the mail transport. This false/0 value reproduces OBS-0016: SendGrid '
            . 'rejecting the message with SMTP 550 "The from address does not match a verified Sender '
            . 'Identity", meaning the payment confirmation email was never actually delivered to the customer.'
        );
    }

    public function testTransactionalSenderIdentityIsConfigured(): void
    {
        $table = $this->prefix . 'core_config_data';

        $schemaStmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt FROM information_schema.tables '
            . 'WHERE table_schema = DATABASE() AND table_name = ?'
        );
        $schemaStmt->execute([$table]);
        $tableExists = (int)$schemaStmt->fetch(PDO::FETCH_ASSOC)['cnt'];
        $this->assertSame(1, $tableExists, "Expected table '{$table}' to exist in the database.");

        $stmt = $this->pdo->prepare(
            "SELECT value FROM {$table} "
            . "WHERE path = :path AND scope = 'default' AND scope_id = 0 "
            . 'ORDER BY config_id DESC LIMIT 1'
        );
        $stmt->execute(['path' => 'trans_email/ident_general/email']);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected a {$table} row for path 'trans_email/ident_general/email' at default scope. "
            . 'Without a configured From address, every transactional email (including Stripe payment '
            . 'confirmations) has no sender identity to send from.'
        );

        $configuredSender = trim((string)$row['value']);

        $this->assertNotEmpty(
            $configuredSender,
            "Config path 'trans_email/ident_general/email' is present but empty. An empty/blank From "
            . 'address is exactly the class of misconfiguration that causes SendGrid to reject mail with '
            . '"550 The from address does not match a verified Sender Identity" (OBS-0016).'
        );
    }

    /**
     * @return array<string,mixed>|false
     */
    private function fetchMostRecentStripeOrder()
    {
        $orderTable = $this->prefix . 'sales_order';
        $paymentTable = $this->prefix . 'sales_order_payment';

        $stmt = $this->pdo->prepare(
            "SELECT o.entity_id, o.increment_id, o.state, o.status, o.customer_email, o.email_sent, "
            . 'p.method '
            . "FROM {$orderTable} o "
            . "INNER JOIN {$paymentTable} p ON p.parent_id = o.entity_id "
            . 'WHERE o.customer_email = :email AND p.method LIKE :method '
            . 'ORDER BY o.entity_id DESC LIMIT 1'
        );
        $stmt->execute([
            'email' => $this->customerEmail,
            'method' => '%stripe%',
        ]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }
}
