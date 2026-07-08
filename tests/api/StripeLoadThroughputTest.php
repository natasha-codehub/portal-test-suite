<?php
/**
 * rec_id: REC-0316
 * intent_id: TI-0316
 * decision: no_observation
 * cited OBS ids: none (matched_observations empty; OBS-0006, OBS-0007, OBS-0013, OBS-0017, OBS-0020, OBS-0021, OBS-0022, OBS-0033, OBS-0034, OBS-0038 were reviewed and found to be unrelated organic card declines, not a load-test run)
 *
 * This test drives Magento's guest-cart REST checkout flow repeatedly using the Stripe
 * test success card (4242 4242 4242 4242, represented here as a pre-generated test-mode
 * Stripe payment method nonce/token) to approximate the intent's 100-payments/minute
 * load scenario. It asserts the OBSERVABLE outcome only: HTTP status/shape of each order
 * placement and total elapsed wall-clock time for the run, per the reconciled expectation
 * that all 100 payments succeed with 0 failures under sustained throughput.
 *
 * No direct Stripe/checkout controller source was resolvable for this store, so no
 * Magento internals are asserted -- only the guest-cart REST contract
 * (POST /rest/V1/guest-carts, .../items, .../shipping-information, .../payment-information).
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class StripeLoadThroughputTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string[] guest cart ids created during the run, for best-effort bookkeeping */
    private $createdCartIds = [];

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $paymentMethodCode = $_ENV['STRIPE_PAYMENT_METHOD_CODE'] ?? null;
        $stripeTestToken = $_ENV['STRIPE_TEST_CARD_TOKEN'] ?? null;
        $sku = $_ENV['STRIPE_TEST_PRODUCT_SKU'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }
        if (!$paymentMethodCode) {
            $this->markTestSkipped('STRIPE_PAYMENT_METHOD_CODE not set; cannot exercise Stripe checkout.');
        }
        if (!$stripeTestToken) {
            $this->markTestSkipped('STRIPE_TEST_CARD_TOKEN not set (expected a pre-generated Stripe test-mode token for card 4242 4242 4242 4242).');
        }
        if (!$sku) {
            $this->markTestSkipped('STRIPE_TEST_PRODUCT_SKU not set; a purchasable, in-stock SKU is required to drive checkout.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 10,
        ]);
    }

    protected function tearDown(): void
    {
        // Guest carts convert to orders on success; there is no guest-accessible
        // delete endpoint, so cleanup is best-effort / informational only.
        $this->createdCartIds = [];
    }

    public function testHundredStripePaymentsPerMinuteAllSucceed(): void
    {
        $paymentMethodCode = $_ENV['STRIPE_PAYMENT_METHOD_CODE'];
        $stripeTestToken = $_ENV['STRIPE_TEST_CARD_TOKEN'];
        $sku = $_ENV['STRIPE_TEST_PRODUCT_SKU'];

        $targetCount = 100;
        $targetWindowSeconds = 60;

        $failures = [];
        $successCount = 0;

        $start = microtime(true);

        for ($i = 0; $i < $targetCount; $i++) {
            $result = $this->placeOneStripeOrder($paymentMethodCode, $stripeTestToken, $sku);
            if ($result['success']) {
                $successCount++;
            } else {
                $failures[] = $result;
            }
        }

        $elapsed = microtime(true) - $start;

        $this->assertSame(
            [],
            $failures,
            sprintf(
                'Expected 0 failed Stripe transactions out of %d attempts; got %d failure(s): %s',
                $targetCount,
                count($failures),
                json_encode(array_slice($failures, 0, 5))
            )
        );

        $this->assertSame($targetCount, $successCount, 'Expected all attempted payments to succeed with 0 failed transactions.');

        $this->assertLessThanOrEqual(
            $targetWindowSeconds,
            $elapsed,
            sprintf(
                'Expected %d Stripe payments to complete within %d seconds (sustained throughput), took %.2fs.',
                $targetCount,
                $targetWindowSeconds,
                $elapsed
            )
        );
    }

    /**
     * Drives one guest checkout end-to-end via Magento's guest-cart REST API using the
     * Stripe test success card token, returning an observable success/failure result.
     *
     * @return array{success: bool, step?: string, status?: int, body?: string}
     */
    private function placeOneStripeOrder(string $paymentMethodCode, string $stripeTestToken, string $sku): array
    {
        // 1. Create guest cart
        $createResp = $this->client->post('rest/V1/guest-carts', [
            'json' => new \stdClass(),
        ]);
        if ($createResp->getStatusCode() !== 200) {
            return ['success' => false, 'step' => 'create-cart', 'status' => $createResp->getStatusCode(), 'body' => (string)$createResp->getBody()];
        }
        $cartId = trim((string)$createResp->getBody(), "\" \n\r\t");
        $this->createdCartIds[] = $cartId;

        // 2. Add item to cart
        $addItemResp = $this->client->post("rest/V1/guest-carts/{$cartId}/items", [
            'json' => [
                'cartItem' => [
                    'sku' => $sku,
                    'qty' => 1,
                    'quote_id' => $cartId,
                ],
            ],
        ]);
        if (!in_array($addItemResp->getStatusCode(), [200], true)) {
            return ['success' => false, 'step' => 'add-item', 'status' => $addItemResp->getStatusCode(), 'body' => (string)$addItemResp->getBody()];
        }

        $address = [
            'region' => 'CA',
            'region_id' => 12,
            'country_id' => 'US',
            'street' => ['1 Load Test Way'],
            'postcode' => '90001',
            'city' => 'Los Angeles',
            'firstname' => 'Load',
            'lastname' => 'Tester',
            'email' => 'stripe-load-test@example.com',
            'telephone' => '5555550100',
        ];

        // 3. Set shipping information (also returns available payment methods)
        $shippingResp = $this->client->post("rest/V1/guest-carts/{$cartId}/shipping-information", [
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $address,
                    'billing_address' => $address,
                    'shipping_method_code' => 'flatrate',
                    'shipping_carrier_code' => 'flatrate',
                ],
            ],
        ]);
        if ($shippingResp->getStatusCode() !== 200) {
            return ['success' => false, 'step' => 'shipping-information', 'status' => $shippingResp->getStatusCode(), 'body' => (string)$shippingResp->getBody()];
        }

        // 4. Set payment information and place order using the Stripe test success card token
        $paymentResp = $this->client->post("rest/V1/guest-carts/{$cartId}/payment-information", [
            'json' => [
                'email' => 'stripe-load-test@example.com',
                'paymentMethod' => [
                    'method' => $paymentMethodCode,
                    'additional_data' => [
                        'cc_token' => $stripeTestToken,
                    ],
                ],
                'billingAddress' => $address,
            ],
        ]);

        if ($paymentResp->getStatusCode() !== 200) {
            return ['success' => false, 'step' => 'payment-information', 'status' => $paymentResp->getStatusCode(), 'body' => (string)$paymentResp->getBody()];
        }

        $orderId = trim((string)$paymentResp->getBody(), "\" \n\r\t");
        if ($orderId === '' || !is_numeric($orderId)) {
            return ['success' => false, 'step' => 'order-id-shape', 'status' => $paymentResp->getStatusCode(), 'body' => (string)$paymentResp->getBody()];
        }

        return ['success' => true];
    }
}
