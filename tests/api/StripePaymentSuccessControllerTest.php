<?php
/**
 * rec_id: REC-0172
 * intent_id: TI-0172
 * decision: behavior_regressed
 * Cited observations: OBS-4134
 *
 * Regression under test: Venture7\Stripe\Controller\Payment\Index::success() calls
 * $this->helper->saveQuote($quote), but StripeIntegration\Payments\Helper\Generic has
 * no saveQuote() method, producing a fatal 'Call to undefined method' error at the
 * exact moment a successfully-charged Stripe test card (4242 4242 4242 4242) should be
 * finalized into a confirmed order. This test drives an authenticated session to the
 * controller's return/success route and asserts the response is clean (not a 500 /
 * not containing the fatal error text), and that order history remains reachable,
 * per the reconciled expected behavior in REC-0172.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class StripePaymentSuccessControllerTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var CookieJar */
    private $cookieJar;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, or TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'allow_redirects' => false,
            'cookies' => $this->cookieJar,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // No persistent cart/order state is created by this test (no product added,
        // no real Stripe charge submitted), so there is nothing to clean up.
    }

    private function extractFormKey(string $html): ?string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        if (preg_match('/form_key"\s*[:=]\s*"([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return null;
    }

    public function testStripePaymentControllerReturnFlowDoesNotThrowUndefinedMethodFatal(): void
    {
        // Step 1: Load login page and capture form_key
        $loginPage = $this->client->request('GET', 'customer/account/login/');
        $this->assertSame(200, $loginPage->getStatusCode(), 'Login page must be reachable.');
        $formKey = $this->extractFormKey((string)$loginPage->getBody());

        // Step 2: Authenticate as the primary test user
        $loginResponse = $this->client->request('POST', 'customer/account/loginPost/', [
            'form_params' => array_filter([
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
                ],
            ]),
        ]);

        $this->assertContains(
            $loginResponse->getStatusCode(),
            [302, 200],
            'Login submission is expected to redirect (302) or render (200), not error out.'
        );

        // Step 3: Hit the Venture7 Stripe payment controller's return/success route,
        // simulating the browser redirect back from a completed Stripe Payment Element
        // confirmation (the exact trigger path for Payment/Index.php success()).
        $paymentReturn = $this->client->request('GET', 'stripe_payments/payment/index', [
            'query' => [
                'redirect_status' => 'succeeded',
                'payment_intent' => 'pi_test_regression_check',
                'payment_intent_client_secret' => 'pi_test_regression_check_secret_placeholder',
            ],
        ]);

        $statusCode = $paymentReturn->getStatusCode();
        $body = (string)$paymentReturn->getBody();

        $this->assertNotEquals(
            500,
            $statusCode,
            'Stripe payment return route must not return HTTP 500 (regression: undefined method saveQuote() fatal).'
        );

        $this->assertStringNotContainsString(
            'Call to undefined method',
            $body,
            'Response body must not contain the undefined-method fatal error text (OBS-4134 regression).'
        );

        $this->assertStringNotContainsString(
            'saveQuote',
            $body,
            'Response body must not leak the missing saveQuote() method name from an unhandled fatal.'
        );

        $this->assertContains(
            $statusCode,
            [200, 302],
            'Stripe payment return route should render successfully or redirect cleanly (e.g. to checkout success), not error.'
        );

        // Step 4: Order history should remain reachable for the authenticated customer,
        // consistent with the expectation that a successfully charged order appears
        // in order history with a paid payment status.
        $orderHistory = $this->client->request('GET', 'sales/order/history/');
        $this->assertSame(
            200,
            $orderHistory->getStatusCode(),
            'Order history page must remain reachable after the Stripe payment return flow.'
        );

        $historyBody = (string)$orderHistory->getBody();
        $this->assertStringNotContainsString(
            'Call to undefined method',
            $historyBody,
            'Order history page must not surface the Stripe controller fatal error.'
        );
    }
}
