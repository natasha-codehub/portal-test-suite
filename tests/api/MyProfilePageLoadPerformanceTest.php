<?php

declare(strict_types=1);

namespace Sentinel\Tests\Api;

/**
 * rec_id: REC-0297
 * intent_id: TI-0297
 * decision: no_observation
 * Cited OBS ids: none (no matched_observations)
 *
 * The reconciled behavior states the My Profile page must fully load within 1.5
 * seconds. No CRITICAL/ERROR log observation ties to this behavior, so this test
 * asserts the observable outcome directly: an authenticated request to the
 * customer account ("My Profile") page returns HTTP 200 and completes within the
 * 1.5s baseline threshold from the test intent's test_data_hints.
 */
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

final class MyProfilePageLoadPerformanceTest extends TestCase
{
    private const LOAD_TIME_THRESHOLD_SECONDS = 1.5;

    private ?Client $client = null;
    private string $baseUrl = '';

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, or TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // No cart/state mutation performed; nothing to clean up.
        $this->client = null;
    }

    public function testMyProfilePageLoadsWithinOneAndHalfSeconds(): void
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $jar = CookieJar::fromArray([], $host);

        // Step 1: GET the login page to extract the form_key required for loginPost.
        $loginPageResponse = $this->client->request('GET', '/customer/account/login/', [
            'cookies' => $jar,
            'allow_redirects' => true,
        ]);

        $this->assertSame(
            200,
            $loginPageResponse->getStatusCode(),
            'Expected the customer login page to return HTTP 200 as a precondition for authentication.'
        );

        $loginPageBody = (string) $loginPageResponse->getBody();
        $formKey = $this->extractFormKey($loginPageBody);

        $this->assertNotNull(
            $formKey,
            'Could not locate form_key on the customer login page; cannot authenticate to test My Profile load time.'
        );

        // Step 2: authenticate.
        $loginPostResponse = $this->client->request('POST', '/customer/account/loginPost/', [
            'cookies' => $jar,
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
                ],
            ],
        ]);

        $this->assertContains(
            $loginPostResponse->getStatusCode(),
            [302, 200],
            'Expected loginPost to redirect (302) or render (200) on successful authentication.'
        );

        // Step 3: measure the My Profile (customer/account) page load time.
        $start = microtime(true);
        $profileResponse = $this->client->request('GET', '/customer/account/', [
            'cookies' => $jar,
            'allow_redirects' => true,
        ]);
        $elapsedSeconds = microtime(true) - $start;

        $this->assertSame(
            200,
            $profileResponse->getStatusCode(),
            'Expected the My Profile (customer/account) page to return HTTP 200 for an authenticated onboarded customer.'
        );

        $this->assertLessThanOrEqual(
            self::LOAD_TIME_THRESHOLD_SECONDS,
            $elapsedSeconds,
            sprintf(
                'Expected My Profile page to load within %.1f seconds, but it took %.3f seconds.',
                self::LOAD_TIME_THRESHOLD_SECONDS,
                $elapsedSeconds
            )
        );
    }

    private function extractFormKey(string $html): ?string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $matches)) {
            return $matches[1];
        }

        if (preg_match('/name="form_key"\s+value="([^"]+)"/', $html, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
