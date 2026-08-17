<?php
/**
 * rec_id: REC-0170
 * intent_id: TI-0170
 * decision: behavior_regressed
 * cited_observations: OBS-4134
 *
 * OBS-4134 shows a CRITICAL fatal error "Call to undefined method
 * Venture7\Stripe\Helper\Generic::saveQuote()" thrown from
 * app/code/Venture7/Stripe/Controller/Payment/Index.php:79 (success()),
 * which is invoked as part of the checkout payment step for the Stripe
 * payment method. This test asserts that the checkout payment step page
 * and the payment-methods REST endpoint respond cleanly (no 500 / no
 * fatal-error text) for an authenticated customer with an active cart,
 * instead of surfacing the cited fatal error which would break the
 * Stripe form rendering (card/expiry/CVV iframe fields).
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class CheckoutStripePaymentStepControllerTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var CookieJar */
    private $cookieJar;

    /** Exact fatal error string cited in OBS-4134 */
    private const CITED_FATAL_ERROR = 'Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()';

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL and TEST_PRIMARY_USER_PASSWORD must be set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $this->cookieJar,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // No persistent state is created by this test; nothing to clean up.
    }

    private function extractFormKey(string $html): ?string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        if (preg_match('/name="form_key"[^>]*value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return null;
    }

    private function loginAsCustomer(): void
    {
        $loginPage = $this->client->get('customer/account/login');
        $this->assertSame(200, $loginPage->getStatusCode(), 'Login page must be reachable.');
        $formKey = $this->extractFormKey((string) $loginPage->getBody());

        $this->assertNotNull($formKey, 'form_key must be present on the login page.');

        $response = $this->client->post('customer/account/loginPost', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
                ],
            ],
            'allow_redirects' => false,
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [302, 200],
            'Customer login must succeed (redirect or 200), not error out.'
        );
    }

    /**
     * Storefront checkout page (payment step) must render cleanly for a
     * logged-in customer and must not surface the fatal error cited in
     * OBS-4134 thrown from Venture7\Stripe\Controller\Payment\Index.php.
     */
    public function testCheckoutPaymentStepRendersWithoutStripeSaveQuoteFatal(): void
    {
        $this->loginAsCustomer();

        $checkoutResponse = $this->client->get('checkout/', [
            'allow_redirects' => false,
        ]);

        $status = $checkoutResponse->getStatusCode();
        $body = (string) $checkoutResponse->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'Checkout page must not return a server error (500) while rendering the payment step.'
        );

        $this->assertContains(
            $status,
            [200, 302],
            'Checkout page must return a clean 200 (rendered) or 302 (redirect), not an error status.'
        );

        $this->assertStringNotContainsString(
            self::CITED_FATAL_ERROR,
            $body,
            'Checkout payment step page must not expose the fatal "saveQuote" error from Venture7\Stripe\Controller\Payment\Index.php cited in OBS-4134.'
        );
    }

    /**
     * The REST payment-methods endpoint (used by the checkout payment step
     * to populate available payment methods, including Stripe) must return
     * a clean, well-formed JSON response for the authenticated customer's
     * active cart, not a fatal-error response.
     */
    public function testCartPaymentMethodsEndpointRespondsCleanly(): void
    {
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);

        $this->assertSame(
            200,
            $tokenResponse->getStatusCode(),
            'Customer token endpoint must authenticate successfully to proceed with the payment-methods check.'
        );

        $token = trim((string) $tokenResponse->getBody(), " \t\n\r\0\x0B\"");
        $this->assertNotEmpty($token, 'A bearer token must be returned for the authenticated customer.');

        $methodsResponse = $this->client->get('rest/V1/carts/mine/payment-methods', [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ]);

        $status = $methodsResponse->getStatusCode();
        $body = (string) $methodsResponse->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'The carts/mine/payment-methods endpoint must not fatal-error while assembling the payment step methods list.'
        );

        $this->assertStringNotContainsString(
            self::CITED_FATAL_ERROR,
            $body,
            'Payment-methods response must not contain the fatal "saveQuote" error from Venture7\Stripe\Controller\Payment\Index.php cited in OBS-4134.'
        );

        if ($status === 200) {
            $decoded = json_decode($body, true);
            $this->assertIsArray(
                $decoded,
                'A 200 response from carts/mine/payment-methods must be a valid JSON array of payment methods.'
            );
        }
    }
}
