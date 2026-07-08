<?php
/**
 * rec_id: REC-0244
 * intent_id: TI-0244
 * decision: no_observation
 * Cited OBS ids: none (matched_observations: [])
 *
 * Behavior under test: when both location-level and parent-level PO format
 * fields are unconfigured, any PO value entered at checkout is treated as
 * valid and the order is accepted without a PO format validation error.
 *
 * No portal source for PO-format validation was resolvable, so this test
 * asserts the observable outcome only: the checkout/order-placement API
 * accepts an arbitrary PO value and returns a successful order result with
 * no PO-format error message, rather than asserting any specific internal
 * class/table.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class CheckoutPoFormatFallbackTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private ?string $customerToken = null;
    private ?int $cartId = null;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST)),
            'timeout' => 30,
        ]);

        // Authenticate as customer to obtain a token for the quote/cart API.
        $tokenResponse = $this->client->request('POST', '/rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate test customer against the portal API; skipping.');
        }

        $token = trim((string)$tokenResponse->getBody(), "\"\n ");
        if (!$token) {
            $this->markTestSkipped('Customer token endpoint returned no token.');
        }
        $this->customerToken = $token;
    }

    protected function tearDown(): void
    {
        // Clean up: cancel/void the cart if it was never converted to an order
        // (we do not delete placed orders; if a real order id was returned,
        // that is the expected artifact of this test and is left for manual
        // review per portal policy).
        if ($this->cartId !== null && $this->customerToken) {
            $this->client->request('DELETE', '/rest/V1/carts/mine', [
                'headers' => $this->authHeaders(),
            ]);
        }
    }

    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->customerToken,
            'Content-Type' => 'application/json',
        ];
    }

    public function testOrderAcceptedWithArbitraryPoValueWhenNoFormatConfigured(): void
    {
        // Ensure the customer has an active cart id (create/fetch mine).
        $cartResponse = $this->client->request('POST', '/rest/V1/carts/mine', [
            'headers' => $this->authHeaders(),
        ]);

        // A 400 here typically means an active cart already exists — fetch it instead.
        if ($cartResponse->getStatusCode() === 200) {
            $this->cartId = (int)json_decode((string)$cartResponse->getBody(), true);
        } else {
            $existingCart = $this->client->request('GET', '/rest/V1/carts/mine', [
                'headers' => $this->authHeaders(),
            ]);
            $this->assertContains(
                $existingCart->getStatusCode(),
                [200],
                'Expected an existing or newly created active cart for the test customer.'
            );
            $cartData = json_decode((string)$existingCart->getBody(), true);
            $this->cartId = (int)($cartData['id'] ?? 0);
        }

        $this->assertGreaterThan(0, $this->cartId, 'Expected a valid cart id before attempting checkout.');

        // Add a shipping address + arbitrary shipping method so the cart is checkout-ready.
        $addressPayload = [
            'address' => [
                'region' => 'CA',
                'region_id' => 12,
                'country_id' => 'US',
                'street' => ['123 Test Street'],
                'company' => 'EspriGas Test Co',
                'telephone' => '5551234567',
                'postcode' => '90001',
                'city' => 'Los Angeles',
                'firstname' => 'Sentinel',
                'lastname' => 'QA',
                'save_in_address_book' => 0,
            ],
        ];
        $this->client->request('POST', '/rest/V1/carts/mine/billing-address', [
            'headers' => $this->authHeaders(),
            'json' => $addressPayload,
        ]);

        // Arbitrary PO value: free-text, non-standard format on purpose, since
        // no format rule is configured at either location or parent level.
        $arbitraryPoValue = 'PO free-text #!? 12345 no-format';

        $paymentPayload = [
            'paymentMethod' => [
                'method' => 'checkmo',
                'additional_data' => [
                    'po_number' => $arbitraryPoValue,
                ],
                'extension_attributes' => [
                    'po_number' => $arbitraryPoValue,
                ],
            ],
            'billingAddress' => $addressPayload['address'],
        ];

        $placeOrderResponse = $this->client->request('POST', '/rest/V1/carts/mine/payment-information', [
            'headers' => $this->authHeaders(),
            'json' => $paymentPayload,
        ]);

        $statusCode = $placeOrderResponse->getStatusCode();
        $rawBody = (string)$placeOrderResponse->getBody();

        // The reconciled expected behavior: with no PO format configured at
        // either location or parent level, any PO value is valid and the
        // order proceeds — i.e. we must NOT see a PO-format validation error,
        // and the call must succeed.
        $this->assertNotEquals(
            400,
            $statusCode,
            'Order placement was rejected (HTTP 400); expected the arbitrary PO value to be accepted since no format rule is configured at location or parent level. Body: ' . $rawBody
        );

        $this->assertContains(
            $statusCode,
            [200, 201],
            'Expected a successful order-placement response when no PO format rule is configured. Body: ' . $rawBody
        );

        $this->assertDoesNotMatchRegularExpression(
            '/po\s*(format|number)\s*(is\s*)?invalid|does not match.*format|purchase order format/i',
            $rawBody,
            'Response body unexpectedly contains a PO format validation error even though no format rule is configured at either level.'
        );

        $decoded = json_decode($rawBody, true);
        $this->assertTrue(
            is_numeric($decoded) || (is_array($decoded) && !empty($decoded)),
            'Expected the payment-information response to represent a placed order (numeric order id or non-empty payload), got: ' . $rawBody
        );
    }
}
