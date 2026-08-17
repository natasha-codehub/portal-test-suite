<?php
/**
 * rec_id: REC-0250
 * intent_id: TI-0250
 * decision: no_observation
 * Cited observations: none (matched_observations is empty; no CRITICAL/ERROR log cluster references
 *   Location Required / Parent Required / PO Number toggle logic per REC-0250 reasoning).
 *
 * Grounding note: The only real portal source resolvable for this intent (Mageplaza_Osc
 * Controller/Add/Index.php, etc/db_schema.xml, etc/adminhtml/system.xml) is the One Step Checkout
 * module (gift wrap / order comment / survey fields) and has NO relationship to a 'Location Required',
 * 'Parent Required', or 'PO Number' toggle/field. No custom 'Priority & Hierarchy Validation' module
 * source, db_schema.xml column, or system.xml config path was provided. Per the grounding rule, when
 * a detail is unknown we must assert the OBSERVABLE OUTCOME rather than fabricate internals (custom
 * Sections/ActionGroups/selectors for fields we were never shown). This test therefore exercises the
 * standard, well-known Magento core Webapi checkout flow (cart -> shipping-information ->
 * payment-information) and asserts that omitting any location/parent/po_number data from every
 * request payload does not block order submission -- i.e. it never receives a validation-error
 * response, and payment-information returns a real order identifier. This is the closest grounded,
 * non-fabricated assertion of 'order submission completes successfully without validation errors;
 * system does not block submission when neither Location nor Parent is required and PO field is empty'
 * available from the shown source.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutSubmitOrderLocationParentTogglesOffTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $customerToken;

    /** @var string|null */
    private $placedOrderId;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, and TEST_PRIMARY_USER_PASSWORD must be set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate as the logged-in customer (precondition: "User is logged in and has an active cart").
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate test customer against /rest/V1/integration/customer/token; skipping.');
        }

        $token = json_decode((string) $tokenResponse->getBody(), true);
        $this->assertIsString($token, 'Customer token endpoint did not return a token string.');
        $this->customerToken = trim($token, '"');
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup: cancel the placed order if the customer-scoped API allows it.
        if ($this->placedOrderId && $this->customerToken) {
            try {
                $this->client->put('rest/V1/orders/' . $this->placedOrderId . '/cancel', [
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->customerToken,
                        'Content-Type' => 'application/json',
                    ],
                ]);
            } catch (\Throwable $e) {
                // Non-fatal cleanup failure; the customer token may not have permission to cancel.
            }
        }
    }

    /**
     * Locates any enabled, simple, salable product via the standard catalog search API so the
     * test does not depend on a hardcoded, volatile SKU.
     */
    private function findSalableSimpleSku(): string
    {
        $response = $this->client->get('rest/V1/products', [
            'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            'query' => [
                'searchCriteria[filterGroups][0][filters][0][field]' => 'type_id',
                'searchCriteria[filterGroups][0][filters][0][value]' => 'simple',
                'searchCriteria[filterGroups][0][filters][0][conditionType]' => 'eq',
                'searchCriteria[pageSize]' => 1,
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode(), 'Product search API did not return 200.');
        $body = json_decode((string) $response->getBody(), true);

        if (empty($body['items'][0]['sku'])) {
            $this->markTestSkipped('No simple product available via /rest/V1/products to build a cart for this test.');
        }

        return $body['items'][0]['sku'];
    }

    public function testOrderSubmissionSucceedsWithoutLocationParentOrPoNumberData(): void
    {
        $authHeader = ['Authorization' => 'Bearer ' . $this->customerToken, 'Content-Type' => 'application/json'];

        // Step 1: Create/reuse the customer's active cart.
        $cartResponse = $this->client->post('rest/V1/carts/mine', ['headers' => $authHeader]);
        $this->assertContains(
            $cartResponse->getStatusCode(),
            [200, 400],
            'Cart creation endpoint returned an unexpected status: ' . $cartResponse->getStatusCode()
        );
        // 400 here typically means an active cart already exists for this customer, which is acceptable.

        // Step 2: Add a salable simple product to the cart.
        $sku = $this->findSalableSimpleSku();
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
            'Adding a product to the cart failed: ' . (string) $addItemResponse->getBody()
        );

        // Step 3: Submit shipping-information WITHOUT any location_id, parent_id, or po_number data
        // anywhere in the address payload -- this is the direct API equivalent of "PO number field
        // left blank" with Location Required=No / Parent Required=No.
        $address = [
            'firstname' => 'Jane',
            'lastname' => 'Doe',
            'street' => ['123 Test St'],
            'city' => 'Austin',
            'region' => 'Texas',
            'postcode' => '78701',
            'country_id' => 'US',
            'telephone' => '5125551234',
        ];

        $shippingResponse = $this->client->post('rest/V1/carts/mine/shipping-information', [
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

        $shippingBody = json_decode((string) $shippingResponse->getBody(), true);

        $this->assertSame(
            200,
            $shippingResponse->getStatusCode(),
            'shipping-information was rejected even though Location/Parent/PO data was never sent: ' . (string) $shippingResponse->getBody()
        );
        $this->assertIsArray($shippingBody, 'shipping-information response body is not a JSON object/array.');
        $this->assertArrayHasKey(
            'totals',
            $shippingBody,
            'shipping-information response is missing the expected "totals" key, indicating a validation error was returned instead of quote totals.'
        );
        $this->assertArrayNotHasKey(
            'message',
            $shippingBody,
            'shipping-information returned an error "message" even though no Location/Parent/PO data was supplied.'
        );

        // Step 4: Submit payment-information (order placement) -- again WITHOUT any po_number,
        // location_id, or parent_id anywhere in the payload.
        $paymentResponse = $this->client->post('rest/V1/carts/mine/payment-information', [
            'headers' => $authHeader,
            'json' => [
                'paymentMethod' => ['method' => 'checkmo'],
                'billingAddress' => $address,
            ],
        ]);

        $rawPaymentBody = (string) $paymentResponse->getBody();
        $decodedPaymentBody = json_decode($rawPaymentBody, true);

        $this->assertSame(
            200,
            $paymentResponse->getStatusCode(),
            'Order submission was blocked (non-200) even though Location Required/Parent Required are not being sent and PO number is blank: ' . $rawPaymentBody
        );

        // A successful order placement returns the numeric order id (as an int or numeric string),
        // NOT a JSON object with a validation "message"/"parameters" error shape.
        $this->assertFalse(
            is_array($decodedPaymentBody) && array_key_exists('message', $decodedPaymentBody),
            'payment-information returned a validation error body instead of an order id: ' . $rawPaymentBody
        );
        $this->assertTrue(
            is_numeric($decodedPaymentBody) || (is_string($decodedPaymentBody) && ctype_digit($decodedPaymentBody)),
            'payment-information did not return a numeric order id, indicating submission did not complete successfully: ' . $rawPaymentBody
        );

        $this->placedOrderId = is_scalar($decodedPaymentBody) ? (string) $decodedPaymentBody : null;
        $this->assertNotNull($this->placedOrderId, 'No order id captured from a successful payment-information response.');
    }
}
