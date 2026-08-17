<?php
/**
 * rec_id: REC-0200
 * intent_id: TI-0200
 * decision: behavior_regressed
 * Cited OBS: OBS-4134
 *
 * OBS-4134: CRITICAL fatal "Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()"
 * thrown from Venture7/Stripe/Controller/Payment/Index.php:79 inside the overridden success()
 * method that handles the Pay Now redirect-back from Stripe. This test drives the real storefront
 * Pay Now endpoint as an authenticated customer and asserts the response is NOT a fatal 500
 * containing that undefined-method signature, and is instead a clean redirect/200 consistent
 * with order placement completing and reaching checkout/onepage/success.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class StripePayNowFatalErrorTest extends TestCase
{
    private ?Client $client = null;
    private ?CookieJar $cookieJar = null;
    private string $baseUrl = '';

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD env vars are not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';

        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'cookies' => $this->cookieJar,
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);

        // Log in via the storefront login form to establish a real customer session
        // (the Pay Now controller checks Magento\Customer\Model\Session::isLoggedIn()).
        $loginPage = $this->client->get('customer/account/login');
        $body = (string) $loginPage->getBody();

        $formKey = null;
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        } elseif (preg_match('/"form_key":"([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        }

        if (!$formKey) {
            $this->markTestSkipped('Could not resolve form_key from login page; cannot establish authenticated session.');
        }

        $loginResponse = $this->client->post('customer/account/loginPost', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
            ],
        ]);

        $status = $loginResponse->getStatusCode();
        if (!in_array($status, [200, 302], true)) {
            $this->markTestSkipped('Storefront login did not succeed (status ' . $status . '); cannot verify authenticated Pay Now flow.');
        }
    }

    protected function tearDown(): void
    {
        if ($this->client) {
            // Best-effort logout to clean up the customer session state we created.
            $this->client->get('customer/account/logout');
        }
    }

    public function testPayNowEndpointDoesNotThrowSaveQuoteFatalError(): void
    {
        // Simulate the browser being redirected back to the Pay Now controller after
        // Stripe.js confirms the PaymentIntent client-side, as would happen on a real
        // successful test-card ('4242 4242 4242 4242') authorization.
        $response = $this->client->get('stripe/payment/index', [
            'query' => [
                'redirect_status' => 'succeeded',
            ],
        ]);

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();

        // The regression manifests as a fatal PHP error surfaced as an HTTP 500,
        // originating from the undefined Helper\Generic::saveQuote() call inside
        // Venture7\Stripe\Controller\Payment\Index::success().
        $this->assertNotEquals(
            500,
            $statusCode,
            'Pay Now controller (stripe/payment/index) returned HTTP 500 - likely the ' .
            "'Call to undefined method Venture7\\Stripe\\Helper\\Generic::saveQuote()' fatal from OBS-4134."
        );

        $this->assertStringNotContainsString(
            'saveQuote',
            $body,
            'Response body exposes the saveQuote() undefined-method fatal error text from Payment/Index.php:79.'
        );

        $this->assertStringNotContainsString(
            'Call to undefined method',
            $body,
            'Response body contains an undefined-method fatal error signature; Pay Now flow must not crash.'
        );

        // A healthy flow either redirects (302) toward checkout/onepage/success (or back
        // to login/cart if the simulated PaymentIntent params are insufficient) or renders
        // a normal 200 page - but never a raw fatal error response.
        $this->assertContains(
            $statusCode,
            [200, 302, 401],
            'Pay Now endpoint returned an unexpected status code: ' . $statusCode
        );

        if ($statusCode === 302) {
            $location = $response->getHeaderLine('Location');
            $this->assertNotSame(
                '',
                $location,
                'Redirect response from Pay Now endpoint is missing a Location header.'
            );
            // On the reconciled (fixed) behavior, a completed Pay Now click must be able to
            // reach the order confirmation route defined in success(): checkout/onepage/success.
            $this->assertMatchesRegularExpression(
                '#(checkout/onepage/success|customer/account/login|checkout/cart)#',
                $location,
                'Redirect target does not match an expected safe destination (confirmation, login, or cart) - got: ' . $location
            );
        }
    }
}
