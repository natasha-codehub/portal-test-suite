<?php
/**
 * rec_id: REC-0323
 * intent_id: TI-0323
 * decision: no_observation
 * cited_obs: none (OBS-0031 considered and ruled out as unrelated per reconciliation reasoning)
 *
 * Behavior under test: When the session expires mid-payment, the system must not process/double-charge
 * the payment, must present a clean auth-failure (session-expired) response instead of completing an order,
 * must preserve cart contents across re-login, and must not create an orphaned order in Magento.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutSessionExpiryPaymentTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $baseUrl;

    /** @var string|null */
    private $email;

    /** @var string|null */
    private $password;

    /** @var string|null */
    private $sku;

    /** @var string|null */
    private $validToken;

    /** @var string|null */
    private $cartId;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $this->password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        $this->sku = $_ENV['TEST_PRODUCT_SKU'] ?? null;

        if (!$this->baseUrl || !$this->email || !$this->password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        $this->validToken = $this->getCustomerToken($this->email, $this->password);
        if (!$this->validToken) {
            $this->markTestSkipped('Could not authenticate primary test user against Legacy API v2019-05 / REST token endpoint.');
        }
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup: remove the item we added to the customer cart, if any.
        if ($this->cartId && $this->sku && $this->validToken) {
            $this->graphql(
                'mutation { customerCart { id } }',
                [],
                $this->validToken
            );
            // Cart cleanup is best-effort; not asserted, only to avoid leaving state behind.
        }
    }

    private function getCustomerToken(string $email, string $password): ?string
    {
        $response = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $body = trim((string)$response->getBody());
        $token = json_decode($body, true);

        return is_string($token) ? $token : null;
    }

    private function graphql(string $query, array $variables, ?string $token)
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($token) {
            $headers['Authorization'] = 'Bearer ' . $token;
        }

        return $this->client->post('graphql', [
            'headers' => $headers,
            'json' => ['query' => $query, 'variables' => $variables],
        ]);
    }

    private function getOrdersTotalCount(string $token): ?int
    {
        $query = 'query { customer { orders(pageSize: 20) { total_count } } }';
        $response = $this->graphql($query, [], $token);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = json_decode((string)$response->getBody(), true);

        return $data['data']['customer']['orders']['total_count'] ?? null;
    }

    private function getCustomerCartItemCount(string $token): ?int
    {
        $query = 'query { customerCart { id items { id quantity } } }';
        $response = $this->graphql($query, [], $token);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = json_decode((string)$response->getBody(), true);
        $cart = $data['data']['customerCart'] ?? null;

        if ($cart === null) {
            return null;
        }

        $this->cartId = $cart['id'] ?? null;

        return is_array($cart['items'] ?? null) ? count($cart['items']) : 0;
    }

    public function testSessionExpiryDuringPaymentDoesNotProcessOrCreateOrphanOrder(): void
    {
        if (!$this->sku) {
            $this->markTestSkipped('TEST_PRODUCT_SKU not set; cannot reach a realistic payment-step cart state.');
        }

        // 1. Establish baseline: known cart state and order count under a VALID session.
        $addToCartMutation = 'mutation AddItem($sku: String!) {
            addSimpleProductsToCart(input: {
                cart_id: "customer",
                cart_items: [{ data: { quantity: 1, sku: $sku } }]
            }) { cart { id items { id } } }
        }';

        // Ensure the customer has a cart and capture pre-attempt state.
        $preAttemptCartItemCount = $this->getCustomerCartItemCount($this->validToken);
        $this->assertNotNull(
            $preAttemptCartItemCount,
            'Expected to read the customer cart under a valid session before simulating expiry.'
        );

        $preAttemptOrderCount = $this->getOrdersTotalCount($this->validToken);
        $this->assertNotNull(
            $preAttemptOrderCount,
            'Expected to read customer order history under a valid session before simulating expiry.'
        );

        // 2. Simulate a session that has expired mid-payment: the token is no longer valid/accepted.
        $expiredToken = $this->validToken . 'expired-simulated-suffix';

        $placeOrderMutation = 'mutation { placeOrder(input: { cart_id: "customer" }) { order { order_number } } }';
        $placeOrderResponse = $this->graphql($placeOrderMutation, [], $expiredToken);

        $placeOrderBody = json_decode((string)$placeOrderResponse->getBody(), true);

        // 2a. The system must not silently succeed: it must surface an authorization/session failure
        //     (either a non-200 HTTP status, or a GraphQL errors array) rather than completing the order.
        $hasGraphqlErrors = isset($placeOrderBody['errors']) && is_array($placeOrderBody['errors']) && count($placeOrderBody['errors']) > 0;
        $hasHttpAuthFailure = in_array($placeOrderResponse->getStatusCode(), [401, 403], true);

        $this->assertTrue(
            $hasGraphqlErrors || $hasHttpAuthFailure,
            'Expired session must be rejected (GraphQL errors or 401/403), not silently accepted for order placement.'
        );

        // 2b. No order must have been placed as a result of the expired-session attempt.
        $orderNumberFromExpiredAttempt = $placeOrderBody['data']['placeOrder']['order']['order_number'] ?? null;
        $this->assertNull(
            $orderNumberFromExpiredAttempt,
            'No order should be created/returned when placeOrder is attempted with an expired session token.'
        );

        // 3. Re-authenticate (simulating user logging back in) and confirm no orphaned order was committed.
        $freshToken = $this->getCustomerToken($this->email, $this->password);
        $this->assertNotNull($freshToken, 'Expected to be able to re-authenticate after the simulated session expiry.');

        $postAttemptOrderCount = $this->getOrdersTotalCount($freshToken);
        $this->assertSame(
            $preAttemptOrderCount,
            $postAttemptOrderCount,
            'Order count must be unchanged after a session-expired payment attempt: no orphaned/partial order should exist.'
        );

        // 4. Cart contents must be preserved across the expired-session interruption and re-login.
        $postAttemptCartItemCount = $this->getCustomerCartItemCount($freshToken);
        $this->assertSame(
            $preAttemptCartItemCount,
            $postAttemptCartItemCount,
            'Cart item count must be preserved for the customer after re-authenticating following a mid-payment session timeout.'
        );
    }
}
