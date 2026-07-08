<?php
/**
 * rec_id: REC-0218
 * intent_id: TI-0218
 * decision: no_observation
 * cited OBS: none matched (OBS-0004 covers the mismatched-ID rejection path, not this happy path)
 *
 * Asserts the happy-path behavior of the delete-orphaned-account REST endpoint:
 * valid, aligned Location/Parent IDs produce HTTP 200 with success=true, a
 * Salesforce case id, and a message confirming deletion of the specified
 * Location (67675) and Parent (22773) entities.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var string|null */
    private $adminToken;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, or TEST_PRIMARY_USER_PASSWORD is not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
            'cookies' => CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST)),
        ]);

        // Obtain a bearer token to authorize the REST call.
        $tokenResponse = $this->client->request('POST', '/rest/V1/integration/admin/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate against /rest/V1/integration/admin/token; skipping API test.');
        }

        $decoded = json_decode((string) $tokenResponse->getBody(), true);
        $this->adminToken = is_string($decoded) ? $decoded : null;

        if (!$this->adminToken) {
            $this->markTestSkipped('No admin token returned; skipping API test.');
        }
    }

    protected function tearDown(): void
    {
        // The delete-orphaned-account call operates on pre-seeded orphaned
        // fixture records (Location 3 / Parent 128); no cart/session state
        // is mutated by this test that requires cleanup.
    }

    public function testDeleteOrphanedAccountHappyPathReturnsSuccessWithSalesforceCaseId(): void
    {
        $response = $this->client->request('POST', '/rest/V1/delete-orphaned-account', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->adminToken,
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'bevPortalLocationId' => '3',
                'bevPortalParentId' => '128',
                'bevPortalUserId' => '125',
                'salesforceCaseId' => '500Ek00000TrXtEIAV',
            ],
        ]);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Expected HTTP 200 from /rest/V1/delete-orphaned-account for valid, aligned Location/Parent IDs.'
        );

        $body = json_decode((string) $response->getBody(), true);

        $this->assertIsArray($body, 'Expected a JSON object response body.');
        $this->assertArrayHasKey('success', $body);
        $this->assertTrue((bool) $body['success'], 'Expected success=true in the response body.');

        $this->assertArrayHasKey('salesforce_case_id', $body);
        $this->assertIsString($body['salesforce_case_id']);
        $this->assertMatchesRegularExpression(
            '/^500[a-zA-Z0-9]{12,15}$/',
            $body['salesforce_case_id'],
            'Expected salesforce_case_id to match a Salesforce Case ID format (e.g. 500Ek00000UHPK5IAP).'
        );

        $this->assertArrayHasKey('message', $body);
        $this->assertIsString($body['message']);
        $this->assertStringContainsString(
            '67675',
            $body['message'],
            'Expected the response message to confirm deletion of Location Salesforce ID 67675.'
        );
        $this->assertStringContainsString(
            '22773',
            $body['message'],
            'Expected the response message to confirm deletion of Parent Salesforce ID 22773.'
        );
    }
}
