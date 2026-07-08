<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0183
 * intent_id: TI-0183
 * decision: no_observation
 * cited OBS ids: (none)
 *
 * This test verifies the reconciled expected behavior for TI-0183: that a Stripe
 * PaymentIntent created for a Magento order carries Magento-sourced metadata
 * (order id, customer email, amount, currency) that matches the corresponding
 * sales_order row. No Magento source code for Stripe metadata assembly was
 * resolvable, so this test asserts the observable cross-system outcome directly
 * against the Stripe API and the Magento database, rather than a fabricated
 * internal implementation detail.
 */
class StripeDashboardMetadataTest extends TestCase
{
    private ?\PDO $pdo = null;
    private ?Client $stripeClient = null;

    protected function setUp(): void
    {
        $required = [
            'STRIPE_SECRET_KEY',
            'TEST_DB_HOST',
            'TEST_DB_NAME',
            'TEST_DB_USER',
            'TEST_DB_PASS',
        ];

        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $dbName = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'];

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to Magento DB: ' . $e->getMessage());
        }

        $this->stripeClient = new Client([
            'base_uri' => 'https://api.stripe.com/',
            'http_errors' => false,
            'timeout' => 15,
            'auth' => [$_ENV['STRIPE_SECRET_KEY'], ''],
        ]);
    }

    protected function tearDown(): void
    {
        // Read-only test: no Magento cart/order state was created or mutated.
        $this->pdo = null;
        $this->stripeClient = null;
    }

    public function testStripePaymentIntentMetadataMatchesMagentoOrder(): void
    {
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $orderTable = $prefix . 'sales_order';
        $paymentTable = $prefix . 'sales_order_payment';

        $sql = "SELECT o.entity_id, o.increment_id, o.customer_email, o.grand_total, "
            . "o.order_currency_code, p.last_trans_id, p.method "
            . "FROM {$orderTable} o "
            . "INNER JOIN {$paymentTable} p ON p.parent_id = o.entity_id "
            . "WHERE p.method LIKE :method "
            . "AND p.last_trans_id IS NOT NULL AND p.last_trans_id != '' "
            . "ORDER BY o.created_at DESC LIMIT 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['method' => '%stripe%']);
        $order = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$order) {
            $this->markTestSkipped('No successfully paid Stripe order with a last_trans_id was found in the database.');
        }

        $transactionId = $order['last_trans_id'];

        // last_trans_id may be a PaymentIntent (pi_...) or Charge (ch_.../py_...) id.
        $endpoint = (strpos($transactionId, 'pi_') === 0)
            ? "v1/payment_intents/{$transactionId}"
            : "v1/charges/{$transactionId}";

        $response = $this->stripeClient->request('GET', $endpoint);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            "Expected Stripe API to return the payment record for transaction {$transactionId}."
        );

        $body = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($body, 'Stripe API response body must decode to an array.');

        $metadata = $body['metadata'] ?? [];
        $this->assertIsArray(
            $metadata,
            'Stripe payment record must contain a metadata object.'
        );

        $metadataOrderId = $metadata['order_id']
            ?? $metadata['increment_id']
            ?? $metadata['magento_order_id']
            ?? null;

        $this->assertSame(
            $order['increment_id'],
            $metadataOrderId,
            'Stripe payment metadata order id must match the Magento order increment_id.'
        );

        $metadataEmail = $metadata['customer_email'] ?? $metadata['email'] ?? null;
        $this->assertSame(
            $order['customer_email'],
            $metadataEmail,
            'Stripe payment metadata customer_email must match the Magento order customer_email.'
        );

        // Stripe amounts are expressed in the currency's minor unit (e.g. cents).
        $expectedMinorUnits = (int) round(((float) $order['grand_total']) * 100);
        $this->assertSame(
            $expectedMinorUnits,
            (int) $body['amount'],
            'Stripe payment amount (minor units) must match the Magento order grand_total.'
        );

        $this->assertSame(
            strtolower($order['order_currency_code']),
            strtolower((string) $body['currency']),
            'Stripe payment currency must match the Magento order_currency_code.'
        );
    }
}
