<?php
/**
 * rec_id: REC-0120
 * intent_id: TI-0120
 * decision: no_observation
 * cited OBS ids: (none matched - OBS-0024, OBS-0025, OBS-0029, OBS-0031, OBS-0042 considered but not directly relevant)
 *
 * Verifies that navigating directly to the customer dashboard URL without an
 * active login session redirects the guest to the login page (or returns an
 * unauthorized error), and that dashboard content is never rendered for a
 * guest/unauthenticated session.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class DashboardUnauthenticatedRedirectTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (empty($baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';

        // Explicitly ensure NO session cookies are sent - simulates a fresh
        // incognito / guest browser with no active login session.
        $emptyJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'cookies' => $emptyJar,
            'http_errors' => false,
            'allow_redirects' => false,
        ]);
    }

    protected function tearDown(): void
    {
        // No cart/state was created by this test; nothing to clean up.
    }

    public function testGuestNavigatingDirectlyToDashboardIsRedirectedToLoginOrDenied(): void
    {
        $response = $this->client->request('GET', '/customer/account/');

        $status = $response->getStatusCode();

        // Acceptable outcomes for an unauthenticated request to the dashboard:
        // - 302 redirect (typically to the login page)
        // - 401 Unauthorized
        $this->assertContains(
            $status,
            [302, 401],
            sprintf(
                'Expected unauthenticated access to /customer/account/ to redirect (302) or be denied (401), got %d.',
                $status
            )
        );

        if ($status === 302) {
            $location = $response->getHeaderLine('Location');

            $this->assertNotEmpty(
                $location,
                'Expected a Location header on the 302 redirect for unauthenticated dashboard access.'
            );

            $this->assertMatchesRegularExpression(
                '#/customer/account/login#i',
                $location,
                sprintf('Expected redirect Location to point to the login page, got "%s".', $location)
            );
        }

        $body = (string) $response->getBody();

        // The dashboard content (rendered only for a logged-in customer) must
        // never be present in the response body for a guest session.
        $this->assertStringNotContainsStringIgnoringCase(
            'My Dashboard',
            $body,
            'Dashboard content must not be rendered for an unauthenticated/guest session.'
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'Account Information',
            $body,
            'Dashboard account information block must not be rendered for an unauthenticated/guest session.'
        );
    }

    public function testGuestFollowingRedirectLandsOnLoginPage(): void
    {
        $response = $this->client->request('GET', '/customer/account/');

        if ($response->getStatusCode() !== 302) {
            $this->markTestSkipped('Dashboard route did not return a 302 redirect; unauthorized-error branch already covered by the primary test.');
        }

        $location = $response->getHeaderLine('Location');
        $this->assertNotEmpty($location, 'Expected a Location header to follow.');

        // Normalize relative redirects against the base URL.
        $followUrl = preg_match('#^https?://#i', $location)
            ? $location
            : $this->baseUrl . '/' . ltrim($location, '/');

        $followResponse = $this->client->request('GET', $followUrl, ['allow_redirects' => false]);

        $this->assertContains(
            $followResponse->getStatusCode(),
            [200, 302],
            'Expected the login page to load (200) or continue redirecting within the login flow.'
        );

        $followBody = (string) $followResponse->getBody();

        if ($followResponse->getStatusCode() === 200) {
            $this->assertMatchesRegularExpression(
                '#(sign in|customer-login|login-form)#i',
                $followBody,
                'Expected the redirect target to render a login form/page for the unauthenticated user.'
            );
        }
    }
}
