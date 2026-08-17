<?php

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

/**
 * rec_id: REC-0182
 * intent_id: TI-0182
 * decision: behavior_regressed
 * Cited OBS: OBS-4132, OBS-0007, OBS-4138, OBS-0006, OBS-4131, OBS-0013, OBS-0017,
 *            OBS-0022, OBS-0020, OBS-0021, OBS-4149, OBS-0038, OBS-0033, OBS-0034,
 *            OBS-4134, OBS-0015
 *
 * Behavior under test: When a Stripe card payment is declined during checkout, the
 * Venture7\Stripe\Controller\Payment\Index controller (extends
 * StripeIntegration\Payments\Controller\Payment\Index) must return a clean, non-fatal
 * response, must NOT create/confirm an order, must leave the customer's cart intact,
 * and must return the user to the payment step to retry.
 *
 * REGRESSION CAUGHT: OBS-4134 shows a fatal
 * "Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()" thrown from
 * Venture7/Stripe/Controller/Payment/Index.php:79 in the failed-payment handling path.
 * This test asserts the endpoint never surfaces that fatal (or any 500) and that the
 * cart/order side effects of the reconciled behavior hold true.
 */
class StripePaymentDeclineHandlingTest extends TestCase
{
    private ?Client $client = null;
    private ?string $baseUrl = null;
    private ?string $customerToken = null;
    private array $cartItemsBefore = [];
    private ?string $quoteId = null;

    protected function setUp(): void
    {
        $required = [
            'MAGENTO_BASE_URL',
            'TEST_PRIMARY_USER_EMAIL',
            'TEST_PRIMARY_USER_PASSWORD',
        ];
        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Obtain a customer REST token to inspect cart/orders state.
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate primary test user via customer token API; skipping.');
        }

        $token = json_decode((string) $tokenResponse->getBody(), true);
        if (!is_string($token)) {
            $this->markTestSkipped('Customer token API did not return a usable token; skipping.');
        }
        $this->customerToken = $token;
    }

    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->customerToken,
            'Content-Type' => 'application/json',
        ];
    }

    private function getCartItems(): array
    {
        $resp = $this->client->get('rest/V1/carts/mine/items', [
            'headers' => $this->authHeaders(),
        ]);

        if ($resp->getStatusCode() !== 200) {
            return [];
        }

        $body = json_decode((string) $resp->getBody(), true);
        return is_array($body) ? $body : [];
    }

    public function testDeclinedStripePaymentDoesNotCrashAndPreservesCart(): void
    {
        // Snapshot the cart state before attempting the payment so we can assert it is
        // preserved after a decline (per final_expected_behavior: "cart remains intact").
        $this->cartItemsBefore = $this->getCartItems();

        if (empty($this->cartItemsBefore)) {
            $this->markTestSkipped('Primary test user has no items in cart; cannot assert cart-preservation on decline. Seed TEST_PRIMARY_USER_EMAIL cart with a product before running.');
        }

        // Fetch cart (quote) id for later order-existence checks.
        $meResp = $this->client->get('rest/V1/carts/mine', [
            'headers' => $this->authHeaders(),
        ]);
        $this->assertSame(200, $meResp->getStatusCode(), 'Expected to be able to load the authenticated customer cart.');
        $cart = json_decode((string) $meResp->getBody(), true);
        $this->quoteId = isset($cart['id']) ? (string) $cart['id'] : null;
        $reservedOrderId = $cart['reserved_order_id'] ?? null;

        // Log in via the storefront session so we can hit the session-based Stripe
        // payment controller (Venture7\Stripe\Controller\Payment\Index::execute()
        // requires an authenticated customer session, not just a REST bearer token).
        $jar = CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST));

        $loginPage = $this->client->get('customer/account/login/', [
            'cookies' => $jar,
            'allow_redirects' => true,
        ]);
        $this->assertContains($loginPage->getStatusCode(), [200], 'Login page did not load as expected.');

        preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', (string) $loginPage->getBody(), $matches);
        $formKey = $matches[1] ?? null;

        if (!$formKey) {
            $this->markTestSkipped('Could not extract form_key from login page; cannot establish storefront session.');
        }

        $loginResp = $this->client->post('customer/account/loginPost/', [
            'cookies' => $jar,
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'login[username]' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'login[password]' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);
        $this->assertContains(
            $loginResp->getStatusCode(),
            [302, 200],
            'Storefront login did not redirect/succeed as expected.'
        );

        // Simulate the failed-payment submission that hits
        // Venture7\Stripe\Controller\Payment\Index::execute() -> parent::execute() ->
        // success()/failure() handling path, using a bogus/declined payment_intent id so
        // Stripe (or the module's own validation) reports a decline rather than success.
        $paymentResp = $this->client->post('stripe/payment/index', [
            'cookies' => $jar,
            'allow_redirects' => false,
            'headers' => ['X-Requested-With' => 'XMLHttpRequest'],
            'form_params' => [
                'form_key' => $formKey,
                'payment_intent' => 'pi_test_forced_decline_00000000000000',
                'payment_intent_client_secret' => 'pi_test_forced_decline_secret',
            ],
        ]);

        $body = (string) $paymentResp->getBody();

        // Core assertion #1: no fatal PHP error / 500. This is the exact regression from
        // OBS-4134 ("Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()")
        // and OBS-0015 (null 'last4' warning) leaking through instead of a clean decline
        // response.
        $this->assertNotEquals(500, $paymentResp->getStatusCode(), 'Stripe payment endpoint returned a fatal 500 instead of handling the decline cleanly.');
        $this->assertStringNotContainsString(
            'Call to undefined method',
            $body,
            'Response leaked the fatal "Call to undefined method ...saveQuote()" error from Venture7/Stripe/Controller/Payment/Index.php.'
        );
        $this->assertStringNotContainsString(
            'saveQuote()',
            $body,
            'Response leaked reference to the undefined saveQuote() call from the failed-payment handling path.'
        );
        $this->assertContains(
            $paymentResp->getStatusCode(),
            [200, 302, 400, 401, 422],
            'Expected a well-formed HTTP response (success/redirect/handled-error), not an unexpected status.'
        );

        // Core assertion #2: cart remains intact after the decline.
        $cartItemsAfter = $this->getCartItems();
        $this->assertSame(
            count($this->cartItemsBefore),
            count($cartItemsAfter),
            'Cart item count changed after a declined Stripe payment; cart should remain intact so the user can retry.'
        );

        $skusBefore = array_map(fn ($i) => $i['sku'] ?? null, $this->cartItemsBefore);
        $skusAfter = array_map(fn ($i) => $i['sku'] ?? null, $cartItemsAfter);
        sort($skusBefore);
        sort($skusAfter);
        $this->assertSame($skusBefore, $skusAfter, 'Cart SKUs changed after a declined Stripe payment; cart contents must be preserved.');

        // Core assertion #3: no order was created/confirmed for the reserved increment id.
        if ($reservedOrderId) {
            $ordersResp = $this->client->get('rest/V1/orders', [
                'headers' => $this->authHeaders(),
                'query' => [
                    'searchCriteria[filter_groups][0][filters][0][field]' => 'increment_id',
                    'searchCriteria[filter_groups][0][filters][0][value]' => $reservedOrderId,
                    'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
                ],
            ]);

            if ($ordersResp->getStatusCode() === 200) {
                $orders = json_decode((string) $ordersResp->getBody(), true);
                $items = $orders['items'] ?? [];
                $this->assertCount(
                    0,
                    $items,
                    'An order was created/confirmed for the reserved increment id despite the Stripe payment being declined.'
                );
            }
        }
    }

    protected function tearDown(): void
    {
        // No cart mutation was performed by this test (we only read cart state and
        // submitted a decline against the pre-existing cart), so nothing to clean up.
        $this->client = null;
    }
}
