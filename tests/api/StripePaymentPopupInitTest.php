<?php

/**
 * rec_id: REC-0176
 * intent_id: TI-0176
 * decision: behavior_regressed
 * matched_observations: OBS-4134
 *
 * OBS-4134: "Error: Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote() in
 * .../app/code/Venture7/Stripe/Controller/Payment/Index.php:79" (4 occurrences, 2026-08-03).
 *
 * This test exercises the storefront route serviced by Venture7\Stripe\Controller\Payment\Index
 * (a preference over StripeIntegration\Payments\Controller\Payment\Index, front name "stripe")
 * as the step that opens/initializes the Stripe payment popup during checkout, and asserts the
 * server does NOT surface the fatal undefined-method error / a 500 response.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class StripePaymentPopupInitTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private CookieJar $jar;
    private string $host;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $parsedHost = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $this->host = $parsedHost;
        $this->jar = CookieJar::fromArray([], $this->host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $this->jar,
            'timeout' => 30,
        ]);

        $this->loginAsPrimaryUser($email, $password);
    }

    private function extractFormKey(string $html): ?string
    {
        if (preg_match('/name="form_key"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return null;
    }

    private function loginAsPrimaryUser(string $email, string $password): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login', [
            'allow_redirects' => true,
        ]);

        $formKey = $this->extractFormKey((string) $loginPage->getBody());

        if ($formKey === null) {
            $this->markTestSkipped('Could not extract form_key from customer login page; environment not reachable as expected.');
        }

        $loginResponse = $this->client->request('POST', 'customer/account/loginPost', [
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
            ],
        ]);

        // Successful storefront login normally results in a redirect (302).
        $this->assertContains(
            $loginResponse->getStatusCode(),
            [302, 200],
            'Expected a redirect (or 200 render) after submitting customer login credentials.'
        );
    }

    private function tryAddItemToActiveQuote(): void
    {
        // Best-effort: attempt to add a product to the cart via the storefront cart controller so
        // the payment step precondition ("a product is in the cart") is satisfied. This is a
        // non-critical precondition for the specific fatal-error regression under test, so failures
        // here are tolerated and do not fail the test.
        $sku = $_ENV['TEST_STRIPE_PRODUCT_SKU'] ?? null;
        $productId = $_ENV['TEST_STRIPE_PRODUCT_ID'] ?? null;

        if (!$productId) {
            return;
        }

        try {
            $cartPage = $this->client->request('GET', 'checkout/cart/', ['allow_redirects' => true]);
            $formKey = $this->extractFormKey((string) $cartPage->getBody());

            if ($formKey === null) {
                return;
            }

            $this->client->request('POST', 'checkout/cart/add', [
                'allow_redirects' => false,
                'form_params' => [
                    'form_key' => $formKey,
                    'product' => $productId,
                    'qty' => 1,
                ],
            ]);
        } catch (\Throwable $e) {
            // Ignore - best effort only.
        }
    }

    protected function tearDown(): void
    {
        // Attempt to clear the cart so state doesn't leak between test runs (best effort).
        try {
            $cartPage = $this->client->request('GET', 'checkout/cart/', ['allow_redirects' => true]);
            $formKey = $this->extractFormKey((string) $cartPage->getBody());
            if ($formKey !== null && preg_match_all('/name="cart\[(\d+)\]\[qty\]"/', (string) $cartPage->getBody(), $matches)) {
                foreach ($matches[1] as $itemId) {
                    $this->client->request('POST', 'checkout/cart/updatePost', [
                        'allow_redirects' => false,
                        'form_params' => [
                            'form_key' => $formKey,
                            'update_cart_action' => 'update_qty',
                            'cart' => [
                                $itemId => ['qty' => 0, 'remove' => 1],
                            ],
                        ],
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // Ignore - best effort cleanup only.
        }
    }

    public function testStripePaymentPopupInitDoesNotFatal(): void
    {
        $this->tryAddItemToActiveQuote();

        // Hit the storefront route serviced by Venture7\Stripe\Controller\Payment\Index, which is
        // the entry point that triggers the Stripe payment popup during checkout.
        $response = $this->client->request('GET', 'stripe/payment/index', [
            'allow_redirects' => false,
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'The Stripe payment popup initialization route must not return a fatal 500 error.'
        );

        $this->assertContains(
            $status,
            [200, 302, 301, 401, 404],
            sprintf('Unexpected status code %d from stripe/payment/index; expected a clean, non-fatal response.', $status)
        );

        $this->assertStringNotContainsString(
            'Call to undefined method',
            $body,
            'Response must not surface the undefined-method fatal error (regression from OBS-4134).'
        );

        $this->assertStringNotContainsString(
            'saveQuote',
            $body,
            'Response must not surface the Venture7\\Stripe\\Helper\\Generic::saveQuote() fatal error text (regression from OBS-4134).'
        );
    }
}
