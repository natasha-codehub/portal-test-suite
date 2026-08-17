<?php
/**
 * rec_id: REC-0317
 * intent_id: TI-0317
 * decision: no_observation
 * cited OBS: none (no_observation - no matched production observations)
 *
 * Simulates a payment gateway timeout/failure during checkout payment submission
 * and asserts the system degrades gracefully: a structured, user-friendly JSON
 * error is returned (not a raw technical exception/stack trace), the cart is not
 * converted to an order (remains active), and the cart contents are left intact
 * so the user can retry payment.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class PaymentGatewayTimeoutGracefulHandlingTest extends TestCase
{
    private Client $client;
    private ?string $customerToken = null;
    private ?string $cartId = null;
    private ?int $addedItemId = null;
    private ?string $baseUrl = null;
    private ?string $sku = null;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        $this->sku = $_ENV['TEST_PRODUCT_SKU'] ?? null;

        if (!$this->baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required env vars MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD are not set.');
        }

        if (!$this->sku) {
            $this->markTestSkipped('Required env var TEST_PRODUCT_SKU is not set; a valid, purchasable product SKU is needed to build the cart.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate as the primary customer
        $tokenResponse = $this->client->request('POST', 'rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate primary test customer; skipping gateway-timeout test.');
        }

        $bodyRaw = (string) $tokenResponse->getBody();
        $this->customerToken = trim($bodyRaw, "\"\n\r \t");

        if (!$this->customerToken) {
            $this->markTestSkipped('Customer token was empty; cannot proceed.');
        }

        // Ensure/create an active cart for the customer
        $cartResponse = $this->client->request('POST', 'rest/V1/carts/mine', [
            'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
        ]);

        if (in_array($cartResponse->getStatusCode(), [200, 201], true)) {
            $this->cartId = trim((string) $cartResponse->getBody(), "\"\n\r \t");
        }

        // Fetch existing/active cart id if creation returned an existing-cart error
        if (!$this->cartId) {
            $existing = $this->client->request('GET', 'rest/V1/carts/mine', [
                'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            ]);
            if ($existing->getStatusCode() === 200) {
                $data = json_decode((string) $existing->getBody(), true);
                $this->cartId = isset($data['id']) ? (string) $data['id'] : null;
            }
        }

        if (!$this->cartId) {
            $this->markTestSkipped('Could not establish an active cart for the test customer.');
        }

        // Add a valid product to the cart
        $addItemResponse = $this->client->request('POST', 'rest/V1/carts/mine/items', [
            'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            'json' => [
                'cartItem' => [
                    'sku' => $this->sku,
                    'qty' => 1,
                    'quote_id' => $this->cartId,
                ],
            ],
        ]);

        if ($addItemResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not add a valid product (SKU: ' . $this->sku . ') to the cart; skipping.');
        }

        $itemData = json_decode((string) $addItemResponse->getBody(), true);
        $this->addedItemId = $itemData['item_id'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->customerToken && $this->addedItemId) {
            $this->client->request('DELETE', 'rest/V1/carts/mine/items/' . $this->addedItemId, [
                'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            ]);
        }
    }

    public function testGatewayTimeoutProducesGracefulErrorAndPreservesCart(): void
    {
        // Capture cart state BEFORE the simulated timeout attempt
        $preCartResponse = $this->client->request('GET', 'rest/V1/carts/mine', [
            'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
        ]);
        $this->assertSame(200, $preCartResponse->getStatusCode(), 'Precondition: cart must be retrievable before payment attempt.');
        $preCartData = json_decode((string) $preCartResponse->getBody(), true);
        $preItemCount = count($preCartData['items'] ?? []);
        $this->assertGreaterThan(0, $preItemCount, 'Precondition: cart must contain at least one item.');
        $this->assertTrue((bool) ($preCartData['is_active'] ?? false), 'Precondition: cart must be active before payment attempt.');

        // Attempt to submit payment using a gateway method configured/expected to
        // simulate a timeout / unavailable-gateway condition per test data hints.
        $timeoutMethodCode = $_ENV['TEST_TIMEOUT_PAYMENT_METHOD_CODE'] ?? 'fake_timeout_gateway';

        $paymentResponse = $this->client->request('POST', 'rest/V1/carts/mine/payment-information', [
            'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            'json' => [
                'billingAddress' => [
                    'region' => 'CA',
                    'region_id' => 12,
                    'region_code' => 'CA',
                    'country_id' => 'US',
                    'street' => ['123 Test Street'],
                    'postcode' => '90001',
                    'city' => 'Los Angeles',
                    'firstname' => 'Sentinel',
                    'lastname' => 'QA',
                    'email' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'telephone' => '5555550100',
                ],
                'paymentMethod' => [
                    'method' => $timeoutMethodCode,
                ],
            ],
        ]);

        $statusCode = $paymentResponse->getStatusCode();
        $rawBody = (string) $paymentResponse->getBody();

        // 1) No raw order was placed successfully via a broken/timeout gateway:
        // Magento returns a client/server error status for the failed payment
        // submission rather than a 200 with an order id from a bogus method.
        $this->assertNotSame(200, $statusCode, 'A simulated gateway timeout must not silently succeed as order placement.');
        $this->assertContains($statusCode, [400, 401, 500, 503], 'Gateway timeout should surface as a handled error status, not an unexpected code.');

        // 2) The error body must be a structured, user-friendly JSON message,
        // NOT a raw technical exception / stack trace leaking internals.
        $decoded = json_decode($rawBody, true);
        $this->assertIsArray($decoded, 'Error response must be valid, structured JSON.');
        $this->assertArrayHasKey('message', $decoded, 'Error response must contain a user-facing message field.');
        $this->assertNotEmpty($decoded['message'], 'User-facing error message must not be empty.');
        $this->assertStringNotContainsStringIgnoringCase('stack trace', $rawBody, 'Response must not leak a raw stack trace.');
        $this->assertStringNotContainsStringIgnoringCase('.php', $rawBody, 'Response must not leak internal file paths.');
        $this->assertStringNotContainsStringIgnoringCase('fatal error', $rawBody, 'Response must not surface a raw fatal/technical error.');

        // 3) Cart remains intact and active (no duplicate order/charge created,
        // and the customer can retry payment on the same cart).
        $postCartResponse = $this->client->request('GET', 'rest/V1/carts/mine', [
            'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
        ]);
        $this->assertSame(200, $postCartResponse->getStatusCode(), 'Cart must still be retrievable after the failed payment attempt.');
        $postCartData = json_decode((string) $postCartResponse->getBody(), true);

        $this->assertTrue(
            (bool) ($postCartData['is_active'] ?? false),
            'Cart must remain active (not converted to an order) after a gateway timeout, allowing the user to retry payment.'
        );
        $this->assertCount(
            $preItemCount,
            $postCartData['items'] ?? [],
            'Cart item count must be unchanged after the failed payment attempt (cart intact).'
        );
    }
}
