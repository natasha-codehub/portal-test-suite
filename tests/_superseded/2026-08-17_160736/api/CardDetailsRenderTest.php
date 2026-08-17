<?php
/**
 * rec_id: REC-0002
 * intent_id: TI-0002
 * decision: behavior_regressed
 * Cited OBS: OBS-0015, OBS-0002
 *
 * Regression target: Venture7/Stripe/Helper/Card.php (line ~494) throws
 * "Attempt to read property \"last4\" on null" and the associated
 * Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml
 * (line ~126) throws "Undefined array key \"exp_month\"" when the card
 * details step/section renders during onboarding. This test logs in as
 * the primary test customer, requests the account page where the card
 * details section is rendered, and asserts a clean response with no
 * PHP warning/undefined-key text and no crash (non-500) status.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class CardDetailsRenderTest extends TestCase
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
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: $this->baseUrl;

        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $this->cookieJar,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);

        // Prime the form_key by loading the login page first.
        $loginPage = $this->client->request('GET', '/customer/account/login/');
        if ($loginPage->getStatusCode() >= 500) {
            $this->markTestSkipped('Login page not reachable (status ' . $loginPage->getStatusCode() . '); cannot verify onboarding card details render.');
        }

        $body = (string)$loginPage->getBody();
        $formKey = null;
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        } elseif (preg_match('/name="form_key"\s+value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        }

        if (!$formKey) {
            $this->markTestSkipped('Could not extract form_key from login page; cannot authenticate.');
        }

        $loginResponse = $this->client->request('POST', '/customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login[username]' => $email,
                'login[password]' => $password,
            ],
        ]);

        $this->assertContains(
            $loginResponse->getStatusCode(),
            [302, 200],
            'Expected a redirect (or 200) after login attempt, got ' . $loginResponse->getStatusCode()
        );
    }

    protected function tearDown(): void
    {
        // Read-only test; no cart/state mutation to clean up.
        $this->client = null;
        $this->cookieJar = null;
    }

    /**
     * Loads the customer account page that renders the card details section
     * (Venture7/Stripe payment_methods.phtml) and asserts it renders cleanly
     * without the null-property or undefined-array-key warnings observed in
     * production, and does not 500.
     */
    public function testCardDetailsSectionRendersWithoutWarnings(): void
    {
        // Follow the redirect from login manually, then request the account
        // dashboard where the saved card / payment methods block is rendered.
        $dashboard = $this->client->request('GET', '/customer/account/', [
            'allow_redirects' => true,
        ]);

        $statusCode = $dashboard->getStatusCode();

        $this->assertNotEquals(
            500,
            $statusCode,
            'Card details / account dashboard page must not return a 500 error (regression: null property / undefined array key in Card.php or payment_methods.phtml).'
        );

        $this->assertContains(
            $statusCode,
            [200, 302],
            'Expected account dashboard to return 200 (or a redirect if unauthenticated), got ' . $statusCode
        );

        $body = (string)$dashboard->getBody();

        $this->assertStringNotContainsString(
            'Attempt to read property "last4" on null',
            $body,
            'Card details rendering must not throw "Attempt to read property last4 on null" (Venture7/Stripe/Helper/Card.php regression, OBS-0015).'
        );

        $this->assertStringNotContainsString(
            'Undefined array key "exp_month"',
            $body,
            'Card details rendering must not throw "Undefined array key exp_month" (Venture7/Stripe payment_methods.phtml regression, OBS-0002).'
        );

        $this->assertStringNotContainsString(
            'Fatal error',
            $body,
            'Card details / onboarding page body must not contain an unhandled fatal error.'
        );
    }
}
