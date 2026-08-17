<?php

declare(strict_types=1);

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0045
 * intent_id: TI-0045
 * decision: no_observation
 * cited_obs: []
 *
 * Exercises: Primary user places an order selecting a Sub-user's saved Stripe
 * wallet (stripe_payments method) as the payment method during checkout.
 * Grounded in StripeIntegration/Payments system.xml (payment/stripe_payments
 * group) and db_schema.xml (stripe_customers table backing saved wallets).
 * No matching production observation exists for this specific B2B
 * cross-account wallet path, so this test asserts the reconciled expected
 * behavior directly against the live REST checkout API.
 */
class PrimaryUserSubUserWalletCheckoutTest extends TestCase
{
    private ?Client $client = null;
    private ?string $customerToken = null;
    private ?int $createdOrderRef = null;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        $subUserPaymentMethodId = $_ENV['TEST_SUBUSER_STRIPE_PAYMENT_METHOD_ID'] ?? null;
        $sku = $_ENV['TEST_CHECKOUT_PRODUCT_SKU'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }
        if (!$subUserPaymentMethodId) {
            $this->markTestSkipped('TEST_SUBUSER_STRIPE_PAYMENT_METHOD_ID not set (Sub-user saved Stripe wallet id).');
        }
        if (!$sku) {
            $this->markTestSkipped('TEST_CHECKOUT_PRODUCT_SKU not set (product eligible for checkout).');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // Best-effort: nothing to clean up without admin credentials in the
        // fixed env contract; the placed order is left for manual/CI cleanup
        // via the test store's regression reset routine.
        $this->createdOrderRef = null;
    }

    public function testPrimaryUserCanPlaceOrderUsingSubUsersStripeWallet(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'];
        $subUserPaymentMethodId = $_ENV['TEST_SUBUSER_STRIPE_PAYMENT_METHOD_ID'];
        $sku = $_ENV['TEST_CHECKOUT_PRODUCT_SKU'];

        // 1. Authenticate as Primary user.
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
        ]);

        $this->assertSame(200, $tokenResponse->getStatusCode(), 'Primary user authentication must succeed.');
        $token = json_decode((string) $tokenResponse->getBody(), true);
        $this->assertIsString($token, 'Customer token response must be a JSON string.');
        $this->customerToken = $token;

        $authHeaders = [
            'Authorization' => 'Bearer ' . $this->customerToken,
            'Content-Type' => 'application/json',
        ];

        // 2. Ensure an active customer cart exists.
        $cartResponse = $this->client->get('rest/V1/carts/mine', ['headers' => $authHeaders]);
        if ($cartResponse->getStatusCode() !== 200) {
            $cartResponse = $this->client->post('rest/V1/carts/mine', ['headers' => $authHeaders]);
            $this->assertContains($cartResponse->getStatusCode(), [200, 201], 'Cart creation for Primary user must succeed.');
        }

        // 3. Add a checkout-eligible product to the cart.
        $addItemResponse = $this->client->post('rest/V1/carts/mine/items', [
            'headers' => $authHeaders,
            'json' => [
                'cartItem' => [
                    'sku' => $sku,
                    'qty' => 1,
                ],
            ],
        ]);
        $this->assertSame(200, $addItemResponse->getStatusCode(), 'Adding product to Primary user cart must succeed.');

        // 4. Fetch Primary user's default address to build shipping-information.
        $customerResponse = $this->client->get('rest/V1/customers/me', ['headers' => $authHeaders]);
        $this->assertSame(200, $customerResponse->getStatusCode(), 'Fetching Primary user profile must succeed.');
        $customerData = json_decode((string) $customerResponse->getBody(), true);
        $this->assertIsArray($customerData);
        $this->assertNotEmpty($customerData['addresses'] ?? [], 'Primary user must have at least one saved address.');
        $address = $customerData['addresses'][0];

        $addressPayload = [
            'region' => $address['region']['region'] ?? '',
            'region_id' => $address['region']['region_id'] ?? 0,
            'country_id' => $address['country_id'] ?? 'US',
            'street' => $address['street'] ?? ['N/A'],
            'company' => $address['company'] ?? '',
            'telephone' => $address['telephone'] ?? '0000000000',
            'postcode' => $address['postcode'] ?? '00000',
            'city' => $address['city'] ?? 'N/A',
            'firstname' => $address['firstname'] ?? $customerData['firstname'],
            'lastname' => $address['lastname'] ?? $customerData['lastname'],
            'email' => $email,
        ];

        // 5. Set shipping-information to progress the quote to the payment step.
        $shippingInfoResponse = $this->client->post('rest/V1/carts/mine/shipping-information', [
            'headers' => $authHeaders,
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $addressPayload,
                    'billing_address' => $addressPayload,
                    'shipping_carrier_code' => 'flatrate',
                    'shipping_method_code' => 'flatrate',
                ],
            ],
        ]);
        $this->assertSame(200, $shippingInfoResponse->getStatusCode(), 'Setting shipping information must succeed to reach payment step.');

        // 6. Place the order selecting the stripe_payments method with the
        //    Sub-user's saved wallet (Stripe payment method id) as the source.
        $paymentInfoResponse = $this->client->post('rest/V1/carts/mine/payment-information', [
            'headers' => $authHeaders,
            'json' => [
                'paymentMethod' => [
                    'method' => 'stripe_payments',
                    'additional_data' => [
                        'payment_method' => $subUserPaymentMethodId,
                        'cc_source' => 'wallet',
                    ],
                ],
                'billingAddress' => $addressPayload,
            ],
        ]);

        $body = (string) $paymentInfoResponse->getBody();
        $this->assertSame(
            200,
            $paymentInfoResponse->getStatusCode(),
            'Placing an order with a Sub-user\'s Stripe wallet as Primary user must return HTTP 200, not an error. Body: ' . $body
        );

        $decoded = json_decode($body, true);
        $orderRef = is_array($decoded) ? ($decoded['order_id'] ?? $decoded) : $decoded;

        $this->assertTrue(
            is_numeric($orderRef) || (is_string($orderRef) && preg_match('/^\d+$/', $orderRef)),
            'Successful checkout must return a numeric order id/increment id confirming the order was created. Got: ' . $body
        );

        $this->createdOrderRef = (int) $orderRef;
        $this->assertGreaterThan(0, $this->createdOrderRef, 'Created order reference must be a positive id.');
    }
}
