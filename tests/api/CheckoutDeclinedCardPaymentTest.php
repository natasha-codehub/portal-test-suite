<?php
/**
 * rec_id: REC-0046
 * intent_id: TI-0046
 * decision: agree
 * Cited observations: OBS-0006, OBS-0007, OBS-0013, OBS-0017, OBS-0020, OBS-0021
 *
 * Behavior under test: Placing an order as a Primary (approved company) user using a Stripe
 * declined test card must NOT create/submit the order. Stripe's PaymentElement flow
 * (StripeIntegration\Payments\Model\PaymentElement) is expected to surface a
 * Stripe\Exception\CardException-driven failure message (e.g. "Your card was declined.",
 * "Your card has insufficient funds.", "Your card does not support this type of purchase.",
 * "declined for making repeated attempts...") back through Magento's checkout
 * payment-information endpoint, leaving the customer's quote active so they can retry.
 *
 * This test drives the real storefront REST API: authenticates as the primary customer,
 * ensures an item is in their cart, then submits payment-information using Stripe's
 * well-known API-testing PaymentMethod id for a generic decline (pm_card_chargeDeclined,
 * documented by Stripe for server-side/API integration testing without requiring Stripe.js).
 * It asserts the call fails with a card-decline style error and that the cart is not
 * converted into an order.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CheckoutDeclinedCardPaymentTest extends TestCase
{
    private ?Client $client = null;
    private ?string $customerToken = null;
    private ?int $cartId = null;
    private ?int $addedItemId = null;
    private string $baseUrl = '';

    protected function setUp(): void
    {
        $required = ['MAGENTO_BASE_URL', 'TEST_PRIMARY_USER_EMAIL', 'TEST_PRIMARY_USER_PASSWORD'];
        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        if (empty($_ENV['TEST_ORDERABLE_SKU'])) {
            $this->markTestSkipped('TEST_ORDERABLE_SKU env var is not set; at least one orderable product SKU is required.');
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/') . '/rest/V1/';

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate as the primary (approved company) customer.
        $tokenResponse = $this->client->post('integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate primary test user against customer token endpoint; skipping.');
        }

        $this->customerToken = json_decode((string) $tokenResponse->getBody(), true);
        if (!is_string($this->customerToken) || $this->customerToken === '') {
            $this->markTestSkipped('Customer token endpoint did not return a usable token.');
        }

        // Ensure the primary customer has an active cart with at least one item.
        $cartIdResponse = $this->client->get('carts/mine', [
            'headers' => $this->authHeaders(),
        ]);

        if ($cartIdResponse->getStatusCode() === 200) {
            $cart = json_decode((string) $cartIdResponse->getBody(), true);
            $this->cartId = (int) ($cart['id'] ?? 0);
        }

        if (!$this->cartId) {
            $createCartResponse = $this->client->post('carts/mine', [
                'headers' => $this->authHeaders(),
            ]);
            $this->cartId = (int) json_decode((string) $createCartResponse->getBody(), true);
        }

        if (!$this->cartId) {
            $this->markTestSkipped('Could not obtain or create an active cart for the primary test user.');
        }

        $addItemResponse = $this->client->post('carts/mine/items', [
            'headers' => $this->authHeaders(),
            'json' => [
                'cartItem' => [
                    'sku' => $_ENV['TEST_ORDERABLE_SKU'],
                    'qty' => 1,
                    'quote_id' => (string) $this->cartId,
                ],
            ],
        ]);

        if ($addItemResponse->getStatusCode() >= 300) {
            $this->markTestSkipped('Could not add the orderable product to the primary user cart; skipping (SKU may be unavailable in this environment).');
        }

        $item = json_decode((string) $addItemResponse->getBody(), true);
        $this->addedItemId = isset($item['item_id']) ? (int) $item['item_id'] : null;
    }

    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->customerToken,
            'Content-Type' => 'application/json',
        ];
    }

    public function testDeclinedCardPaymentDoesNotCreateOrderAndSurfacesCardError(): void
    {
        // Stripe publishes a fixed, non-secret PaymentMethod id ('pm_card_chargeDeclined')
        // specifically for API/server-side integration testing of a generic card decline,
        // corresponding to the same decline family evidenced by OBS-0006/OBS-0013
        // ("Your card was declined.") raised via StripeIntegration\Payments\Model\PaymentElement.
        $declinedPaymentMethodId = $_ENV['STRIPE_TEST_DECLINED_PAYMENT_METHOD_ID'] ?? 'pm_card_chargeDeclined';

        $payload = [
            'cartId' => (string) $this->cartId,
            'billingAddress' => [
                'region' => 'California',
                'region_id' => 12,
                'region_code' => 'CA',
                'country_id' => 'US',
                'street' => ['123 Test Street'],
                'company' => 'EspriGas QA',
                'telephone' => '5555551234',
                'postcode' => '90001',
                'city' => 'Los Angeles',
                'firstname' => 'Primary',
                'lastname' => 'Tester',
                'email' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
            ],
            'paymentMethod' => [
                // Method code declared under payment/stripe_payments in
                // StripeIntegration/Payments/etc/adminhtml/system.xml
                'method' => 'stripe_payments',
                'additional_data' => [
                    'payment_method_id' => $declinedPaymentMethodId,
                ],
            ],
        ];

        $response = $this->client->post('carts/mine/payment-information', [
            'headers' => $this->authHeaders(),
            'json' => $payload,
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        // The order must NOT be placed/submitted: Magento surfaces the Stripe CardException
        // as a checkout failure (non-2xx), never a successful numeric order id response.
        $this->assertContains(
            $status,
            [400, 401, 422],
            "Expected a payment failure status for a declined card, got {$status}. Body: {$body}"
        );

        $message = '';
        if (is_array($decoded) && isset($decoded['message'])) {
            $message = (string) $decoded['message'];
        } else {
            $message = $body;
        }

        $lowerMessage = strtolower($message);
        $matchesKnownDeclineText = (
            str_contains($lowerMessage, 'declined')
            || str_contains($lowerMessage, 'insufficient funds')
            || str_contains($lowerMessage, 'does not support this type of purchase')
            || str_contains($lowerMessage, 'card')
        );

        $this->assertTrue(
            $matchesKnownDeclineText,
            "Expected an appropriate card-decline error message on the payment step, got: {$message}"
        );

        // The response must not look like a successful order placement (no bare numeric
        // order increment id / order id shape returned for a failed payment attempt).
        $this->assertFalse(
            is_numeric($decoded),
            'Order appears to have been placed despite the declined card; expected no order id to be returned.'
        );

        // The quote must remain active (checkout gives the user the opportunity to retry
        // payment or choose another method) rather than being converted into an order.
        $cartAfter = $this->client->get('carts/mine', [
            'headers' => $this->authHeaders(),
        ]);

        $this->assertSame(200, $cartAfter->getStatusCode(), 'Expected the customer cart to still be retrievable after the declined payment attempt.');

        $cartAfterData = json_decode((string) $cartAfter->getBody(), true);
        $this->assertIsArray($cartAfterData, 'Expected cart data after failed payment to be returned.');
        $this->assertSame(
            $this->cartId,
            (int) ($cartAfterData['id'] ?? 0),
            'Expected the same cart id to still be active after the declined card payment attempt.'
        );
        $this->assertTrue(
            (bool) ($cartAfterData['is_active'] ?? false),
            'Expected the quote to remain active (not converted to an order) after a declined-card payment failure.'
        );
    }

    protected function tearDown(): void
    {
        if ($this->client && $this->customerToken && $this->cartId && $this->addedItemId) {
            try {
                $this->client->delete("carts/mine/items/{$this->addedItemId}", [
                    'headers' => $this->authHeaders(),
                ]);
            } catch (\Throwable $e) {
                // Best-effort cleanup only.
            }
        }
    }
}
