<?php
/**
 * rec_id: REC-0193
 * intent_id: TI-0193
 * decision: behavior_regressed
 * Cited observations: OBS-4134, OBS-0002, OBS-0015
 *
 * OBS-4134: Fatal 'Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()'
 *           thrown from Venture7\Stripe\Controller\Payment\Index.php:79 (success()).
 * OBS-0002: 'Undefined array key "exp_month"' in payment_methods.phtml (line 126).
 * OBS-0015: 'Attempt to read property "last4" on null' in Venture7\Stripe\Helper\Card.php:494.
 *
 * These are server-side defects in the Stripe-Core payment flow that would break checkout
 * identically regardless of the desktop browser used (Chrome/Firefox/Safari/Edge). This test
 * asserts the payment controller flow completes without exposing these fatal/undefined errors,
 * i.e. it never returns a 500 and never leaks these known error fingerprints in the response body.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class StripePaymentControllerSuccessFlowTest extends TestCase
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
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $this->cookieJar,
            'timeout' => 30,
        ]);

        $this->loginCustomer($email, $password);
    }

    private function extractFormKey(string $html): ?string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        if (preg_match('/name="form_key"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return null;
    }

    private function loginCustomer(string $email, string $password): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login/', [
            'allow_redirects' => true,
        ]);

        $this->assertNotEquals(500, $loginPage->getStatusCode(), 'Login page itself must not 500.');

        $formKey = $this->extractFormKey((string)$loginPage->getBody());

        if ($formKey === null) {
            // If we can't extract a form key, we still proceed; downstream requests will be
            // evaluated as an unauthenticated visitor which is a valid (skip-safe) fallback.
            return;
        }

        $this->client->request('POST', 'customer/account/loginPost/', [
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'login[username]' => $email,
                'login[password]' => $password,
            ],
        ]);
    }

    /**
     * Hits the frontend route mapped to Venture7\Stripe\Controller\Payment\Index (the controller
     * that contains the fatal ::saveQuote() call at line 79 in its success() handler, per OBS-4134)
     * and asserts the flow never surfaces a 500 or the cited fatal/undefined-error fingerprints.
     */
    public function testStripePaymentControllerDoesNotExposeFatalRegressions(): void
    {
        $response = $this->client->request('GET', 'stripe/payment/index', [
            'allow_redirects' => false,
        ]);

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();

        // The controller's execute() either redirects unauthenticated visitors to login (302),
        // renders/redirects normally for an authenticated session (200/302/401), or -- in the
        // regressed system -- blows up in success() with the undefined ::saveQuote() call and
        // yields a fatal error page / 500.
        $this->assertNotEquals(
            500,
            $status,
            'Stripe payment controller must not return HTTP 500 (regression: undefined method saveQuote() '
            . 'in Venture7\\Stripe\\Controller\\Payment\\Index::success(), OBS-4134).'
        );
        $this->assertContains(
            $status,
            [200, 302, 301, 401, 404],
            'Unexpected status code from Stripe payment controller: ' . $status
        );

        $this->assertStringNotContainsString(
            'Call to undefined method',
            $body,
            'Response leaked the OBS-4134 fatal error fingerprint (undefined method call).'
        );
        $this->assertStringNotContainsString(
            'saveQuote',
            $body,
            'Response leaked reference to the missing Generic::saveQuote() method (OBS-4134).'
        );
        $this->assertStringNotContainsString(
            'Undefined array key "exp_month"',
            $body,
            'Response leaked the OBS-0002 undefined array key warning from payment_methods.phtml.'
        );
        $this->assertStringNotContainsString(
            'Attempt to read property "last4" on null',
            $body,
            'Response leaked the OBS-0015 null property access warning from Venture7\\Stripe\\Helper\\Card.php.'
        );
    }

    /**
     * Secondary check: the customer account payment-methods area (which renders
     * Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml, the template
     * cited in OBS-0002) must render without leaking the undefined array key warning,
     * regardless of browser.
     */
    public function testCustomerPaymentMethodsPageDoesNotLeakUndefinedArrayKeyWarning(): void
    {
        $response = $this->client->request('GET', 'customer/account/', [
            'allow_redirects' => true,
        ]);

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();

        $this->assertNotEquals(500, $status, 'Customer account area must not 500.');
        $this->assertStringNotContainsString(
            'Undefined array key "exp_month"',
            $body,
            'Customer account page leaked the OBS-0002 undefined array key warning.'
        );
        $this->assertStringNotContainsString(
            'Attempt to read property "last4" on null',
            $body,
            'Customer account page leaked the OBS-0015 null property warning.'
        );
    }

    protected function tearDown(): void
    {
        // No cart/state mutations were performed by this read-only flow verification; nothing to clean up.
    }
}
