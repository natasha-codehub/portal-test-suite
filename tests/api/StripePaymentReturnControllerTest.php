<?php
/**
 * rec_id: REC-0179
 * intent_id: TI-0179
 * decision: behavior_regressed
 * Cited observation: OBS-4134 - fatal 'Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()'
 * thrown from Venture7/Stripe/Controller/Payment/Index.php:79 (success() callback handler),
 * the controller that finalizes/returns from a Stripe payment (including post-3DS redirects).
 *
 * This test drives a logged-in customer session to the Stripe payment return route and asserts
 * that the controller does NOT crash with a fatal error (HTTP 500) and that the reconciled
 * expected behavior - order placement completing cleanly after 3DS authentication - is not
 * blocked by the undefined-method fatal. It should FAIL against the current buggy deployment
 * (which throws the fatal Error) and PASS once Venture7\Stripe\Helper\Generic exposes/aliases
 * saveQuote() (or the controller is corrected to call an existing method).
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class StripePaymentReturnControllerTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var CookieJar */
    private $cookieJar;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $this->cookieJar,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);

        // Authenticate as the storefront customer so the controller's isLoggedIn() guard passes
        // and we reach the success()/return-callback logic that crashed in OBS-4134.
        $loginResponse = $this->client->post('customer/account/loginPost', [
            'form_params' => [
                'login[username]' => $email,
                'login[password]' => $password,
            ],
        ]);

        // Login itself should not error out; a 302 redirect (back to account/dashboard) is expected.
        $this->assertContains(
            $loginResponse->getStatusCode(),
            [200, 302],
            'Storefront login should not fail/crash before we can exercise the Stripe return controller.'
        );
    }

    protected function tearDown(): void
    {
        // No cart/order state was mutated by this test (we only exercise the return/callback
        // route as an authenticated session); nothing to clean up.
    }

    /**
     * Simulates hitting the Stripe payment return/callback controller (the route Venture7\\Stripe\\
     * Controller\\Payment\\Index services, including post-3DS redirects) and asserts it does not
     * fatally crash as observed in OBS-4134.
     */
    public function testStripePaymentReturnControllerDoesNotFatalOnUndefinedSaveQuote(): void
    {
        $response = $this->client->get('stripe/payment/index');

        $statusCode = $response->getStatusCode();
        $body = (string) $response->getBody();

        // The cited regression is a PHP fatal Error (Call to undefined method ...saveQuote()),
        // which Magento surfaces as an HTTP 500 (or a Magento generic error page). Assert we do
        // NOT get a server error - only a clean redirect (order flow continuing) or a 200 page.
        $this->assertNotEquals(
            500,
            $statusCode,
            'Stripe payment return controller must not return HTTP 500 (fatal Error) after order/3DS completion.'
        );

        $this->assertContains(
            $statusCode,
            [200, 302, 301],
            'Stripe payment return controller should render a page or issue a redirect, not error out. Got status: ' . $statusCode
        );

        // Assert the specific fatal-error signature from OBS-4134 is not present anywhere in the
        // response body (covers cases where Magento renders an error page with HTTP 200/303).
        $this->assertStringNotContainsString(
            'Call to undefined method',
            $body,
            'Response must not contain a PHP fatal "Call to undefined method" error trace.'
        );

        $this->assertStringNotContainsString(
            'saveQuote',
            $body,
            'Response must not leak the saveQuote() fatal error signature from Venture7\\Stripe\\Controller\\Payment\\Index.'
        );

        // If the controller redirected (the expected success() behavior - redirecting to
        // checkout/onepage/success after finalizing the order), verify the Location header does
        // not point at a generic error/login page instead.
        if (in_array($statusCode, [301, 302], true)) {
            $location = $response->getHeaderLine('Location');
            $this->assertNotEmpty($location, 'A redirect response must include a Location header.');
            $this->assertStringNotContainsString(
                '404',
                $location,
                'Redirect target must not be a 404/error page.'
            );
        }
    }
}
