<?php

namespace Sentinel\Tests\Api;

/**
 * REC-0024 / TI-0024
 * decision: agree
 * Cited observations:
 *   - OBS-0024 (login-area ERROR, 'Magento2 v4.5.7: Invalid login or password.', 2 occurrences)
 *   - OBS-0042 (login-area INFO, 'Login Observer: Resetting is_default_location_fixed flag', 1482 occurrences)
 *
 * Asserts that valid credentials for a portal customer account (the same
 * customer/account/loginPost controller authenticates both Primary and
 * Sub-user roles in this B2B portal) result in a successful authenticated
 * redirect to the account dashboard, and that invalid credentials (wrong
 * password, unknown/unregistered email) are rejected with the
 * "Invalid login or password" error message and do NOT create an
 * authenticated session.
 */

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class CustomerLoginTest extends TestCase
{
    private ?string $baseUrl;
    private ?string $email;
    private ?string $password;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $this->password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$this->baseUrl || !$this->email || !$this->password) {
            $this->markTestSkipped(
                'Required MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD env vars not set.'
            );
        }
    }

    private function newClient(CookieJar $jar): Client
    {
        return new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'cookies' => $jar,
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);
    }

    private function fetchFormKey(Client $client, CookieJar $jar): string
    {
        $response = $client->get('customer/account/login/');
        $this->assertSame(200, $response->getStatusCode(), 'Login page should load with HTTP 200.');

        foreach ($jar->toArray() as $cookie) {
            if (isset($cookie['Name']) && $cookie['Name'] === 'form_key') {
                return $cookie['Value'];
            }
        }

        $body = (string) $response->getBody();
        if (preg_match('/name="form_key"[^>]*value="([^"]+)"/', $body, $m)) {
            return $m[1];
        }

        $this->fail('Unable to obtain form_key from login page.');
    }

    public function testValidPrimaryUserCredentialsAuthenticateAndRedirectToDashboard(): void
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        $jar = CookieJar::fromArray([], $host);
        $client = $this->newClient($jar);
        $formKey = $this->fetchFormKey($client, $jar);

        $response = $client->post('customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $this->email,
                    'password' => $this->password,
                ],
            ],
        ]);

        $this->assertSame(302, $response->getStatusCode(), 'Valid login should respond with a 302 redirect.');
        $location = $response->getHeaderLine('Location');
        $this->assertStringNotContainsString(
            'customer/account/login',
            $location,
            'Successful login must not redirect back to the login page.'
        );

        // Confirm the session is authenticated: hitting the account dashboard directly
        // on the same cookie jar should return 200 rather than bouncing back to login.
        $dashboard = $client->get('customer/account/');
        $this->assertSame(
            200,
            $dashboard->getStatusCode(),
            'Authenticated session should reach the account dashboard (HTTP 200).'
        );
    }

    public function testInvalidPasswordIsRejectedWithErrorAndNoSession(): void
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        $jar = CookieJar::fromArray([], $host);
        $client = $this->newClient($jar);
        $formKey = $this->fetchFormKey($client, $jar);

        $response = $client->post('customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $this->email,
                    'password' => 'definitely-the-wrong-password-123!',
                ],
            ],
        ]);

        $this->assertSame(
            302,
            $response->getStatusCode(),
            'Invalid login should respond with a 302 redirect back to login.'
        );
        $location = $response->getHeaderLine('Location');
        $this->assertStringContainsString(
            'customer/account/login',
            $location,
            'Invalid credentials must redirect back to the login page.'
        );

        // Follow the redirect manually to read the surfaced error message (OBS-0024).
        $loginPage = $client->get('customer/account/login/');
        $this->assertSame(200, $loginPage->getStatusCode());
        $this->assertStringContainsString(
            'Invalid login or password',
            (string) $loginPage->getBody(),
            'Login page must surface the "Invalid login or password" error message.'
        );

        // Confirm no authenticated session was created: the dashboard must bounce back to login.
        $dashboard = $client->get('customer/account/');
        $this->assertSame(
            302,
            $dashboard->getStatusCode(),
            'No session should exist after a failed login attempt.'
        );
        $this->assertStringContainsString(
            'customer/account/login',
            $dashboard->getHeaderLine('Location'),
            'Unauthenticated request to the dashboard must redirect to login.'
        );
    }

    public function testUnknownEmailIsRejectedWithErrorAndNoSession(): void
    {
        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        $jar = CookieJar::fromArray([], $host);
        $client = $this->newClient($jar);
        $formKey = $this->fetchFormKey($client, $jar);

        // Deterministic (non-random) unregistered-looking address derived from the known test email.
        $unknownEmail = 'no-such-account-' . md5($this->email) . '@example-invalid.test';

        $response = $client->post('customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $unknownEmail,
                    'password' => 'AnyPassword123!',
                ],
            ],
        ]);

        $this->assertSame(
            302,
            $response->getStatusCode(),
            'Login with unregistered email should respond with a 302 redirect back to login.'
        );
        $this->assertStringContainsString(
            'customer/account/login',
            $response->getHeaderLine('Location'),
            'Unregistered email must redirect back to the login page.'
        );

        $dashboard = $client->get('customer/account/');
        $this->assertSame(
            302,
            $dashboard->getStatusCode(),
            'No session should exist after login with an unregistered email.'
        );
    }

    protected function tearDown(): void
    {
        // These tests only exercise login/dashboard GET+POST requests against fresh
        // per-test cookie jars; no cart or persistent portal state is mutated.
    }
}
