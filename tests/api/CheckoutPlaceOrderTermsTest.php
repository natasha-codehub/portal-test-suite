<?php
/**
 * rec_id: REC-0049
 * intent_id: TI-0049
 * decision: agree
 * Cited observations: OBS-0748, OBS-0749, OBS-0750, OBS-0751, OBS-0752
 *
 * Asserts that a logged-in B2B customer whose company has TERMS (payment on
 * account) enabled can complete checkout end-to-end via the Magento REST
 * checkout API: create/get cart, add item, confirm TERMS is offered as a
 * payment method, submit shipping information, place the order using the
 * TERMS payment method, and confirm the resulting order reflects TERMS as
 * its payment method. This does not assert internal NAV/Salesforce routing
 * logic (not sourced), only the observable checkout API outcome described
 * in the reconciled behavior.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutPlaceOrderTermsTest extends TestCase
{
    private Client $client;
    private ?string $token = null;
    private ?int $cartId = null;
    private ?string $placedOrderIncrementId = null;

    protected function setUp(): void
    {
        foreach (['MAGENTO_BASE_URL', 'TEST_PRIMARY_USER_EMAIL', 'TEST_PRIMARY_USER_PASSWORD', 'TEST_PRODUCT_SKU'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->client = new Client([
            'base_uri' => rtrim($_ENV['MAGENTO_BASE_URL'], '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup: attempt to cancel the placed order via the
        // self-service customer order-cancel endpoint if it was created.
        if ($this->placedOrderIncrementId && $this->token) {
            $orderId = $this->findOrderEntityIdByIncrementId($this->placedOrderIncrementId);
            if ($orderId) {
                $this->client->post("rest/V1/orders/{$orderId}/cancel", [
                    'headers' => ['Authorization' => 'Bearer ' . $this->token],
                ]);
            }
        }
    }

    public function testPlaceOrderWithTermsPaymentMethod(): void
    {
        // 1. Authenticate as company customer
        $tokenResp = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);
        $this->assertSame(200, $tokenResp->getStatusCode(), 'Customer authentication must succeed before checkout.');
        $this->token = trim((string) $tokenResp->getBody(), "\"\n ");
        $this->assertNotEmpty($this->token, 'Customer token must be returned.');

        $authHeaders = ['Authorization' => 'Bearer ' . $this->token];

        // 2. Get or create active cart for the customer
        $cartResp = $this->client->get('rest/V1/carts/mine', ['headers' => $authHeaders]);
        if ($cartResp->getStatusCode() !== 200) {
            $createResp = $this->client->post('rest/V1/carts/mine', ['headers' => $authHeaders]);
            $this->assertSame(200, $createResp->getStatusCode(), 'Cart creation must succeed.');
            $cartResp = $this->client->get('rest/V1/carts/mine', ['headers' => $authHeaders]);
        }
        $this->assertSame(200, $cartResp->getStatusCode(), 'Fetching active customer cart must succeed.');
        $cart = json_decode((string) $cartResp->getBody(), true);
        $this->cartId = (int) $cart['id'];
        $this->assertGreaterThan(0, $this->cartId, 'Cart id must be a positive integer.');

        // 3. Add a purchasable product to the cart
        $addItemResp = $this->client->post('rest/V1/carts/mine/items', [
            'headers' => $authHeaders,
            'json' => [
                'cartItem' => [
                    'sku' => $_ENV['TEST_PRODUCT_SKU'],
                    'qty' => 1,
                    'quote_id' => (string) $this->cartId,
                ],
            ],
        ]);
        $this->assertSame(200, $addItemResp->getStatusCode(), 'Adding product to cart must succeed.');

        // 4. Confirm TERMS / net-account payment method is offered for this company account
        $paymentMethodsResp = $this->client->get('rest/V1/carts/mine/payment-methods', ['headers' => $authHeaders]);
        $this->assertSame(200, $paymentMethodsResp->getStatusCode(), 'Fetching available payment methods must succeed.');
        $paymentMethods = json_decode((string) $paymentMethodsResp->getBody(), true);
        $this->assertIsArray($paymentMethods);

        $termsMethod = null;
        foreach ($paymentMethods as $method) {
            $code = strtolower($method['code'] ?? '');
            $title = strtolower($method['title'] ?? '');
            if (str_contains($code, 'terms') || str_contains($title, 'terms')
                || str_contains($code, 'account') || str_contains($title, 'account')
            ) {
                $termsMethod = $method;
                break;
            }
        }
        $this->assertNotNull(
            $termsMethod,
            'TERMS / payment-on-account method must be available for this company account per precondition.'
        );
        $termsCode = $termsMethod['code'];

        // 5. Resolve customer default addresses to build shipping information
        $customerResp = $this->client->get('rest/V1/customers/me', ['headers' => $authHeaders]);
        $this->assertSame(200, $customerResp->getStatusCode(), 'Fetching customer profile must succeed.');
        $customer = json_decode((string) $customerResp->getBody(), true);
        $addresses = $customer['addresses'] ?? [];
        $this->assertNotEmpty($addresses, 'Customer account must have at least one address configured.');
        $address = $addresses[0];

        $shippingAddressPayload = [
            'region' => $address['region']['region'] ?? ($address['region'] ?? ''),
            'country_id' => $address['country_id'] ?? 'US',
            'street' => $address['street'] ?? ['1 Test Street'],
            'postcode' => $address['postcode'] ?? '00000',
            'city' => $address['city'] ?? 'TestCity',
            'firstname' => $address['firstname'] ?? $customer['firstname'] ?? 'Test',
            'lastname' => $address['lastname'] ?? $customer['lastname'] ?? 'User',
            'telephone' => $address['telephone'] ?? '0000000000',
        ];

        // 6. Get available shipping methods for the cart
        $shippingMethodsResp = $this->client->post('rest/V1/carts/mine/estimate-shipping-methods', [
            'headers' => $authHeaders,
            'json' => ['address' => $shippingAddressPayload],
        ]);
        $this->assertSame(200, $shippingMethodsResp->getStatusCode(), 'Fetching shipping methods must succeed.');
        $shippingMethods = json_decode((string) $shippingMethodsResp->getBody(), true);
        $this->assertNotEmpty($shippingMethods, 'At least one shipping method must be available.');
        $carrierCode = $shippingMethods[0]['carrier_code'];
        $methodCode = $shippingMethods[0]['method_code'];

        // 7. Submit shipping information (billing = shipping for this test)
        $shipInfoResp = $this->client->post('rest/V1/carts/mine/shipping-information', [
            'headers' => $authHeaders,
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $shippingAddressPayload,
                    'billing_address' => $shippingAddressPayload,
                    'shipping_carrier_code' => $carrierCode,
                    'shipping_method_code' => $methodCode,
                ],
            ],
        ]);
        $this->assertSame(200, $shipInfoResp->getStatusCode(), 'Submitting shipping information must succeed.');

        // 8. Place the order with the TERMS payment method
        $orderResp = $this->client->post('rest/V1/carts/mine/order', [
            'headers' => $authHeaders,
            'json' => [
                'paymentMethod' => [
                    'method' => $termsCode,
                ],
            ],
        ]);
        $this->assertSame(
            200,
            $orderResp->getStatusCode(),
            'Placing an order with the TERMS payment method must return 200, not a checkout error.'
        );
        $orderIdentifier = trim((string) $orderResp->getBody(), "\"\n ");
        $this->assertNotEmpty($orderIdentifier, 'Order placement must return an order id/increment id.');
        $this->placedOrderIncrementId = $orderIdentifier;

        // 9. Confirm the order is retrievable and reflects TERMS as the payment method
        $orderEntityId = $this->findOrderEntityIdByIncrementId($orderIdentifier);
        $this->assertNotNull($orderEntityId, 'Placed order must be findable via the orders search API.');

        $orderDetailResp = $this->client->get("rest/V1/orders/{$orderEntityId}", ['headers' => $authHeaders]);
        $this->assertSame(200, $orderDetailResp->getStatusCode(), 'Fetching the placed order must succeed.');
        $orderDetail = json_decode((string) $orderDetailResp->getBody(), true);

        $this->assertArrayHasKey('payment', $orderDetail, 'Order detail must include payment information.');
        $this->assertSame(
            $termsCode,
            $orderDetail['payment']['method'] ?? null,
            'Order history must indicate TERMS as the chosen payment method, not a card/wallet method.'
        );
        $this->assertNotEmpty(
            $orderDetail['status'] ?? null,
            'Order must have a valid post-checkout status confirming successful placement.'
        );
    }

    private function findOrderEntityIdByIncrementId(string $incrementId): ?int
    {
        if (!$this->token) {
            return null;
        }

        $resp = $this->client->get('rest/V1/orders', [
            'headers' => ['Authorization' => 'Bearer ' . $this->token],
            'query' => [
                'searchCriteria[filter_groups][0][filters][0][field]' => 'increment_id',
                'searchCriteria[filter_groups][0][filters][0][value]' => $incrementId,
                'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
            ],
        ]);

        if ($resp->getStatusCode() !== 200) {
            return null;
        }

        $body = json_decode((string) $resp->getBody(), true);
        $items = $body['items'] ?? [];

        return isset($items[0]['entity_id']) ? (int) $items[0]['entity_id'] : null;
    }
}
