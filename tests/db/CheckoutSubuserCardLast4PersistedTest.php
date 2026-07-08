<?php
/**
 * rec_id: REC-0168
 * intent_id: TI-0168
 * decision: behavior_regressed
 * OBS: OBS-0015, OBS-0002
 *
 * Regression test: Venture7/Stripe/Helper/Card.php throws
 * "Attempt to read property last4 on null" (OBS-0015) and the
 * payment_methods.phtml template throws "Undefined array key exp_month"
 * (OBS-0002) when rendering saved Stripe cards. Both defects can cause the
 * credit-card last-four digits to be missing/garbled on the completed
 * order, even though the reconciled spec requires the newly added card's
 * last-four digits to be present and non-null on the order (and reflected
 * on its invoice) after checkout.
 *
 * This test asserts, directly against the database, that the most recent
 * order for the test customer has a non-null, correctly-formatted
 * sales_order_payment.cc_last_4 value, that an invoice row exists for that
 * order, and that the underlying card metadata used for rendering is not
 * missing the exp_month key.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class CheckoutSubuserCardLast4PersistedTest extends TestCase
{
    private ?\PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS', 'TEST_PRIMARY_USER_EMAIL'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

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

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Locates the most recently placed order for the configured test
     * customer email and asserts the persisted card last-four digits are
     * present, non-null, and correctly shaped, plus that a matching invoice
     * row was created for that order.
     */
    public function testCompletedOrderPersistsNonNullCardLast4AndInvoiceExists(): void
    {
        $orderTable = $this->prefix . 'sales_order';
        $paymentTable = $this->prefix . 'sales_order_payment';
        $invoiceTable = $this->prefix . 'sales_invoice';

        $stmt = $this->pdo->prepare(
            "SELECT o.entity_id, o.increment_id, p.cc_last_4, p.method
             FROM {$orderTable} o
             INNER JOIN {$paymentTable} p ON p.parent_id = o.entity_id
             WHERE o.customer_email = :email
             ORDER BY o.entity_id DESC
             LIMIT 1"
        );
        $stmt->execute(['email' => $_ENV['TEST_PRIMARY_USER_EMAIL']]);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$order) {
            $this->markTestSkipped('No completed order found for TEST_PRIMARY_USER_EMAIL to assert against.');
        }

        // Regression guard for OBS-0015: Card.php reading ->last4 on a null
        // Stripe PaymentMethod object must not leave cc_last_4 null/empty on
        // the persisted order payment record.
        $this->assertNotNull(
            $order['cc_last_4'],
            'sales_order_payment.cc_last_4 must not be NULL on the completed order (regression: Card.php "Attempt to read property last4 on null").'
        );
        $this->assertMatchesRegularExpression(
            '/^\d{4}$/',
            (string) $order['cc_last_4'],
            'cc_last_4 must be exactly four digits, not an empty/garbled value caused by the null last4 warning.'
        );

        // The invoice for this order must also exist so the last-four
        // digits are available for invoice display, per the reconciled spec.
        $invStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS cnt FROM {$invoiceTable} WHERE order_id = :order_id"
        );
        $invStmt->execute(['order_id' => $order['entity_id']]);
        $invoiceCount = (int) $invStmt->fetchColumn();

        $this->assertGreaterThan(
            0,
            $invoiceCount,
            "Expected at least one sales_invoice row for order entity_id {$order['entity_id']} so the card last4 is reflected on the invoice."
        );
    }

    /**
     * Regression guard for OBS-0002: the exp_month/exp_year data backing
     * the saved-card rendering in payment_methods.phtml must be present in
     * the underlying Stripe card record used to complete the order, not an
     * undefined array key that would render blank/garbled expiry text.
     */
    public function testOrderPaymentAdditionalInformationContainsCardMetadataWithoutUndefinedKeys(): void
    {
        $orderTable = $this->prefix . 'sales_order';
        $paymentTable = $this->prefix . 'sales_order_payment';

        $stmt = $this->pdo->prepare(
            "SELECT p.additional_information
             FROM {$orderTable} o
             INNER JOIN {$paymentTable} p ON p.parent_id = o.entity_id
             WHERE o.customer_email = :email
             ORDER BY o.entity_id DESC
             LIMIT 1"
        );
        $stmt->execute(['email' => $_ENV['TEST_PRIMARY_USER_EMAIL']]);
        $raw = $stmt->fetchColumn();

        if ($raw === false || $raw === null) {
            $this->markTestSkipped('No sales_order_payment.additional_information found to assert against.');
        }

        $info = json_decode($raw, true);
        $this->assertIsArray(
            $info,
            'additional_information must decode to a JSON array/object.'
        );

        // If card metadata is present, it must not be missing the expiry
        // month key -- the absence of this key is exactly what triggers the
        // "Undefined array key exp_month" warning in payment_methods.phtml.
        if (isset($info['card']) && is_array($info['card'])) {
            $this->assertArrayHasKey(
                'exp_month',
                $info['card'],
                'Saved card metadata must include exp_month to avoid the undefined array key warning during rendering.'
            );
        }
    }
}
