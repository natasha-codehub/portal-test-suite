<?php
/**
 * rec_id: REC-0181
 * intent_id: TI-0181
 * decision: behavior_regressed
 * cited_observations: OBS-4134
 *
 * OBS-4134 shows a CRITICAL fatal error thrown from
 * Venture7\Stripe\Controller\Payment\Index::success() (line 79):
 *   "Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()"
 *
 * That method is called on the *success* path of the Stripe payment-finalization
 * controller, i.e. exactly the code path that is supposed to flip an order from
 * 'Pending Payment' to 'Processing'. A fatal undefined-method error there means
 * Magento returns a 500 / fatal-error page instead of completing the transition
 * and redirecting to checkout/onepage/success.
 *
 * This test hits the payment-finalization controller (route inferred from the
 * controller's namespace/class path: Controller/Payment/Index.php -> stripe/payment/index)
 * as a logged-in customer and then loads the customer order-history page, asserting:
 *   1) neither response is an HTTP 500 (fatal error) response,
 *   2) neither response body contains the undefined-method fatal error signature,
 *   3) the order-history page renders (200) rather than a broken/error page,
 * which is the observable, non-fabricated proxy for "order reaches Processing without
 * this fatal error occurring".
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class StripePaymentSuccessNoFatalErrorTest extends TestCase
{
    private const FATAL_SIGNATURE = 'Call to undefined method';
    private const FATAL_METHOD_SIGNATURE = 'saveQuote()';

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
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL and TEST_PRIMARY_USER_PASSWORD must be set.');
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

        $this->loginCustomer($email, $password);
    }

    private function loginCustomer(string $email, string $password): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login/', [
            'allow_redirects' => true,
        ]);

        $this->assertContains(
            $loginPage->getStatusCode(),
            [200, 302],
            'Login page must load before authenticating.'
        );

        $body = (string) $loginPage->getBody();
        $formKey = null;
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        } elseif (preg_match('/name="form_key"[^>]*value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        }

        if ($formKey === null) {
            $this->markTestSkipped('Could not extract form_key from login page; cannot authenticate.');
        }

        $loginResponse = $this->client->request('POST', 'customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login[username]' => $email,
                'login[password]' => $password,
            ],
            'allow_redirects' => false,
        ]);

        $this->assertContains(
            $loginResponse->getStatusCode(),
            [302, 200],
            'Customer login must succeed (redirect) rather than error.'
        );
    }

    /**
     * Hits the Stripe payment-finalization controller
     * (Venture7\Stripe\Controller\Payment\Index, route: stripe/payment/index)
     * as a logged-in customer. Regardless of Stripe payment_intent state, the
     * controller must never produce a fatal 500 / undefined-method error page.
     */
    public function testPaymentFinalizationControllerDoesNotFatalOnUndefinedSaveQuote(): void
    {
        $response = $this->client->request('GET', 'stripe/payment/index/', [
            'allow_redirects' => false,
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'Stripe payment-finalization controller (stripe/payment/index) must not fatal (HTTP 500). '
            . 'Regression: undefined method Venture7\Stripe\Helper\Generic::saveQuote() in Controller/Payment/Index.php:79.'
        );

        $this->assertContains(
            $status,
            [200, 302, 301],
            'Expected a normal page render or redirect (e.g. to checkout/onepage/success), not an error status.'
        );

        $this->assertStringNotContainsString(
            self::FATAL_SIGNATURE,
            $body,
            'Response must not expose the undefined-method fatal error signature.'
        );
        $this->assertStringNotContainsString(
            self::FATAL_METHOD_SIGNATURE,
            $body,
            'Response must not expose the saveQuote() undefined-method fatal error.'
        );
    }

    /**
     * The customer-facing evidence of a correct Pending Payment -> Processing
     * transition is the order-history page rendering cleanly (no fatal trace),
     * per the intent's expected_behavior ("reflected in the customer's order history").
     */
    public function testCustomerOrderHistoryRendersCleanlyAfterPaymentFlow(): void
    {
        $response = $this->client->request('GET', 'sales/order/history/', [
            'allow_redirects' => true,
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'Order history page must not fatal as a side-effect of the broken payment-finalization controller.'
        );
        $this->assertEquals(
            200,
            $status,
            'Order history page should render successfully for the logged-in customer.'
        );
        $this->assertStringNotContainsString(
            self::FATAL_SIGNATURE,
            $body,
            'Order history page must not leak the undefined-method fatal error.'
        );
    }

    protected function tearDown(): void
    {
        // No cart/order state was created by this test (GET-only probes against
        // the payment-finalization controller and order-history page), so there
        // is nothing to clean up.
    }
}
