<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0187
 * intent_id: TI-0187
 * decision: behavior_regressed
 * Cited observations:
 *  - OBS-0002: CRITICAL, 28x "Undefined array key \"exp_month\"" in
 *    Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml:126
 *  - OBS-0015: ERROR, 6x "Attempt to read property \"last4\" on null" in
 *    Venture7/Stripe/Helper/Card.php:494
 *
 * Asserts the saved cards page loads cleanly (HTTP 200), leaks no PHP
 * warnings/notices related to exp_month or last4, and actually renders a
 * masked last-4-digit card number together with a non-empty expiry date.
 */
class SavedCardsListNoPhpWarningsTest extends TestCase
{
    private Client $client;
    private CookieJar $jar;
    private string $baseUrl;

    protected function setUp(): void
    {
        foreach (['MAGENTO_BASE_URL', 'TEST_PRIMARY_USER_EMAIL', 'TEST_PRIMARY_USER_PASSWORD'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/') . '/';
        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        $this->jar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'cookies' => $this->jar,
            'http_errors' => false,
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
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

    private function login(): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login/');
        $this->assertSame(200, $loginPage->getStatusCode(), 'Could not load customer login page.');

        $formKey = $this->extractFormKey((string) $loginPage->getBody());
        $this->assertNotNull($formKey, 'Could not extract form_key from login page.');

        $response = $this->client->request('POST', 'customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
                ],
            ],
            'allow_redirects' => true,
        ]);

        $this->assertContains($response->getStatusCode(), [200, 302], 'Login request failed.');
    }

    public function testSavedCardsListRendersCleanlyWithMaskedNumberAndExpiry(): void
    {
        $this->login();

        // Venture7/Stripe overrides the core Magento vault "saved cards" page
        // (customer/payment_methods.phtml, cited in OBS-0002) which is served
        // from the vault cards listing route.
        $response = $this->client->request('GET', 'vault/cards/listaction', [
            'allow_redirects' => true,
        ]);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Saved cards page must return HTTP 200 without erroring (regression guard for OBS-0002/OBS-0015).'
        );

        $body = (string) $response->getBody();

        // OBS-0002: "Undefined array key exp_month" in payment_methods.phtml:126
        $this->assertStringNotContainsString(
            'exp_month',
            $body,
            'Page leaked the "exp_month" undefined array key warning (OBS-0002 regression).'
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'Undefined array key',
            $body,
            'Page leaked a PHP "Undefined array key" warning (OBS-0002 regression).'
        );

        // OBS-0015: "Attempt to read property last4 on null" in Card.php:494
        $this->assertStringNotContainsStringIgnoringCase(
            'Attempt to read property',
            $body,
            'Page leaked a PHP "Attempt to read property on null" warning (OBS-0015 regression).'
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'last4',
            $body,
            'Page leaked a raw "last4" property reference/warning (OBS-0015 regression).'
        );

        foreach (['Warning:', 'Notice:', 'Fatal error', 'Deprecated:'] as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $body,
                "Page rendered with a leaked PHP diagnostic (\"{$needle}\")."
            );
        }

        // The saved cards list must actually render card detail: a masked
        // last-4-digit number...
        $hasMaskedLast4 = (bool) preg_match('/\d{4}(?!\d)/', $body);
        $this->assertTrue(
            $hasMaskedLast4,
            'Expected at least one masked card last-4-digit sequence to be rendered on the saved cards page.'
        );

        // ...and a non-empty expiry date (MM/YY or MM/YYYY).
        $hasExpiryDate = (bool) preg_match('/\b(0[1-9]|1[0-2])\s*\/\s*(\d{2}|\d{4})\b/', $body);
        $this->assertTrue(
            $hasExpiryDate,
            'Expected at least one non-empty expiry date (MM/YY or MM/YYYY) to be rendered on the saved cards page.'
        );
    }

    protected function tearDown(): void
    {
        // Read-only GET requests against an existing saved-card list; no
        // cart/order/session state is mutated by this test.
    }
}
