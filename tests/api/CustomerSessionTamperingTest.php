<?php
/**
 * @rec_id REC-0121
 * @intent_id TI-0121
 * @decision no_observation
 * @cited_obs none
 *
 * Behavior under test:
 * The application detects an invalid or tampered session token and immediately
 * logs the user out or redirects them to the login screen; no protected content
 * or account data is accessible with the corrupted token.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class CustomerSessionTamperingTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $host;

    /** @var CookieJar|null */
    private $loginJar;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }
        if (!$email || !$password) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD are not set.');
        }

        $this->host = parse_url($baseUrl, PHP_URL_HOST);

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'allow_redirects' => false,
        ]);
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup: end the genuine session we created for this test.
        if ($this->loginJar !== null) {
            $this->client->request('GET', 'customer/account/logout/', [
                'cookies' => $this->loginJar,
            ]);
        }
    }

    public function testTamperedSessionCookieForcesLoginRedirectAndBlocksAccountAccess(): void
    {
        // Step 1: establish a fresh, legitimate session and grab a valid form_key.
        $this->loginJar = CookieJar::fromArray([], $this->host);

        $loginPageResponse = $this->client->request('GET', 'customer/account/login/', [
            'cookies' => $this->loginJar,
        ]);
        $this->assertSame(200, $loginPageResponse->getStatusCode(), 'Login page must be reachable to obtain a session and form_key.');

        preg_match(
            '/name="form_key"\s+type="hidden"\s+value="([^"]+)"/',
            (string) $loginPageResponse->getBody(),
            $matches
        );
        $formKey = $matches[1] ?? null;

        if (!$formKey) {
            $this->markTestSkipped('Could not extract form_key from login page; cannot exercise authenticated session flow.');
        }

        // Step 2: authenticate to obtain a genuine, valid session cookie.
        $loginResponse = $this->client->request('POST', 'customer/account/loginPost/', [
            'cookies' => $this->loginJar,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
                ],
            ],
        ]);
        $this->assertContains(
            $loginResponse->getStatusCode(),
            [200, 302],
            'Login attempt with valid credentials should succeed (200 or redirect).'
        );

        $sessionCookie = $this->loginJar->getCookieByName('PHPSESSID');
        if (!$sessionCookie) {
            $this->markTestSkipped('No PHPSESSID cookie was set after login; cannot simulate tampering on this environment.');
        }

        // Sanity check: the genuine authenticated session can reach the protected account dashboard.
        $validAccountResponse = $this->client->request('GET', 'customer/account/', [
            'cookies' => $this->loginJar,
        ]);
        $this->assertSame(
            200,
            $validAccountResponse->getStatusCode(),
            'Precondition failed: a genuine authenticated session must reach the account dashboard before tampering is applied.'
        );

        // Step 3: tamper the session cookie value to simulate a corrupted/invalid token.
        $tamperedValue = 'tampered_' . strrev((string) $sessionCookie->getValue()) . '_corrupt';
        $tamperedJar = CookieJar::fromArray(
            ['PHPSESSID' => $tamperedValue],
            $this->host
        );

        // Step 4: attempt to access a protected account page using only the tampered cookie.
        $tamperedResponse = $this->client->request('GET', 'customer/account/', [
            'cookies' => $tamperedJar,
            'allow_redirects' => false,
        ]);

        $this->assertContains(
            $tamperedResponse->getStatusCode(),
            [302, 401],
            'A tampered/invalid session cookie must not grant access to the protected account dashboard; expected a redirect to login or an unauthorized response, got ' . $tamperedResponse->getStatusCode()
        );

        if ($tamperedResponse->getStatusCode() === 302) {
            $location = strtolower($tamperedResponse->getHeaderLine('Location'));
            $this->assertStringContainsString(
                'login',
                $location,
                'With a corrupted session token, the redirect target must be the login screen, not protected content.'
            );
        }

        // Step 5: confirm no protected account data leaks in the response body itself.
        $body = (string) $tamperedResponse->getBody();
        $this->assertStringNotContainsStringIgnoringCase(
            'Account Information',
            $body,
            'No protected account data should be present in the response body when the session token is corrupted.'
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'My Orders',
            $body,
            'No protected order/account navigation should be present in the response body when the session token is corrupted.'
        );
    }
}
