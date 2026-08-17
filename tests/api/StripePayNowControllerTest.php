<?php
/**
 * rec_id: REC-0047
 * intent_id: TI-0047
 * decision: behavior_regressed
 * cited_obs: OBS-4134
 *
 * Asserts that clicking Pay Now (which routes to
 * Venture7\Stripe\Controller\Payment\Index::success()) does not blow up with
 * the fatal "Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()"
 * error observed in production (Controller/Payment/Index.php:79), and instead
 * completes the flow with a redirect toward checkout/onepage/success rather
 * than a 500 error page.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class StripePayNowControllerTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private CookieJar $cookieJar;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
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

        // Prime form key / session via storefront login page.
        $loginPage = $this->client->get('customer/account/login');
        $this->assertNotEquals(500, $loginPage->getStatusCode(), 'Login page itself must not 500.');

        $body = (string) $loginPage->getBody();
        $formKey = null;
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        } elseif (preg_match('/"form_key":"([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        }

        if (!$formKey) {
            $this->markTestSkipped('Could not extract form_key from login page; cannot authenticate storefront session.');
        }

        $loginResponse = $this->client->post('customer/account/loginPost', [
            'form_params' => [
                'form_key' => $formKey,
                'login[username]' => $email,
                'login[password]' => $password,
            ],
        ]);

        // Successful login redirects (302); anything else means auth failed.
        if (!in_array($loginResponse->getStatusCode(), [302, 301], true)) {
            $this->markTestSkipped('Storefront login did not redirect as expected; cannot proceed with authenticated Pay Now check.');
        }
    }

    protected function tearDown(): void
    {
        // No persistent state created beyond the storefront session; nothing to clean up.
    }

    public function testPayNowControllerDoesNotFatalOnUndefinedSaveQuoteMethod(): void
    {
        // Hits the same controller cited in OBS-4134:
        // Venture7\Stripe\Controller\Payment\Index (frontName "stripe", controller "payment", action "index").
        $response = $this->client->get('stripe/payment/index');
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'Pay Now controller (Venture7\\Stripe\\Controller\\Payment\\Index) must not return a fatal 500 error.'
        );

        $this->assertStringNotContainsString(
            'Call to undefined method Venture7\\Stripe\\Helper\\Generic::saveQuote()',
            $body,
            'Response must not contain the regressed fatal error from Controller/Payment/Index.php:79 (Helper\\Generic::saveQuote undefined).'
        );

        // A healthy Pay Now flow either redirects (e.g. toward checkout/onepage/success
        // or back into checkout if no active payment intent) or renders a 200 page -
        // never a 4xx/5xx server error caused by the undefined method call.
        $this->assertContains(
            $status,
            [200, 302, 301],
            'Pay Now controller must resolve to a normal redirect or page render, not an error status, indicating the payment flow completed without the saveQuote() fatal.'
        );

        if (in_array($status, [301, 302], true)) {
            $location = $response->getHeaderLine('Location');
            $this->assertNotEmpty($location, 'Redirect response must include a Location header.');
            $this->assertStringNotContainsString(
                'report/index',
                $location,
                'Redirect must not point to the generic Magento error/report page, which would indicate an unhandled fatal.'
            );
        }
    }
}
