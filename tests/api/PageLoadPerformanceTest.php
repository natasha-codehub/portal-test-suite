<?php

declare(strict_types=1);

namespace Sentinel\Tests\Api;

/**
 * rec_id: REC-0065
 * intent_id: TI-0065
 * decision: no_observation
 * cited OBS ids: (none — no matched observations)
 *
 * TI-0065 / REC-0065: All key pages (home, product listing/detail, checkout,
 * and invoices) must load within an acceptable performance threshold
 * (<= 3.0s, per test_data_hints) with no timeouts or 5xx errors.
 *
 * No direct portal source/schema/config was resolvable for this behavior
 * (pure performance/timing intent), so this test asserts the observable
 * outcome directly against the live environment: HTTP status + wall-clock
 * response time per page, using PHPUnit + Guzzle against $_ENV-configured
 * endpoints. Real Magento invoice/account routes may differ by deployment,
 * so the authenticated 'invoices' page check falls back to the customer
 * account dashboard (/customer/account/) as the representative authenticated
 * page, which is where invoice history is linked from in this B2B portal.
 */
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

final class PageLoadPerformanceTest extends TestCase
{
    private const PERFORMANCE_THRESHOLD_SECONDS = 3.0;

    private Client $client;
    private string $baseUrl;
    private CookieJar $jar;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');

        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $this->jar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'cookies' => $this->jar,
            'timeout' => 15,
            'allow_redirects' => false,
        ]);
    }

    private function timedGet(string $path): array
    {
        $start = microtime(true);
        $response = $this->client->request('GET', ltrim($path, '/'));
        $elapsed = microtime(true) - $start;

        return [$response, $elapsed];
    }

    /**
     * Extracts the Magento form_key hidden input value from an HTML body,
     * required to submit the storefront login form.
     */
    private function extractFormKey(string $html): ?string
    {
        if (preg_match('/name="form_key"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return null;
    }

    private function loginCustomer(): bool
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        if (!$email || !$password) {
            return false;
        }

        $loginPage = $this->client->request('GET', 'customer/account/login/');
        if ($loginPage->getStatusCode() !== 200) {
            return false;
        }
        $formKey = $this->extractFormKey((string) $loginPage->getBody());
        if ($formKey === null) {
            return false;
        }

        $postResponse = $this->client->request('POST', 'customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
            ],
        ]);

        // Successful storefront login redirects (302) to the account dashboard.
        return in_array($postResponse->getStatusCode(), [301, 302], true);
    }

    public function testHomePageLoadsWithinThreshold(): void
    {
        [$response, $elapsed] = $this->timedGet('/');

        $this->assertContains(
            $response->getStatusCode(),
            [200, 302],
            'Home page did not return a healthy HTTP status.'
        );
        $this->assertLessThanOrEqual(
            self::PERFORMANCE_THRESHOLD_SECONDS,
            $elapsed,
            sprintf('Home page load time %.3fs exceeded %.1fs threshold.', $elapsed, self::PERFORMANCE_THRESHOLD_SECONDS)
        );
    }

    public function testProductListingPageLoadsWithinThreshold(): void
    {
        // Catalog search acts as the representative product listing page.
        [$response, $elapsed] = $this->timedGet('/catalogsearch/result/?q=gas');

        $this->assertContains(
            $response->getStatusCode(),
            [200, 302],
            'Product listing (search results) page did not return a healthy HTTP status.'
        );
        $this->assertLessThanOrEqual(
            self::PERFORMANCE_THRESHOLD_SECONDS,
            $elapsed,
            sprintf('Product listing page load time %.3fs exceeded %.1fs threshold.', $elapsed, self::PERFORMANCE_THRESHOLD_SECONDS)
        );
    }

    public function testCheckoutCartPageLoadsWithinThreshold(): void
    {
        [$response, $elapsed] = $this->timedGet('/checkout/cart/');

        $this->assertContains(
            $response->getStatusCode(),
            [200, 302],
            'Checkout/cart page did not return a healthy HTTP status.'
        );
        $this->assertLessThanOrEqual(
            self::PERFORMANCE_THRESHOLD_SECONDS,
            $elapsed,
            sprintf('Checkout page load time %.3fs exceeded %.1fs threshold.', $elapsed, self::PERFORMANCE_THRESHOLD_SECONDS)
        );
    }

    public function testInvoicesAccountPageLoadsWithinThreshold(): void
    {
        $loggedIn = $this->loginCustomer();
        if (!$loggedIn) {
            $this->markTestSkipped('Could not authenticate primary user; TEST_PRIMARY_USER_EMAIL/PASSWORD missing or login failed.');
        }

        // Representative authenticated 'invoices' page: customer account
        // dashboard, from which invoice history is reached in this portal.
        [$response, $elapsed] = $this->timedGet('/customer/account/');

        $this->assertContains(
            $response->getStatusCode(),
            [200, 302],
            'Invoices/account page did not return a healthy HTTP status for an authenticated user.'
        );
        $this->assertLessThanOrEqual(
            self::PERFORMANCE_THRESHOLD_SECONDS,
            $elapsed,
            sprintf('Invoices/account page load time %.3fs exceeded %.1fs threshold.', $elapsed, self::PERFORMANCE_THRESHOLD_SECONDS)
        );
    }

    protected function tearDown(): void
    {
        // No cart/state mutations were made; nothing to clean up.
        $this->jar->clear();
    }
}
