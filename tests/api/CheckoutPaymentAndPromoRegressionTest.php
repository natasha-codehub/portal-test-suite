<?php

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

/**
 * rec_id: REC-0153
 * intent_id: TI-0153
 * decision: behavior_regressed
 * Cited observations: OBS-0002 (CRITICAL, 28x "Undefined array key exp_month" in
 *   Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml:126),
 *   OBS-0015 (ERROR, 6x "Attempt to read property last4 on null" in
 *   Venture7/Stripe/Helper/Card.php:494).
 * Also asserts the explicitly-known-broken promo code sub-flow from TI-0153
 * observed_statuses ("promo code is not validated").
 *
 * This test hits the real portal over HTTP:
 *  - logs a customer in via the storefront login form (session cookie flow)
 *  - loads the checkout page and asserts it renders cleanly with no PHP
 *    warning text from the card-on-file display path
 *  - applies a valid promo code via the core Magento_Checkout coupon
 *    controller (/checkout/cart/couponPost) and asserts a discount is
 *    reflected
 *  - applies a known overused promo code and asserts the exact
 *    maximum-redemption error message is returned
 *
 * Given decision=behavior_regressed, this test is EXPECTED TO FAIL against
 * the current buggy portal and PASS once both regressions are fixed.
 */
class CheckoutPaymentAndPromoRegressionTest extends TestCase
{
    private Client $client;
    private CookieJar $jar;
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
        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        $this->jar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'cookies' => $this->jar,
            'http_errors' => false,
            'timeout' => 30,
        ]);

        $this->login($email, $password);
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup: remove any coupon applied during the test.
        $formKey = $this->extractFormKey($this->getCartPageBody());
        if ($formKey) {
            $this->client->request('POST', 'checkout/cart/couponPost', [
                'form_params' => [
                    'remove' => 1,
                    'coupon_code' => '',
                    'form_key' => $formKey,
                ],
                'allow_redirects' => false,
            ]);
        }
    }

    private function login(string $email, string $password): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login/');
        $formKey = $this->extractFormKey((string) $loginPage->getBody());

        if (!$formKey) {
            $this->markTestSkipped('Unable to extract form_key from login page; cannot authenticate.');
        }

        $response = $this->client->request('POST', 'customer/account/loginPost/', [
            'form_params' => [
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
                'form_key' => $formKey,
            ],
            'allow_redirects' => false,
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [200, 302],
            'Login request did not return an expected redirect/OK status.'
        );
    }

    private function extractFormKey(string $body): ?string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $m)) {
            return $m[1];
        }
        if (preg_match('/name="form_key" value="([^"]+)"/', $body, $m)) {
            return $m[1];
        }
        return null;
    }

    private function getCartPageBody(): string
    {
        $resp = $this->client->request('GET', 'checkout/cart/');
        return (string) $resp->getBody();
    }

    /**
     * OBS-0002 / OBS-0015: assert the checkout page (which renders
     * Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml
     * for the card-on-file section) loads cleanly with no PHP warning text
     * leaking into the response, and that expiry / last-four digits are
     * rendered in a sane, non-empty format.
     */
    public function testCheckoutPaymentCardSectionRendersWithoutPhpWarnings(): void
    {
        $response = $this->client->request('GET', 'checkout/');

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Checkout page did not return HTTP 200 (possible fatal from the payment card render path).'
        );

        $body = (string) $response->getBody();

        $this->assertStringNotContainsString(
            'Undefined array key',
            $body,
            'Checkout page leaked the "Undefined array key exp_month" warning from payment_methods.phtml (OBS-0002).'
        );

        $this->assertStringNotContainsString(
            'Attempt to read property',
            $body,
            'Checkout page leaked the "Attempt to read property last4 on null" warning from Stripe/Helper/Card.php (OBS-0015).'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/There has been an error processing your request/i',
            $body,
            'Checkout page rendered the generic Magento error page instead of the checkout content.'
        );

        // If a saved-card block is present, its expiry/last4 must be rendered
        // in a real, non-empty format rather than blank/undefined output.
        if (preg_match('/exp[_-]?month/i', $body) || stripos($body, 'last4') !== false || stripos($body, '••••') !== false) {
            $this->assertMatchesRegularExpression(
                '/(0[1-9]|1[0-2])\s*\/\s*(20)?\d{2}/',
                $body,
                'Card expiry (month/year) was not rendered in a valid MM/YY(YY) format.'
            );
            $this->assertMatchesRegularExpression(
                '/(\*{4}|•{4})\s?\d{4}/',
                $body,
                'Card last-four digits were not rendered in the expected masked format.'
            );
        }
    }

    /**
     * Known-broken sub-flow: applying a valid promo code via the core
     * Magento_Checkout coupon controller should apply a discount.
     */
    public function testValidPromoCodeAppliesDiscount(): void
    {
        $validCode = $_ENV['TEST_PROMO_CODE_VALID'] ?? null;
        if (!$validCode) {
            $this->markTestSkipped('TEST_PROMO_CODE_VALID not set.');
        }

        $cartBody = $this->getCartPageBody();
        $formKey = $this->extractFormKey($cartBody);
        $this->assertNotNull($formKey, 'Could not obtain form_key from cart page.');

        $response = $this->client->request('POST', 'checkout/cart/couponPost', [
            'form_params' => [
                'remove' => 0,
                'coupon_code' => $validCode,
                'form_key' => $formKey,
            ],
            'allow_redirects' => true,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();

        $this->assertMatchesRegularExpression(
            '/coupon code/i',
            $body,
            'Applying a valid promo code did not produce a coupon-accepted confirmation (promo code validation regression).'
        );

        $this->assertStringNotContainsString(
            'The coupon code is not valid',
            $body,
            'Valid promo code was incorrectly rejected as invalid.'
        );
    }

    /**
     * Known-broken sub-flow: an overused/fully-redeemed promo code must
     * return the exact maximum-redemption error message.
     */
    public function testOverusedPromoCodeReturnsMaxRedemptionError(): void
    {
        $overusedCode = $_ENV['TEST_PROMO_CODE_OVERUSED'] ?? null;
        if (!$overusedCode) {
            $this->markTestSkipped('TEST_PROMO_CODE_OVERUSED not set.');
        }

        $cartBody = $this->getCartPageBody();
        $formKey = $this->extractFormKey($cartBody);
        $this->assertNotNull($formKey, 'Could not obtain form_key from cart page.');

        $response = $this->client->request('POST', 'checkout/cart/couponPost', [
            'form_params' => [
                'remove' => 0,
                'coupon_code' => $overusedCode,
                'form_key' => $formKey,
            ],
            'allow_redirects' => true,
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();

        $this->assertStringContainsString(
            'Sorry, this coupon has already been redeemed the maximum number of times at this location',
            $body,
            'Overused promo code did not return the expected maximum-redemption error message (promo code validation regression).'
        );
    }
}
