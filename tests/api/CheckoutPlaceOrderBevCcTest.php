<?php
/**
 * rec_id: REC-0050
 * intent_id: TI-0050
 * decision: no_observation
 * cited OBS ids: (none - matched_observations empty)
 *
 * Verifies TI-0050 / REC-0050: placing an order with the BEV CC payment method
 * succeeds end-to-end via the storefront REST checkout API - the order is created,
 * the payment method recorded on the order matches BEV CC, and the order is
 * retrievable in the customer's order history without error.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutPlaceOrderBevCcTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private ?string $customerToken = null;
    private ?string $quoteMaskedId = null;
    private ?string $orderIncrementId = null;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate as the B2B customer.
        $tokenResponse = $this->client->request('POST', 'rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate test customer against customer token endpoint.');
        }

        $token = json_decode((string) $tokenResponse->getBody(), true);
        if (!is_string($token) || $token === '') {
            $this->markTestSkipped('Customer token endpoint did not return a usable bearer token.');
        }
        $this->customerToken = $token;
    }

    protected function tearDown(): void
    {
        // Placed orders cannot be safely deleted via the storefront REST API;
        // no cart/session state remains after successful order placement since
        // the quote is converted to an order by Magento.
    }

    public function testPlaceOrderWithBevCcPaymentMethodSucceeds(): void
    {
        $authHeaders = [
            'Authorization' => 'Bearer ' . $this->customerToken,
            'Content-Type' => 'application/json',
        ];

        // 1. Get (or create) the customer's active cart.
        $cartResponse = $this->client->request('POST', 'rest/V1/carts/mine', [
            'headers' => $authHeaders,
        ]);
        // 200 = new cart created, 400 = active cart already exists - both are acceptable states.
        $this->assertContains(
            $cartResponse->getStatusCode(),
            [200, 400],
            'Unexpected status creating/fetching customer cart.'
        );

        // 2. Add a product to the cart.
        $sku = $_ENV['TEST_PRODUCT_SKU'] ?? '24-MB01';
        $addItemResponse = $this->client->request('POST', 'rest/V1/carts/mine/items', [
            'headers' => $authHeaders,
            'json' => [
                'cartItem' => [
                    'sku' => $sku,
                    'qty' => 1,
                ],
            ],
        ]);
        $this->assertEquals(
            200,
            $addItemResponse->getStatusCode(),
            'Failed to add product to cart before checkout: ' . (string) $addItemResponse->getBody()
        );

        // 3. Retrieve current cart totals/shipping/billing information needed for payment-information call.
        $meResponse = $this->client->request('GET', 'rest/V1/customers/me', [
            'headers' => $authHeaders,
        ]);
        $this->assertEquals(200, $meResponse->getStatusCode(), 'Could not fetch customer profile for address data.');
        $customer = json_decode((string) $meResponse->getBody(), true);

        $addresses = $customer['addresses'] ?? [];
        $this->assertNotEmpty($addresses, 'Test customer must have at least one saved address to complete checkout.');
        $address = $addresses[0];

        $addressPayload = [
            'region' => $address['region']['region'] ?? '',
            'region_id' => $address['region']['region_id'] ?? 0,
            'country_id' => $address['country_id'] ?? 'US',
            'street' => $address['street'] ?? ['1 Test Street'],
            'postcode' => $address['postcode'] ?? '10001',
            'city' => $address['city'] ?? 'New York',
            'telephone' => $address['telephone'] ?? '5555555555',
            'firstname' => $address['firstname'] ?? $customer['firstname'] ?? 'Test',
            'lastname' => $address['lastname'] ?? $customer['lastname'] ?? 'User',
        ];

        // 4. Set shipping information (also returns available shipping methods & totals).
        $shippingResponse = $this->client->request('POST', 'rest/V1/carts/mine/shipping-information', [
            'headers' => $authHeaders,
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $addressPayload,
                    'billing_address' => $addressPayload,
                    'shipping_carrier_code' => $_ENV['TEST_SHIPPING_CARRIER_CODE'] ?? 'flatrate',
                    'shipping_method_code' => $_ENV['TEST_SHIPPING_METHOD_CODE'] ?? 'flatrate',
                ],
            ],
        ]);
        $this->assertEquals(
            200,
            $shippingResponse->getStatusCode(),
            'Failed to set shipping-information during checkout: ' . (string) $shippingResponse->getBody()
        );

        // 5. Place the order using the BEV CC payment method.
        $bevCcMethodCode = $_ENV['TEST_BEVCC_PAYMENT_METHOD_CODE'] ?? 'bevcc';

        $paymentResponse = $this->client->request('POST', 'rest/V1/carts/mine/payment-information', [
            'headers' => $authHeaders,
            'json' => [
                'paymentMethod' => [
                    'method' => $bevCcMethodCode,
                ],
                'billingAddress' => $addressPayload,
            ],
        ]);

        $this->assertEquals(
            200,
            $paymentResponse->getStatusCode(),
            'Placing order with BEV CC payment method did not return HTTP 200: ' . (string) $paymentResponse->getBody()
        );

        $orderIncrementId = json_decode((string) $paymentResponse->getBody(), true);
        $this->assertIsString($orderIncrementId, 'payment-information response should return the order increment id as a string.');
        $this->assertNotEmpty($orderIncrementId, 'Order increment id returned from checkout must not be empty.');
        $this->orderIncrementId = $orderIncrementId;

        // 6. Verify the order now appears in the customer's order history with the BEV CC method recorded.
        $searchCriteria = 'searchCriteria[filter_groups][0][filters][0][field]=increment_id'
            . '&searchCriteria[filter_groups][0][filters][0][value]=' . urlencode($orderIncrementId)
            . '&searchCriteria[filter_groups][0][filters][0][condition_type]=eq';

        $ordersResponse = $this->client->request('GET', 'rest/V1/orders?' . $searchCriteria, [
            'headers' => $authHeaders,
        ]);
        $this->assertEquals(200, $ordersResponse->getStatusCode(), 'Could not retrieve placed order from order history.');

        $ordersBody = json_decode((string) $ordersResponse->getBody(), true);
        $items = $ordersBody['items'] ?? [];
        $this->assertNotEmpty($items, 'Placed order was not found in order history search results.');

        $order = $items[0];
        $this->assertNotEquals(
            'canceled',
            strtolower((string) ($order['status'] ?? '')),
            'Order placed with BEV CC should not be in a canceled/error status.'
        );

        $payment = $order['payment'] ?? [];
        $this->assertArrayHasKey('method', $payment, 'Order payment record is missing a method field.');
        $this->assertSame(
            $bevCcMethodCode,
            $payment['method'],
            'Order payment method recorded on the order does not match the BEV CC method selected at checkout.'
        );
    }
}
