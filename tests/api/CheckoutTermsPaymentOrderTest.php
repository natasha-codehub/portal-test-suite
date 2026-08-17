<?php
/**
 * rec_id: REC-0049
 * intent_id: TI-0049
 * decision: no_observation
 * cited OBS ids: none (matched_observations empty; no direct TERMS-related log evidence)
 *
 * Asserts the reconciled behavior from TI-0049 / REC-0049: an order placed with TERMS
 * (net payment-on-account / company credit) as the chosen payment method is submitted
 * successfully, and the resulting order record reflects TERMS (companycredit) as the
 * payment method rather than an immediate card/wallet charge.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutTermsPaymentOrderTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $customerToken;

    /** @var string|null */
    private $quoteMaskedIdOrId;

    /** @var string|null */
    private $placedOrderIncrementId;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate as the primary B2B user tied to a company account with TERMS enabled.
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate test customer against ' . $baseUrl . ' (status ' . $tokenResponse->getStatusCode() . ').');
        }

        $body = (string) $tokenResponse->getBody();
        $token = json_decode($body, true);
        if (!is_string($token) || $token === '') {
            $this->markTestSkipped('Customer token response was not a valid token string.');
        }

        $this->customerToken = $token;
    }

    protected function tearDown(): void
    {
        // Order placement via checkout cannot be reliably rolled back through the REST API
        // (there is no standard public endpoint to hard-delete a placed sales order).
        // We intentionally avoid mutating persisted state further; the created quote/cart,
        // if abandoned before payment-information succeeds, expires naturally.
        $this->quoteMaskedIdOrId = null;
        $this->placedOrderIncrementId = null;
    }

    public function testPlaceOrderWithTermsPaymentMethodIsSubmittedAndReflectedInOrderHistory(): void
    {
        $authHeader = ['Authorization' => 'Bearer ' . $this->customerToken];
        $sku = $_ENV['TEST_PRIMARY_SKU'] ?? '24-MB01';

        // 1. Ensure an active cart exists for the logged-in customer.
        $cartResponse = $this->client->post('rest/V1/carts/mine', [
            'headers' => $authHeader,
        ]);
        // 200 = new cart id created; 400 may indicate an active cart already exists, which is fine.
        $this->assertContains(
            $cartResponse->getStatusCode(),
            [200, 400],
            'Unexpected status when creating/fetching customer cart.'
        );

        // 2. Add a purchasable product to the cart.
        $addItemResponse = $this->client->post('rest/V1/carts/mine/items', [
            'headers' => $authHeader,
            'json' => [
                'cartItem' => [
                    'sku' => $sku,
                    'qty' => 1,
                    'quote_id' => 'mine',
                ],
            ],
        ]);

        $this->assertSame(
            200,
            $addItemResponse->getStatusCode(),
            'Adding product to cart failed: ' . (string) $addItemResponse->getBody()
        );

        // 3. Fetch the current cart totals/address defaults needed for shipping-information.
        $meResponse = $this->client->get('rest/V1/customers/me', ['headers' => $authHeader]);
        $this->assertSame(200, $meResponse->getStatusCode(), 'Could not load customer profile for address data.');
        $customer = json_decode((string) $meResponse->getBody(), true);

        $addresses = $customer['addresses'] ?? [];
        $this->assertNotEmpty($addresses, 'Test customer must have at least one saved address for checkout.');
        $address = $addresses[0];

        $addressPayload = [
            'region' => $address['region']['region'] ?? '',
            'region_id' => $address['region']['region_id'] ?? 0,
            'country_id' => $address['country_id'] ?? 'US',
            'street' => $address['street'] ?? ['123 Test St'],
            'postcode' => $address['postcode'] ?? '10001',
            'city' => $address['city'] ?? 'New York',
            'telephone' => $address['telephone'] ?? '5555555555',
            'firstname' => $customer['firstname'] ?? 'Test',
            'lastname' => $customer['lastname'] ?? 'User',
            'email' => $customer['email'] ?? null,
        ];

        // 4. Submit shipping information (required before payment-information can be applied).
        $shippingResponse = $this->client->post('rest/V1/carts/mine/shipping-information', [
            'headers' => $authHeader,
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $addressPayload,
                    'billing_address' => $addressPayload,
                    'shipping_carrier_code' => 'flatrate',
                    'shipping_method_code' => 'flatrate',
                ],
            ],
        ]);

        $this->assertSame(
            200,
            $shippingResponse->getStatusCode(),
            'Setting shipping information failed: ' . (string) $shippingResponse->getBody()
        );

        // 5. Place the order selecting TERMS (net payment-on-account / company credit) as payment method.
        $paymentResponse = $this->client->post('rest/V1/carts/mine/payment-information', [
            'headers' => $authHeader,
            'json' => [
                'paymentMethod' => [
                    'method' => 'companycredit',
                ],
                'billingAddress' => $addressPayload,
            ],
        ]);

        $this->assertSame(
            200,
            $paymentResponse->getStatusCode(),
            'Placing order with TERMS (companycredit) payment method failed: ' . (string) $paymentResponse->getBody()
        );

        $orderIncrementId = json_decode((string) $paymentResponse->getBody(), true);
        $this->assertIsString(
            $orderIncrementId,
            'Expected order confirmation to return the order increment id as a string.'
        );
        $this->assertNotSame('', $orderIncrementId, 'Order increment id must not be empty on successful TERMS order placement.');
        $this->placedOrderIncrementId = $orderIncrementId;

        // 6. Verify the order now appears in order history/records with TERMS (companycredit) as payment method.
        $searchCriteria = 'searchCriteria[filter_groups][0][filters][0][field]=increment_id'
            . '&searchCriteria[filter_groups][0][filters][0][value]=' . rawurlencode($orderIncrementId)
            . '&searchCriteria[filter_groups][0][filters][0][condition_type]=eq';

        $orderLookup = $this->client->get('rest/V1/orders?' . $searchCriteria, [
            'headers' => $authHeader,
        ]);

        $this->assertSame(
            200,
            $orderLookup->getStatusCode(),
            'Could not query placed order by increment id: ' . (string) $orderLookup->getBody()
        );

        $orderSearchResult = json_decode((string) $orderLookup->getBody(), true);
        $items = $orderSearchResult['items'] ?? [];
        $this->assertNotEmpty($items, 'Placed TERMS order was not found in order history via /V1/orders.');

        $order = $items[0];
        $paymentMethodCode = $order['payment']['method'] ?? null;

        $this->assertSame(
            'companycredit',
            $paymentMethodCode,
            'Order history should record TERMS (companycredit) as the payment method, not a card/wallet method.'
        );

        $this->assertNotContains(
            $paymentMethodCode,
            ['stripe_payments', 'braintree', 'paypal_express', 'checkmo'],
            'Order must not have been routed to an immediate card/wallet payment method when TERMS was selected.'
        );
    }
}
