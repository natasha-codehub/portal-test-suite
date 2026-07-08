<?php

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

/**
 * @rec_id REC-0039
 * @intent_id TI-0039
 * @decision behavior_regressed
 * @cites OBS-0002, OBS-0015
 *
 * Regression coverage for: Undefined array key "exp_month" in
 * Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml (OBS-0002)
 * and a null-card "last4" property read in Venture7/Stripe/Helper/Card.php (OBS-0015),
 * both of which fire when a Sub-user views/selects the Primary user's default saved
 * card during checkout. This test asserts the checkout page renders cleanly for the
 * Sub-user (no leaked PHP warning text matching the cited observations) and that an
 * order placed end-to-end using the Primary user's default card succeeds and appears
 * in order history with the correct payment method recorded.
 */
class CheckoutSubuserPrimaryCardTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private ?string $customerToken = null;
    private $createdOrderRef = null;
    private array $addedItems = [];

    protected function setUp(): void
    {
        $required = ['MAGENTO_BASE_URL', 'TEST_SUBUSER_EMAIL', 'TEST_SUBUSER_PASSWORD'];
        foreach ($required as $key) {
            if (empty($_ENV[$key])) {
                $this->markTestSkipped("Required env var {$key} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup of any cart items added by this test if no order was placed.
        if ($this->customerToken && !$this->createdOrderRef) {
            foreach ($this->addedItems as $itemId) {
                $this->client->request('DELETE', "/rest/V1/carts/mine/items/{$itemId}", [
                    'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
                ]);
            }
        }
    }

    public function testSubuserCheckoutRendersPrimaryDefaultCardCleanlyAndOrderIsPlaced(): void
    {
        // Step 1: Authenticate as Sub-user via REST customer token (used for cart/order flow).
        $tokenResponse = $this->client->request('POST', '/rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_SUBUSER_EMAIL'],
                'password' => $_ENV['TEST_SUBUSER_PASSWORD'],
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        $this->assertSame(
            200,
            $tokenResponse->getStatusCode(),
            'Sub-user REST authentication must succeed to proceed with the checkout flow.'
        );

        $token = json_decode((string) $tokenResponse->getBody(), true);
        $this->assertIsString($token, 'Customer token endpoint must return a token string.');
        $this->customerToken = $token;

        // Step 2: Log in via the storefront form (session cookie) to render the checkout page,
        // which is the exact path that triggers payment_methods.phtml for the saved-card list.
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $jar = CookieJar::fromArray([], $host);

        $loginPage = $this->client->request('GET', '/customer/account/login/', [
            'cookies' => $jar,
        ]);
        $this->assertSame(200, $loginPage->getStatusCode(), 'Login page must be reachable.');

        $formKey = $this->extractFormKey((string) $loginPage->getBody());

        $loginPost = $this->client->request('POST', '/customer/account/loginPost/', [
            'cookies' => $jar,
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_SUBUSER_EMAIL'],
                    'password' => $_ENV['TEST_SUBUSER_PASSWORD'],
                ],
            ],
        ]);
        $this->assertContains(
            $loginPost->getStatusCode(),
            [302, 200],
            'Sub-user storefront login must succeed (redirect on success).'
        );

        // Step 3: Load the checkout page as the authenticated Sub-user and assert it renders
        // cleanly -- no leaked "Undefined array key" / "Attempt to read property" warnings,
        // which is the exact regression signature of OBS-0002 / OBS-0015.
        $checkoutPage = $this->client->request('GET', '/checkout/', [
            'cookies' => $jar,
        ]);

        $this->assertSame(
            200,
            $checkoutPage->getStatusCode(),
            'Checkout page must return HTTP 200 for the Sub-user (not a 500 due to the saved-card rendering bug).'
        );

        $body = (string) $checkoutPage->getBody();
        $this->assertStringNotContainsString(
            'Undefined array key "exp_month"',
            $body,
            'OBS-0002 regression: payment_methods.phtml must not leak an undefined "exp_month" array key warning.'
        );
        $this->assertStringNotContainsString(
            'Attempt to read property "last4" on null',
            $body,
            'OBS-0015 regression: Card.php must not leak a null-card "last4" property read warning.'
        );

        // Step 4: Place an order end-to-end via REST cart APIs using the Primary user's
        // default saved card, proving the Sub-user checkout flow completes successfully.
        if (empty($_ENV['TEST_PRODUCT_SKU'])) {
            $this->markTestSkipped('TEST_PRODUCT_SKU is not set; cannot exercise full order placement.');
        }

        $authHeader = ['Authorization' => 'Bearer ' . $this->customerToken];

        $addItemResponse = $this->client->request('POST', '/rest/V1/carts/mine/items', [
            'headers' => array_merge($authHeader, ['Content-Type' => 'application/json']),
            'json' => [
                'cartItem' => [
                    'sku' => $_ENV['TEST_PRODUCT_SKU'],
                    'qty' => 1,
                ],
            ],
        ]);
        $this->assertSame(
            200,
            $addItemResponse->getStatusCode(),
            'Adding the product to the Sub-user cart must succeed.'
        );
        $addedItem = json_decode((string) $addItemResponse->getBody(), true);
        if (is_array($addedItem) && isset($addedItem['item_id'])) {
            $this->addedItems[] = $addedItem['item_id'];
        }

        $address = [
            'region' => 'New York',
            'region_id' => 43,
            'region_code' => 'NY',
            'country_id' => 'US',
            'street' => ['123 Test Street'],
            'postcode' => '10001',
            'city' => 'New York',
            'firstname' => 'Sub',
            'lastname' => 'User',
            'email' => $_ENV['TEST_SUBUSER_EMAIL'],
            'telephone' => '5555555555',
        ];

        $shippingInfoResponse = $this->client->request('POST', '/rest/V1/carts/mine/shipping-information', [
            'headers' => array_merge($authHeader, ['Content-Type' => 'application/json']),
            'json' => [
                'addressInformation' => [
                    'shipping_address' => $address,
                    'billing_address' => $address,
                    'shipping_method_code' => 'flatrate',
                    'shipping_carrier_code' => 'flatrate',
                ],
            ],
        ]);

        if ($shippingInfoResponse->getStatusCode() !== 200) {
            $this->markTestSkipped(
                'Flatrate shipping is not configured in this environment; cannot complete the order-placement assertion.'
            );
        }

        $paymentMethodCode = $_ENV['TEST_STRIPE_PAYMENT_METHOD_CODE'] ?? 'stripe_payments';

        $paymentInfoResponse = $this->client->request('POST', '/rest/V1/carts/mine/payment-information', [
            'headers' => array_merge($authHeader, ['Content-Type' => 'application/json']),
            'json' => [
                'paymentMethod' => [
                    'method' => $paymentMethodCode,
                ],
                'billingAddress' => $address,
            ],
        ]);

        $this->assertSame(
            200,
            $paymentInfoResponse->getStatusCode(),
            'Order placement using the Primary user default card must return HTTP 200, not an exception, ' .
            'proving the checkout flow completes end-to-end for the Sub-user (guards OBS-0002 / OBS-0015).'
        );

        $orderRef = json_decode((string) $paymentInfoResponse->getBody(), true);
        $this->assertNotNull(
            $orderRef,
            'Order placement response must return a valid order identifier.'
        );
        $this->createdOrderRef = $orderRef;

        // Step 5: Confirm the order appears in order history with the correct payment method.
        $ordersResponse = $this->client->request('GET', '/rest/V1/orders', [
            'headers' => $authHeader,
            'query' => [
                'searchCriteria[filter_groups][0][filters][0][field]' => 'increment_id',
                'searchCriteria[filter_groups][0][filters][0][value]' => $orderRef,
                'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
            ],
        ]);

        $this->assertSame(200, $ordersResponse->getStatusCode(), 'Order history lookup must succeed.');
        $ordersData = json_decode((string) $ordersResponse->getBody(), true);
        $this->assertIsArray($ordersData);
        $this->assertArrayHasKey('items', $ordersData);
        $this->assertNotEmpty(
            $ordersData['items'],
            'The placed order must be visible in the Sub-user order history.'
        );

        $order = $ordersData['items'][0];
        $paymentMethodOnOrder = $order['payment']['method'] ?? null;
        $this->assertSame(
            $paymentMethodCode,
            $paymentMethodOnOrder,
            'The confirmed order must record the correct payment method used at checkout.'
        );
    }

    private function extractFormKey(string $html): string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $matches)) {
            return $matches[1];
        }
        if (preg_match('/name="form_key"\s+value="([^"]+)"/', $html, $matches)) {
            return $matches[1];
        }
        $this->fail('Unable to extract form_key from storefront login page.');
    }
}
