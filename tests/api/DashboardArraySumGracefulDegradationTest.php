<?php

namespace Sentinel\Tests\Api;

/**
 * rec_id: REC-0126
 * intent_id: TI-0126
 * decision: behavior_regressed
 * OBS: OBS-0009
 *
 * OBS-0009 recorded a CRITICAL exception:
 *   "Warning: array_sum(): Addition is not supported on type string"
 * thrown from EspriModule/Custommodule/Block/Index/Index.php line 442
 * (getRentalbalancetotel(), which sums the 'qty' field from rental balance
 * rows without guarding against non-numeric values). This block is rendered
 * on the authenticated customer Dashboard page. The reconciled behavior
 * requires the Dashboard to never crash / throw an unhandled exception when
 * backend fields contain text instead of numeric values; it must degrade
 * gracefully (fallback/placeholder) while the rest of the page still renders.
 *
 * This test authenticates as the primary test customer and requests the
 * Dashboard page, asserting:
 *   1) HTTP 200 (not a 500 / fatal error page)
 *   2) the response body does not leak the array_sum() warning/exception
 *      trace that OBS-0009 captured (i.e. no unhandled crash surfaced to
 *      the rendered page).
 */
class DashboardArraySumGracefulDegradationTest extends \PHPUnit\Framework\TestCase
{
    /** @var \GuzzleHttp\Client */
    private $client;

    /** @var \GuzzleHttp\Cookie\CookieJar */
    private $cookieJar;

    private $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: $this->baseUrl;

        $this->cookieJar = \GuzzleHttp\Cookie\CookieJar::fromArray([], $host);

        $this->client = new \GuzzleHttp\Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'cookies' => $this->cookieJar,
            'allow_redirects' => true,
            'timeout' => 30,
        ]);

        $this->login($email, $password);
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

    private function login(string $email, string $password): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login/');
        $this->assertContains(
            $loginPage->getStatusCode(),
            [200, 302],
            'Precondition failed: could not load login page.'
        );

        $formKey = $this->extractFormKey((string) $loginPage->getBody());

        if ($formKey === null) {
            $this->markTestSkipped('Could not extract form_key from login page; cannot authenticate.');
        }

        $response = $this->client->request('POST', 'customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login[username]' => $email,
                'login[password]' => $password,
            ],
            'allow_redirects' => false,
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [302, 200],
            'Login attempt did not respond as expected (expected redirect/200).'
        );
    }

    public function testDashboardDoesNotCrashOnNonNumericRentalBalanceFields(): void
    {
        $response = $this->client->request('GET', 'customer/account/');

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Dashboard page must return HTTP 200 (must not crash / 500) even when backend rental balance fields are non-numeric.'
        );

        $body = (string) $response->getBody();

        $this->assertStringNotContainsStringIgnoringCase(
            'array_sum(): Addition is not supported on type string',
            $body,
            'Dashboard leaked the array_sum() type warning from EspriModule\\Custommodule\\Block\\Index\\Index::getRentalbalancetotel() instead of degrading gracefully.'
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'Fatal error',
            $body,
            'Dashboard rendered a fatal error instead of handling invalid numeric data gracefully.'
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'Custommodule/Block/Index/Index.php',
            $body,
            'Dashboard leaked an internal exception trace referencing Custommodule Block Index.php.'
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'App/ErrorHandler.php',
            $body,
            'Dashboard surfaced an unhandled ErrorHandler exception trace to the rendered page.'
        );
    }

    protected function tearDown(): void
    {
        // No cart/state mutations performed by this read-only Dashboard check;
        // nothing to clean up.
    }
}
