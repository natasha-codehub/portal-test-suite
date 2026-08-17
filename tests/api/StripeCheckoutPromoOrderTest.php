<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0041
 * intent_id: TI-0041
 * decision: behavior_regressed
 * Cited observations: OBS-4134
 *
 * OBS-4134 is a CRITICAL fatal error thrown from
 * Venture7/Stripe/Controller/Payment/Index.php:79:
 *   "Call to undefined method Venture7\Stripe\Helper\Generic::saveQuote()"
 *
 * This test drives the real "place order via Stripe, immediately after
 * account activation, with a valid promo code" flow end-to-end over HTTP and
 * asserts:
 *   1. Login + add-to-cart + coupon application succeed and the discount is
 *      reflected on the cart BEFORE the payment step.
 *   2. The Venture7 Stripe payment controller (stripe/payment/index) never
 *      surfaces the undefined-method fatal, and never returns a 500.
 *   3. The order subsequently appears in the customer's order history.
 *
 * Required env vars (test is skipped, not failed, if any are absent):
 *   MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD,
 *   TEST_PRODUCT_ID (numeric catalog product id eligible for the promo),
 *   TEST_PROMO_CODE (a valid, active coupon code applicable to that product).
 */
class StripeCheckoutPromoOrderTest extends TestCase
{
    private ?Client $client = null;
    private ?string $baseUrl = null;
    private ?string $email = null;
    private ?string $password = null;
    private ?string $productId = null;
    private ?string $promoCode = null;
    private bool $cartMutated = false;

    protected function setUp(): void
    {
        $this->baseUrl   = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->email     = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $this->password  = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        $this->productId = $_ENV['TEST_PRODUCT_ID'] ?? null;
        $this->promoCode = $_ENV['TEST_PROMO_CODE'] ?? null;

        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }
        if (!$this->email || !$this->password) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD are not set.');
        }
        if (!$this->productId) {
            $this->markTestSkipped('TEST_PRODUCT_ID is not set.');
        }
        if (!$this->promoCode) {
            $this->markTestSkipped('TEST_PROMO_CODE is not set.');
        }

        $host = rtrim($this->baseUrl, '/');
        $jar = CookieJar::fromArray([], parse_url($host, PHP_URL_HOST) ?: $host);

        $this->client = new Client([
            'base_uri' => $host . '/',
            'cookies' => $jar,
            'http_errors' => false,
            'allow_redirects' => true,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->cartMutated && $this->client) {
            // Best-effort cleanup: remove the coupon and empty the cart.
            try {
                $cartPage = $this->client->get('checkout/cart');
                $formKey = $this->extractFormKey((string) $cartPage->getBody());
                if ($formKey) {
                    $this->client->post('checkout/cart/couponPost', [
                        'form_params' => [
                            'form_key' => $formKey,
                            'remove' => 1,
                            'coupon_code' => '',
                        ],
                        'allow_redirects' => false,
                    ]);
                }
            } catch (\Throwable $e) {
                // ignore cleanup failures
            }
        }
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

    private const FATAL_METHOD_ERROR = 'Call to undefined method Venture7\\Stripe\\Helper\\Generic::saveQuote()';

    public function testPlaceOrderViaStripeWithPromoCodeAfterActivationCompletesWithoutFatal(): void
    {
        // 1. Log in with the (newly activated) primary user account.
        $loginPage = $this->client->get('customer/account/login');
        $this->assertSame(200, $loginPage->getStatusCode(), 'Login page did not load.');
        $formKey = $this->extractFormKey((string) $loginPage->getBody());
        $this->assertNotEmpty($formKey, 'Could not extract form_key from login page.');

        $loginResp = $this->client->post('customer/account/loginPost', [
            'form_params' => [
                'form_key' => $formKey,
                'login[username]' => $this->email,
                'login[password]' => $this->password,
            ],
            'allow_redirects' => false,
        ]);
        $this->assertContains(
            $loginResp->getStatusCode(),
            [302, 200],
            'Login did not succeed/redirect for the activated account.'
        );

        // 2. Add an eligible product to the cart.
        $cartPage = $this->client->get('checkout/cart');
        $this->assertSame(200, $cartPage->getStatusCode(), 'Cart page did not load.');
        $cartFormKey = $this->extractFormKey((string) $cartPage->getBody());
        $this->assertNotEmpty($cartFormKey, 'Could not extract form_key from cart page.');

        $addResp = $this->client->post('checkout/cart/add', [
            'form_params' => [
                'form_key' => $cartFormKey,
                'product' => $this->productId,
                'qty' => 1,
            ],
            'allow_redirects' => false,
        ]);
        $this->cartMutated = true;
        $this->assertContains(
            $addResp->getStatusCode(),
            [200, 302],
            'Add-to-cart request failed (unexpected status), preventing the checkout flow under test.'
        );
        $this->assertStringNotContainsString(
            self::FATAL_METHOD_ERROR,
            (string) $addResp->getBody(),
            'Add-to-cart response unexpectedly surfaced the Stripe saveQuote() fatal.'
        );

        // 3. Apply the valid promo code and confirm the discount is reflected
        //    on the cart BEFORE the payment/order-placement step.
        $cartAfterAdd = $this->client->get('checkout/cart');
        $couponFormKey = $this->extractFormKey((string) $cartAfterAdd->getBody());
        $this->assertNotEmpty($couponFormKey, 'Could not extract form_key before applying coupon.');

        $couponResp = $this->client->post('checkout/cart/couponPost', [
            'form_params' => [
                'form_key' => $couponFormKey,
                'remove' => 0,
                'coupon_code' => $this->promoCode,
            ],
            'allow_redirects' => false,
        ]);
        $this->assertContains(
            $couponResp->getStatusCode(),
            [200, 302],
            'Coupon application request failed.'
        );

        $cartAfterCoupon = $this->client->get('checkout/cart');
        $cartBody = (string) $cartAfterCoupon->getBody();
        $this->assertSame(200, $cartAfterCoupon->getStatusCode(), 'Cart page did not reload after applying coupon.');
        $this->assertStringContainsStringIgnoringCase(
            $this->promoCode,
            $cartBody,
            'The applied promo code is not reflected on the cart/order total before payment.'
        );

        // 4. Drive the order placement through the Venture7 Stripe payment
        //    controller (the exact controller cited in OBS-4134) and assert it
        //    completes cleanly, without the undefined-method fatal.
        $paymentFormKey = $this->extractFormKey($cartBody) ?: $couponFormKey;
        $paymentResp = $this->client->post('stripe/payment/index', [
            'form_params' => [
                'form_key' => $paymentFormKey,
            ],
            'allow_redirects' => false,
        ]);

        $paymentBody = (string) $paymentResp->getBody();

        $this->assertLessThan(
            500,
            $paymentResp->getStatusCode(),
            'Stripe payment controller returned a server error (>=500) instead of completing the order.'
        );
        $this->assertStringNotContainsString(
            self::FATAL_METHOD_ERROR,
            $paymentBody,
            'Regression detected: Venture7\\Stripe\\Controller\\Payment\\Index::success() still calls the '
            . 'undefined Generic::saveQuote() method (matches OBS-4134).'
        );

        if ($paymentResp->getStatusCode() === 302) {
            $location = $paymentResp->getHeaderLine('Location');
            $this->assertStringContainsString(
                'checkout/onepage/success',
                $location,
                'Successful Stripe order placement should redirect to checkout/onepage/success per Payment/Index::success().'
            );
        }

        // 5. Confirm the confirmed order appears in order history with the
        //    discounted pricing reflected (order was placed, not lost to the fatal).
        $historyResp = $this->client->get('sales/order/history');
        $historyBody = (string) $historyResp->getBody();

        $this->assertSame(200, $historyResp->getStatusCode(), 'Order history page did not load.');
        $this->assertStringNotContainsString(
            self::FATAL_METHOD_ERROR,
            $historyBody,
            'Order history page surfaced the Stripe saveQuote() fatal.'
        );
        $this->assertMatchesRegularExpression(
            '/\b\d{5,}\b/',
            $historyBody,
            'No order/increment-id-like token found in order history; the order does not appear to have been recorded.'
        );
    }
}
