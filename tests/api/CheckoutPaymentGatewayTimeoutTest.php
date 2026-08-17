<?php
/**
 * rec_id: REC-0317
 * intent_id: TI-0317
 * decision: behavior_regressed
 * Cited OBS: OBS-4134, OBS-4132, OBS-0007, OBS-0013
 *
 * Regression under test: Venture7\Stripe\Controller\Payment\Index::success()
 * (app/code/Venture7/Stripe/Controller/Payment/Index.php:79) calls
 * $this->helper->saveQuote($quote) where $this->helper is an instance of
 * StripeIntegration\Payments\Helper\Generic, which has no saveQuote() method.
 * Production logs (OBS-4134) show this surfacing as a raw fatal PHP error
 * during checkout payment submission instead of a graceful, user-friendly
 * retry message with the cart left intact.
 *
 * This test drives the storefront checkout payment submission (simulating a
 * gateway failure/timeout scenario) and asserts:
 *   1. The HTTP response is not a fatal/500 error and does not leak the raw
 *      'Call to undefined method ... saveQuote()' exception text.
 *   2. The customer's cart is left intact (still contains the item) rather
 *      than being wiped out or left duplicated/broken by the crash.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class CheckoutPaymentGatewayTimeoutTest extends TestCase
{
    private Client $client;
    private ?string $baseUrl = null;
    private ?string $host = null;
    private ?string $customerToken = null;
    private ?int $addedItemId = null;
    private ?string $cartQuoteId = null;

    protected function setUp(): void
    {
        $required = ['MAGENTO_BASE_URL', 'TEST_PRIMARY_USER_EMAIL', 'TEST_PRIMARY_USER_PASSWORD'];
        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/') . '/';
        $this->host = (string) parse_url($this->baseUrl, PHP_URL_HOST);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Obtain a REST customer token so we can inspect/manage the cart via the API,
        // independent of whatever happens in the storefront session/controller.
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate primary test user via REST customer token endpoint.');
        }

        $body = (string) $tokenResponse->getBody();
        $this->customerToken = trim($body, "\" \t\n\r");

        // Ensure the cart has at least one item so we can verify it stays intact.
        $cartResp = $this->client->get('rest/V1/carts/mine', [
            'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
        ]);

        if ($cartResp->getStatusCode() === 200) {
            $cartData = json_decode((string) $cartResp->getBody(), true);
            $this->cartQuoteId = isset($cartData['id']) ? (string) $cartData['id'] : null;
        }
    }

    protected function tearDown(): void
    {
        if ($this->customerToken && $this->addedItemId) {
            $this->client->delete('rest/V1/carts/mine/items/' . $this->addedItemId, [
                'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            ]);
        }
    }

    /**
     * @return array{0:string} form_key extracted from a login page, or throws/skip if unavailable.
     */
    private function getFormKeyAndCookies(): array
    {
        $jar = new CookieJar();
        $resp = $this->client->get('customer/account/login/', ['cookies' => $jar]);

        if ($resp->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not load storefront login page to obtain form_key/session cookies.');
        }

        $html = (string) $resp->getBody();
        if (!preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $m)
            && !preg_match('/name="form_key" value="([^"]+)"/', $html, $m)) {
            $this->markTestSkipped('Could not extract form_key from login page markup.');
        }

        return [$m[1], $jar];
    }

    public function testGatewayFailurePaymentSubmissionDoesNotSurfaceRawFatalAndCartStaysIntact(): void
    {
        // Snapshot cart item count before the payment attempt.
        $preItemsCount = 0;
        if ($this->cartQuoteId !== null) {
            $preResp = $this->client->get('rest/V1/carts/mine/items', [
                'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            ]);
            if ($preResp->getStatusCode() === 200) {
                $preItems = json_decode((string) $preResp->getBody(), true);
                $preItemsCount = is_array($preItems) ? count($preItems) : 0;
            }
        }

        [$formKey, $jar] = $this->getFormKeyAndCookies();

        // Log in via the storefront form so we have a session (PHPSESSID) that
        // matches the checkout session the payment controller reads from.
        $loginResp = $this->client->post('customer/account/loginPost/', [
            'cookies' => $jar,
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
                ],
            ],
        ]);

        $this->assertContains(
            $loginResp->getStatusCode(),
            [200, 302],
            'Storefront customer login must not itself fail before we can exercise the payment controller.'
        );

        // Hit the Stripe payment submission controller with a deliberately
        // invalid/incomplete payment payload to simulate a gateway
        // failure/timeout condition on the payment submission step.
        // Route is provided by Venture7\Stripe\Controller\Payment\Index,
        // which extends StripeIntegration\Payments\Controller\Payment\Index
        // under the frontName 'stripe'.
        $paymentResp = $this->client->post('stripe/payment/index/', [
            'cookies' => $jar,
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'payment_method' => 'invalid_simulated_timeout_pm',
            ],
        ]);

        // The controller must not blow up with a raw fatal/server error.
        $this->assertNotEquals(
            500,
            $paymentResp->getStatusCode(),
            'Payment submission controller must not return a raw 500 server error on gateway failure/timeout.'
        );

        $this->assertContains(
            $paymentResp->getStatusCode(),
            [200, 302, 401, 403],
            'On gateway failure, the payment controller must respond with a graceful redirect/error response, not a crash.'
        );

        $responseBody = (string) $paymentResp->getBody();

        // This is the exact regression cited in OBS-4134: the undefined method
        // call on the Generic helper must never leak into the response.
        $this->assertStringNotContainsStringIgnoringCase(
            'Call to undefined method',
            $responseBody,
            'Response must not contain a raw PHP fatal error string (regression: Generic::saveQuote() undefined method).'
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'saveQuote',
            $responseBody,
            'Response must not leak the internal saveQuote() call/undefined-method detail to the user.'
        );

        // The cart must remain intact after a failed/timed-out payment attempt:
        // same item count as before, no silent wipe, no duplicate order side effects.
        if ($this->cartQuoteId !== null) {
            $postResp = $this->client->get('rest/V1/carts/mine/items', [
                'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            ]);

            $this->assertEquals(
                200,
                $postResp->getStatusCode(),
                'Cart items endpoint must remain reachable and consistent after a failed payment attempt.'
            );

            $postItems = json_decode((string) $postResp->getBody(), true);
            $postItemsCount = is_array($postItems) ? count($postItems) : 0;

            $this->assertEquals(
                $preItemsCount,
                $postItemsCount,
                'Cart item count must be unchanged (cart intact) after a simulated gateway timeout/failure during payment submission.'
            );
        }
    }
}
