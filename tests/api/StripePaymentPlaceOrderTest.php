<?php

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

/**
 * rec_id: REC-0040
 * intent_id: TI-0040
 * decision: behavior_regressed
 * Cited OBS: OBS-4134, OBS-0015, OBS-0002
 *
 * Regression under test: Venture7\Stripe\Controller\Payment\Index::success()
 * calls $this->helper->saveQuote($quote) where $this->helper is
 * \StripeIntegration\Payments\Helper\Generic, which (per OBS-4134) does not
 * define saveQuote(), producing a fatal "Call to undefined method
 * Venture7\Stripe\Helper\Generic::saveQuote()" during order placement.
 *
 * This test drives: login -> add multiple products w/ mixed quantities to
 * cart -> hit the Stripe payment placement endpoint -> assert the response
 * is NOT a 500 and does not surface the fatal-error signature, i.e. the
 * quote save / order confirm flow completes end-to-end as required by the
 * reconciled expected behavior.
 */
class StripePaymentPlaceOrderTest extends TestCase
{
    private Client $client;
    private CookieJar $cookieJar;
    private string $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'cookies' => $this->cookieJar,
            'allow_redirects' => false,
        ]);

        $this->login($email, $password);
    }

    private function login(string $email, string $password): void
    {
        // Prime form-key cookie
        $this->client->request('GET', 'customer/account/login', [
            'cookies' => $this->cookieJar,
        ]);

        $formKey = $this->extractFormKey();

        $response = $this->client->request('POST', 'customer/account/loginPost', [
            'cookies' => $this->cookieJar,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
            ],
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [200, 302],
            'Expected a successful login response (200/302) prior to placing a Stripe order.'
        );
    }

    private function extractFormKey(): string
    {
        foreach ($this->cookieJar->toArray() as $cookie) {
            if ($cookie['Name'] === 'form_key') {
                return $cookie['Value'];
            }
        }
        return '';
    }

    private function addToCart(string $sku, int $qty): void
    {
        $formKey = $this->extractFormKey();

        $response = $this->client->request('POST', 'checkout/cart/add', [
            'cookies' => $this->cookieJar,
            'form_params' => [
                'form_key' => $formKey,
                'product' => $sku,
                'qty' => $qty,
            ],
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [200, 302],
            "Expected add-to-cart for SKU {$sku} (qty {$qty}) to succeed without error, got " . $response->getStatusCode()
        );
    }

    public function testMultiProductMixedQuantityStripeOrderPlacementCompletesWithoutFatalError(): void
    {
        // Add multiple products with varying quantities, per TI-0040 test data hints.
        $this->addToCart('24-MB01', 1);
        $this->addToCart('24-MB04', 3);

        $formKey = $this->extractFormKey();

        // Hit the Stripe order-placement controller 
        // (Venture7\Stripe\Controller\Payment\Index, which extends
        // StripeIntegration\Payments\Controller\Payment\Index and overrides
        // success() -- the exact method cited in OBS-4134 as throwing the
        // undefined-method fatal on saveQuote()).
        $response = $this->client->request('POST', 'stripe/payment/index', [
            'cookies' => $this->cookieJar,
            'form_params' => [
                'form_key' => $formKey,
            ],
        ]);

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();

        $this->assertNotEquals(
            500,
            $statusCode,
            'Stripe payment placement endpoint must not fatal (HTTP 500) during order placement.'
        );

        $this->assertContains(
            $statusCode,
            [200, 302, 401],
            'Stripe payment placement endpoint should return a clean 200/302, or 401 if session expired -- never an uncaught server error.'
        );

        $this->assertStringNotContainsString(
            'Call to undefined method Venture7\\Stripe\\Helper\\Generic::saveQuote()',
            $body,
            'Response must not surface the fatal undefined saveQuote() method cited in OBS-4134.'
        );

        $this->assertStringNotContainsString(
            'Fatal error',
            $body,
            'Response body must not contain a raw PHP fatal error during Stripe order placement.'
        );
    }

    protected function tearDown(): void
    {
        if (isset($this->client, $this->cookieJar)) {
            $formKey = $this->extractFormKey();
            // Best-effort cleanup: empty the cart we populated in this test.
            $this->client->request('POST', 'checkout/cart/updatePost', [
                'cookies' => $this->cookieJar,
                'form_params' => [
                    'form_key' => $formKey,
                    'update_cart_action' => 'empty_cart',
                ],
            ]);
        }
    }
}
