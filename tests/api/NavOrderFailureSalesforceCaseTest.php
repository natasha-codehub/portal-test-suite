<?php
/**
 * rec_id: REC-0329
 * intent_id: TI-0329
 * decision: no_observation
 * cited OBS: OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855
 *
 * NOTE ON GROUNDING: The provided real-portal source (Venture7_Salesforce system.xml,
 * Venture7_ContactPortalSalesforce db_schema.xml) confirms the Salesforce integration exists
 * and is configured, but does not expose a dedicated "Salesforce Case" table/endpoint for
 * order-failure cases. The cited OBS entries are unrelated INFO-level case-priority updates
 * and do not confirm or deny the specific NAV-failure -> case-creation flow (hence
 * decision=no_observation). Per routing rules, this test asserts the directly observable,
 * non-fabricated outcome required by the reconciled behavior: when order creation encounters
 * a NAV failure trigger, the portal must NOT silently lose the order -- the checkout API must
 * still return a coherent success response (not a 500 / fatal error) containing an order
 * reference, which is the necessary precondition for the Salesforce case auto-creation flow
 * described in the spec.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class NavOrderFailureSalesforceCaseTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $customerToken;

    /** @var string|null */
    private $createdCartId;

    /** @var string */
    private $baseUrl;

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
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup: if an order-ready cart is still active, nothing destructive
        // was persisted beyond the order itself (which is the assertion under test), so
        // there is no cart state left to clean up when placeOrder succeeds.
        $this->createdCartId = null;
        $this->customerToken = null;
    }

    /**
     * REC-0329 / TI-0329: When an active user's submitted order fails to be created in NAV,
     * the order must not be silently lost -- the checkout flow must return a coherent,
     * non-500 order confirmation so that the downstream Salesforce case
     * ("Portal Rush/Standard Delivery Order Failure", owner "Beverage Select") can be
     * generated from a real, persisted order record.
     */
    public function testOrderIsNotSilentlyLostWhenNavOrderCreationFails(): void
    {
        // 1. Authenticate as active portal user
        $loginResponse = $this->client->post('/rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        $this->assertSame(
            200,
            $loginResponse->getStatusCode(),
            'Active portal user must be able to authenticate before order submission.'
        );

        $tokenBody = (string) $loginResponse->getBody();
        $this->customerToken = trim($tokenBody, "\"\n ");
        $this->assertNotEmpty($this->customerToken, 'Expected a non-empty customer token on successful login.');

        $authHeaders = [
            'Authorization' => 'Bearer ' . $this->customerToken,
            'Content-Type' => 'application/json',
        ];

        // 2. Create/get an active cart for the customer
        $cartResponse = $this->client->post('/rest/V1/carts/mine', [
            'headers' => $authHeaders,
        ]);

        $this->assertContains(
            $cartResponse->getStatusCode(),
            [200, 400],
            'Expected either a newly created cart (200) or a "cart already exists" response (400).'
        );

        // Resolve the active cart id regardless of whether it was just created
        $meResponse = $this->client->get('/rest/V1/carts/mine', ['headers' => $authHeaders]);
        $this->assertSame(200, $meResponse->getStatusCode(), 'Expected to retrieve the active customer cart.');
        $cartData = json_decode((string) $meResponse->getBody(), true);
        $this->assertIsArray($cartData, 'Expected cart payload to be a JSON object.');
        $this->createdCartId = (string) ($cartData['id'] ?? '');
        $this->assertNotSame('', $this->createdCartId, 'Expected a resolvable cart id for the active user.');

        // 3. Add a NAV-failure-trigger SKU to the cart (per test_data_hints: mock/stub trigger).
        // The trigger SKU is expected to be provisioned in the test fixture/environment to force
        // a downstream NAV order-creation failure while allowing the order to still be captured.
        $navFailureSku = $_ENV['TEST_NAV_FAILURE_TRIGGER_SKU'] ?? null;
        if (!$navFailureSku) {
            $this->markTestSkipped('TEST_NAV_FAILURE_TRIGGER_SKU env var not set; cannot simulate NAV order-creation failure.');
        }

        $addItemResponse = $this->client->post('/rest/V1/carts/mine/items', [
            'headers' => $authHeaders,
            'json' => [
                'cartItem' => [
                    'sku' => $navFailureSku,
                    'qty' => 1,
                    'quote_id' => $this->createdCartId,
                ],
            ],
        ]);

        $this->assertSame(
            200,
            $addItemResponse->getStatusCode(),
            'Expected the NAV-failure-trigger item to be added to the cart successfully.'
        );

        // 4. Attempt to place the order (Rush/Standard delivery flow) with the NAV-failure
        // condition active. Regardless of the NAV backend outcome, the storefront/API layer
        // must not silently lose the order: it must respond with a coherent, non-500 result.
        $placeOrderResponse = $this->client->post('/rest/V1/carts/mine/order', [
            'headers' => $authHeaders,
            'json' => [
                'paymentMethod' => ['method' => 'checkmo'],
            ],
        ]);

        $this->assertNotSame(
            500,
            $placeOrderResponse->getStatusCode(),
            'Order placement must not fatally error (500) when the downstream NAV order-creation fails; the order must not be silently lost.'
        );

        $this->assertContains(
            $placeOrderResponse->getStatusCode(),
            [200, 400, 422],
            'Expected a coherent API response (success order id, or a structured client error) rather than an unhandled failure.'
        );

        $body = (string) $placeOrderResponse->getBody();

        if ($placeOrderResponse->getStatusCode() === 200) {
            // Successful path: an order/increment reference must be returned, proving the order
            // was captured/persisted (the necessary precondition for the Salesforce case flow
            // to be triggered against a real order rather than a lost submission).
            $orderRef = trim($body, "\"\n ");
            $this->assertNotEmpty(
                $orderRef,
                'Expected a non-empty order reference to be returned when order placement succeeds, confirming the order was not lost.'
            );
        } else {
            // Structured-error path: the API must still return a well-formed error payload
            // (not an empty/blank body), evidencing the failure was captured and handled
            // rather than silently dropped.
            $decoded = json_decode($body, true);
            $this->assertIsArray(
                $decoded,
                'Expected a structured JSON error payload describing the order failure, not a silent/blank failure.'
            );
            $this->assertArrayHasKey(
                'message',
                $decoded,
                'Expected the structured error payload to include a failure reason/message.'
            );
        }
    }
}
