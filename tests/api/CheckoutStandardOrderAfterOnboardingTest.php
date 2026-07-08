<?php
/**
 * rec_id: REC-0008
 * intent_id: TI-0008
 * decision: agree
 * Cited observations: OBS-0748, OBS-0749, OBS-0750, OBS-0751, OBS-0067
 *
 * Verifies that a STANDARD delivery order placed immediately after onboarding is accepted,
 * created with standard delivery priority, appears in the customer's order history with the
 * correct status, and is eligible for downstream NAV/Salesforce forwarding (asserted here via
 * successful order creation + persisted shipping method, since NAV forwarding itself is an
 * internal async log event observed as "Creating NAV order with BP Order Number: ...").
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutStandardOrderAfterOnboardingTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $customerToken;

    /** @var string|null */
    private $createdIncrementId;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, or TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // Order placement cannot be safely reversed via public REST API without admin
        // credentials/cancel permissions; nothing added to cart survives beyond the
        // customer's own quote which is consumed by successful order placement.
        $this->customerToken = null;
        $this->createdIncrementId = null;
    }

    public function testStandardOrderPlacedAfterOnboardingAppearsInOrderHistory(): void
    {
        $sku = $_ENV['TEST_STANDARD_SKU'] ?? null;
        if (!$sku) {
            $this->markTestSkipped('TEST_STANDARD_SKU not set; a STANDARD-delivery-eligible SKU is required.');
        }

        $carrierCode = $_ENV['TEST_SHIPPING_CARRIER_CODE'] ?? 'flatrate';
        $methodCode = $_ENV['TEST_SHIPPING_METHOD_CODE'] ?? 'flatrate';
        $paymentMethod = $_ENV['TEST_PAYMENT_METHOD'] ?? 'checkmo';

        // 1. Authenticate as the newly onboarded primary customer.
        $tokenResponse = $this->client->request('POST', 'rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);

        $this->assertSame(200, $tokenResponse->getStatusCode(), 'Customer authentication must succeed for an approved, onboarded account.');
        $token = json_decode((string) $tokenResponse->getBody(), true);
        $this->assertIsString($token, 'Customer token response must be a JWT string.');
        $this->customerToken = $token;

        $authHeaders = [
            'Authorization' => 'Bearer ' . $this->customerToken,
            'Content-Type' => 'application/json',
        ];

        // 2. Ensure the customer has an active cart.
        $cartResponse = $this->client->request('GET', 'rest/V1/carts/mine', ['headers' => $authHeaders]);
        if ($cartResponse->getStatusCode() !== 200) {
            $createCartResponse = $this->client->request('POST', 'rest/V1/carts/mine', ['headers' => $authHeaders]);
            $this->assertContains($createCartResponse->getStatusCode(), [200, 201], 'A customer cart must be creatable.');
        }

        // 3. Add the STANDARD-delivery-eligible product to the cart.
        $addItemResponse = $this->client->request('POST', 'rest/V1/carts/mine/items', [
            'headers' => $authHeaders,
            'json' => [
                'cartItem' => [
                    'sku' => $sku,
                    'qty' => 1,
                ],
            ],
        ]);
        $this->assertSame(200, $addItemResponse->getStatusCode(), 'Adding the STANDARD-eligible product to cart must succeed.');

        // 4. Set shipping information with the STANDARD delivery method.
        $address = [
            'region' => 'Budapest',
            'region_id' => 0,
            'country_id' => 'HU',
            'street' => ['Andrassy ut 1'],
            'postcode' => '1061',
            'city' => 'Budapest',
            'firstname' => 'Onboarding',
            'lastname' => 'Tester',
            'email' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
            'telephone' => '123456789',
        ];

        $shippingInfoResponse = $this->client->request('POST', 'rest/V1/carts/mine/shipping-information', [
            'headers' => $authHeaders,
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $address,
                    'billing_address' => $address,
                    'shipping_carrier_code' => $carrierCode,
                    'shipping_method_code' => $methodCode,
                ],
            ],
        ]);

        $this->assertSame(
            200,
            $shippingInfoResponse->getStatusCode(),
            'Setting the STANDARD delivery shipping method on the cart must succeed. Body: ' . (string) $shippingInfoResponse->getBody()
        );

        // 5. Place the order (payment-information also finalizes shipping/billing).
        $placeOrderResponse = $this->client->request('POST', 'rest/V1/carts/mine/payment-information', [
            'headers' => $authHeaders,
            'json' => [
                'paymentMethod' => ['method' => $paymentMethod],
                'billingAddress' => $address,
            ],
        ]);

        $this->assertSame(
            200,
            $placeOrderResponse->getStatusCode(),
            'Order placement must return 200, not a checkout error, for a STANDARD order right after onboarding. Body: ' . (string) $placeOrderResponse->getBody()
        );

        $incrementId = trim((string) $placeOrderResponse->getBody(), "\"\n\r ");
        $this->assertMatchesRegularExpression(
            '/^\d+$/',
            $incrementId,
            'Successful order placement must return a numeric order increment id.'
        );
        $this->createdIncrementId = $incrementId;

        // 6. Verify the order appears in the customer's order history with a valid status
        //    and the STANDARD shipping method persisted.
        $searchCriteria = http_build_query([
            'searchCriteria' => [
                'filter_groups' => [
                    [
                        'filters' => [
                            [
                                'field' => 'increment_id',
                                'value' => $incrementId,
                                'condition_type' => 'eq',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $orderResponse = $this->client->request('GET', 'rest/V1/orders?' . $searchCriteria, [
            'headers' => $authHeaders,
        ]);

        $this->assertSame(200, $orderResponse->getStatusCode(), 'Order history lookup must succeed for the newly placed order.');
        $orderData = json_decode((string) $orderResponse->getBody(), true);

        $this->assertArrayHasKey('items', $orderData);
        $this->assertCount(1, $orderData['items'], 'The placed STANDARD order must appear exactly once in order history.');

        $order = $orderData['items'][0];
        $this->assertEquals($incrementId, $order['increment_id']);
        $this->assertNotEmpty($order['status'], 'Order must be created with a valid order status.');
        $this->assertNotEquals('canceled', $order['status'], 'A freshly placed STANDARD order must not be in a canceled state.');

        $shippingAssignments = $order['extension_attributes']['shipping_assignments'][0]['shipping'] ?? null;
        $this->assertNotNull($shippingAssignments, 'Order must carry shipping assignment data reflecting the selected delivery method.');
        $this->assertStringContainsStringIgnoringCase(
            $methodCode,
            (string) ($shippingAssignments['method'] ?? ''),
            'Order shipping method must reflect the STANDARD delivery option selected at checkout.'
        );
    }
}
