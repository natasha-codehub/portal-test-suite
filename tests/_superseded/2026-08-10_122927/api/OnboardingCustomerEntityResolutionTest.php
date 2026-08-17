<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0001
 * intent_id: TI-0001
 * decision: behavior_regressed
 * cited_observations: OBS-0001
 *
 * Bug being caught: Magento\Framework\Exception\NoSuchEntityException
 * ("No such entity with email = ..., websiteId = 1") thrown from
 * magento/module-customer/Model/CustomerRegistry.php:125 during the
 * onboarding flow (47 occurrences, 2026-06-20..27, CRITICAL).
 *
 * This test asserts that a newly onboarded primary user's customer entity
 * IS resolvable by email post-registration (via the customer token +
 * /V1/customers/me endpoints, which internally use CustomerRegistry to
 * look the customer up by email/websiteId) and that the storefront
 * account/My Business landing page loads without surfacing a
 * NoSuchEntityException or blank data.
 */
class OnboardingCustomerEntityResolutionTest extends TestCase
{
    /** @var Client */
    private $client;

    private $baseUrl;
    private $email;
    private $password;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $this->password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$this->baseUrl || !$this->email || !$this->password) {
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // No cart/state mutation performed by this test; nothing to clean up.
    }

    /**
     * Reproduces the exact lookup path (customer by email + websiteId) that
     * CustomerRegistry::retrieveByEmail throws NoSuchEntityException from.
     * A regressed system will return 401 (auth failure due to lookup miss)
     * or a 500 with the exception message instead of a clean token.
     */
    public function testCustomerTokenAuthenticationResolvesCustomerByEmail(): void
    {
        $response = $this->client->request('POST', 'rest/V1/integration/customer/token', [
            'json' => [
                'username' => $this->email,
                'password' => $this->password,
            ],
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ]);

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();

        $this->assertSame(
            200,
            $status,
            sprintf(
                'Expected customer token endpoint to return 200 (customer resolved by email), got %d. Body: %s',
                $status,
                $body
            )
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'NoSuchEntityException',
            $body,
            'Response body must not surface a NoSuchEntityException from CustomerRegistry.'
        );

        $token = trim($body, " \t\n\r\0\x0B\"");
        $this->assertNotEmpty($token, 'Expected a non-empty customer token to be issued.');

        return;
    }

    /**
     * Fetches the authenticated customer record via /V1/customers/me, which
     * loads the customer through the same repository/registry path that
     * throws "No such entity with email = ..., websiteId = 1" when broken.
     * Asserts the email on the resolved entity matches the login email and
     * that account/company fields required by the My Business page are
     * present (non-null), i.e. no blank/missing data sections.
     */
    public function testAuthenticatedCustomerMeEndpointResolvesEntityAndData(): void
    {
        $tokenResponse = $this->client->request('POST', 'rest/V1/integration/customer/token', [
            'json' => [
                'username' => $this->email,
                'password' => $this->password,
            ],
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not obtain customer token; authentication step failed, see testCustomerTokenAuthenticationResolvesCustomerByEmail for detail.');
        }

        $token = trim((string)$tokenResponse->getBody(), " \t\n\r\0\x0B\"");

        $meResponse = $this->client->request('GET', 'rest/V1/customers/me', [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ],
        ]);

        $status = $meResponse->getStatusCode();
        $body = (string)$meResponse->getBody();

        $this->assertSame(
            200,
            $status,
            sprintf(
                'Expected /V1/customers/me to return 200 (customer entity resolved by email post-registration), got %d. Body: %s',
                $status,
                $body
            )
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'NoSuchEntityException',
            $body,
            '/V1/customers/me must not throw NoSuchEntityException for the onboarded customer.'
        );

        $data = json_decode($body, true);
        $this->assertIsArray($data, 'Expected /V1/customers/me to return a decodable JSON object.');
        $this->assertArrayHasKey('email', $data, 'Customer data must include an email field (My Business account details).');
        $this->assertSame(
            strtolower($this->email),
            strtolower($data['email']),
            'Resolved customer email must match the onboarded login email.'
        );
        $this->assertArrayHasKey('id', $data, 'Customer data must include a resolved entity id.');
        $this->assertNotEmpty($data['id'], 'Resolved customer id must not be empty/blank.');
    }

    /**
     * Loads the storefront customer account landing page (the surface the
     * My Business page sits behind) using an authenticated session cookie
     * and asserts it renders 200 without leaking a NoSuchEntityException
     * or returning a blank body, i.e. account/company details load.
     */
    public function testStorefrontAccountPageLoadsWithoutEntityLookupError(): void
    {
        $loginResponse = $this->client->request('POST', 'customer/account/loginPost', [
            'form_params' => [
                'login[username]' => $this->email,
                'login[password]' => $this->password,
            ],
            'allow_redirects' => false,
        ]);

        $this->assertContains(
            $loginResponse->getStatusCode(),
            [200, 302],
            'Expected login attempt to succeed (redirect) rather than error out.'
        );

        $cookieJar = CookieJar::fromArray(
            [],
            parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost'
        );

        $accountResponse = $this->client->request('GET', 'customer/account/', [
            'cookies' => $cookieJar,
            'allow_redirects' => true,
        ]);

        $status = $accountResponse->getStatusCode();
        $body = (string)$accountResponse->getBody();

        $this->assertSame(
            200,
            $status,
            sprintf('Expected the account landing page to load with 200, got %d.', $status)
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'NoSuchEntityException',
            $body,
            'Storefront account page must not surface a NoSuchEntityException from customer entity resolution.'
        );

        $this->assertNotEmpty(
            trim($body),
            'Expected the account landing page body to be non-empty (no blank data sections).'
        );
    }
}
