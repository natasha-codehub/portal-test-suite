<?php

/**
 * rec_id: REC-0048
 * intent_id: TI-0048
 * decision: no_observation
 * cited OBS ids: (none matched)
 *
 * Reconciled expected behavior: Order is submitted successfully with ACH as the
 * selected payment method; the order confirmation is returned, the order appears
 * in order history with the correct ACH payment details, and the order is
 * available for downstream (NAV/Salesforce) processing.
 *
 * No ACH-specific portal source was resolvable for this behavior, so this test
 * asserts the observable outcome (HTTP status/shape + persisted order payment
 * method) via Magento's standard REST checkout endpoints instead of fabricating
 * internal ACH module classes.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutAchPaymentPlaceOrderTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $customerToken;

    /** @var int|null */
    private $cartId;

    /** @var string|null */
    private $placedOrderIncrementId;

    protected function setUp(): void
    {
        $required = [
            'MAGENTO_BASE_URL',
            'TEST_PRIMARY_USER_EMAIL',
            'TEST_PRIMARY_USER_PASSWORD',
            'TEST_ACH_PRODUCT_SKU',
            'TEST_ACH_PAYMENT_METHOD_CODE',
        ];

        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped(sprintf('Required env var %s is not set.', $var));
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
        // Order placement is terminal state for this flow; no cart cleanup is
        // applicable once an order has been successfully placed. If placement
        // failed before completion, nothing persistent was left behind since
        // the cart itself is discarded/converted by Magento on order creation.
        $this->client = null;
        $this->customerToken = null;
        $this->cartId = null;
        $this->placedOrderIncrementId = null;
    }

    public function testPlaceOrderWithAchPaymentMethodSucceedsAndAppearsInOrderHistory(): void
    {
        $achMethodCode = $_ENV['TEST_ACH_PAYMENT_METHOD_CODE'];
        $sku = $_ENV['TEST_ACH_PRODUCT_SKU'];

        // 1. Authenticate as the ACH-enabled customer
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);

        $this->assertSame(
            200,
            $tokenResponse->getStatusCode(),
            'Customer token endpoint should return 200 for a valid ACH-enabled account.'
        );

        $token = json_decode((string) $tokenResponse->getBody(), true);
        $this->assertIsString($token, 'Customer token response should be a JSON string.');
        $this->customerToken = $token;

        $authHeader = ['Authorization' => 'Bearer ' . $this->customerToken];

        // 2. Create/obtain the active customer cart
        $cartResponse = $this->client->post('rest/V1/carts/mine', [
            'headers' => $authHeader,
        ]);

        $this->assertContains(
            $cartResponse->getStatusCode(),
            [200, 400],
            'Cart creation endpoint should return 200 (new cart) or 400 (cart already active).'
        );

        if ($cartResponse->getStatusCode() === 200) {
            $this->cartId = (int) json_decode((string) $cartResponse->getBody(), true);
        } else {
            $meResponse = $this->client->get('rest/V1/carts/mine', ['headers' => $authHeader]);
            $this->assertSame(200, $meResponse->getStatusCode(), 'Fetching the existing active cart should succeed.');
            $cartData = json_decode((string) $meResponse->getBody(), true);
            $this->assertArrayHasKey('id', $cartData, 'Active cart payload must contain an id.');
            $this->cartId = (int) $cartData['id'];
        }

        $this->assertGreaterThan(0, $this->cartId, 'A valid cart id must be resolved before checkout.');

        // 3. Add an eligible product to the cart
        $addItemResponse = $this->client->post('rest/V1/carts/mine/items', [
            'headers' => $authHeader,
            'json' => [
                'cartItem' => [
                    'sku' => $sku,
                    'qty' => 1,
                    'quote_id' => (string) $this->cartId,
                ],
            ],
        ]);

        $this->assertSame(
            200,
            $addItemResponse->getStatusCode(),
            'Adding the eligible SKU to the ACH cart should succeed.'
        );

        $address = [
            'region' => 'New York',
            'region_id' => 43,
            'country_id' => 'US',
            'street' => ['123 Test Street'],
            'postcode' => '10001',
            'city' => 'New York',
            'firstname' => 'ACH',
            'lastname' => 'Tester',
            'telephone' => '5555555555',
        ];

        // 4. Set shipping information (required before payment-information)
        $shippingInfoResponse = $this->client->post('rest/V1/carts/mine/shipping-information', [
            'headers' => $authHeader,
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $address,
                    'billing_address' => $address,
                    'shipping_carrier_code' => 'flatrate',
                    'shipping_method_code' => 'flatrate',
                ],
            ],
        ]);

        $this->assertSame(
            200,
            $shippingInfoResponse->getStatusCode(),
            'Setting shipping information for the ACH checkout flow should succeed.'
        );

        // 5. Submit payment information with ACH selected and place the order
        $paymentInfoResponse = $this->client->post('rest/V1/carts/mine/payment-information', [
            'headers' => $authHeader,
            'json' => [
                'paymentMethod' => [
                    'method' => $achMethodCode,
                ],
                'billingAddress' => $address,
            ],
        ]);

        $this->assertSame(
            200,
            $paymentInfoResponse->getStatusCode(),
            'Placing the order with the ACH payment method should return HTTP 200, not an error/crash.'
        );

        $incrementId = json_decode((string) $paymentInfoResponse->getBody(), true);
        $this->assertIsString(
            $incrementId,
            'A successful ACH order placement must return the order increment id as the response body.'
        );
        $this->assertNotSame('', trim($incrementId, '"'), 'Order increment id must not be empty.');
        $this->placedOrderIncrementId = trim($incrementId, '"');

        // 6. Verify the order is retrievable in order history with correct ACH payment details
        $searchUrl = 'rest/V1/orders?' . http_build_query([
            'searchCriteria[filter_groups][0][filters][0][field]' => 'increment_id',
            'searchCriteria[filter_groups][0][filters][0][value]' => $this->placedOrderIncrementId,
            'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
        ]);

        $orderSearchResponse = $this->client->get($searchUrl, ['headers' => $authHeader]);

        $this->assertSame(
            200,
            $orderSearchResponse->getStatusCode(),
            'Order search endpoint should return 200 for the newly placed ACH order.'
        );

        $orderSearchData = json_decode((string) $orderSearchResponse->getBody(), true);
        $this->assertArrayHasKey('items', $orderSearchData, 'Order search response must contain items.');
        $this->assertCount(
            1,
            $orderSearchData['items'],
            'Exactly one order must be found in order history for the placed ACH increment id.'
        );

        $order = $orderSearchData['items'][0];
        $this->assertArrayHasKey('payment', $order, 'Order record must include payment details.');
        $this->assertSame(
            $achMethodCode,
            $order['payment']['method'] ?? null,
            'Order payment method persisted in order history must be the ACH method code selected at checkout.'
        );

        $this->assertContains(
            $order['status'] ?? null,
            ['pending', 'processing'],
            'Order status after successful ACH placement must reflect an accepted (routable) state.'
        );
    }
}
