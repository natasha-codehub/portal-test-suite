<?php
/**
 * rec_id: REC-0210
 * intent_id: TI-0210
 * decision: no_observation
 * cited OBS ids: none (no matching CRITICAL/ERROR observations in window)
 *
 * Validates that the Portal's delete-orphaned-account ingestion endpoint
 * (invoked by Atlas on behalf of Salesforce) returns an error response
 * -- not a success payload -- when called with a wrong URL or invalid
 * authentication, and never returns a success/deletion confirmation shape.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountInvalidRequestTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (empty($this->baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 15,
            'allow_redirects' => false,
        ]);
    }

    private function buildPayload(): array
    {
        return [
            'bevPortalLocationId' => 3,
            'bevPortalParentId' => 128,
            'bevPortalUserId' => 125,
            'salesforceCaseId' => '500Ek00000TrXtEIAV',
        ];
    }

    /**
     * Scenario 1: correct endpoint path, but invalid/garbage auth token.
     */
    public function testDeleteOrphanedAccountReturnsErrorOnInvalidAuth(): void
    {
        $response = $this->client->request('POST', 'rest/V1/delete-orphaned-account', [
            'headers' => [
                'Authorization' => 'Bearer invalid-token-for-sentinel-test-0000',
                'Content-Type' => 'application/json',
            ],
            'json' => $this->buildPayload(),
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        // Must NOT be a success response.
        $this->assertNotEquals(
            200,
            $status,
            'Invalid-auth deletion request unexpectedly returned HTTP 200 (success) instead of an error.'
        );

        $this->assertContains(
            $status,
            [401, 403],
            'Invalid-auth deletion request should return an authentication error status (401/403), got ' . $status
        );

        // The error payload must carry portal error details (message key), not a success/deletion shape.
        $this->assertIsArray($decoded, 'Error response body should be valid JSON.');
        $this->assertArrayHasKey('message', $decoded, 'Error response is expected to include a "message" key with failure details.');
        $this->assertArrayNotHasKey(
            'deletedLocationId',
            $decoded,
            'Error response must not contain a deletion-confirmation field (deletedLocationId).'
        );
        $this->assertArrayNotHasKey(
            'deletedParentId',
            $decoded,
            'Error response must not contain a deletion-confirmation field (deletedParentId).'
        );
    }

    /**
     * Scenario 2: intentionally wrong/malformed endpoint URL.
     */
    public function testDeleteOrphanedAccountReturnsErrorOnWrongUrl(): void
    {
        $response = $this->client->request('POST', 'rest/V1/delete-orphaned-account-WRONGPATH', [
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'json' => $this->buildPayload(),
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        $this->assertNotEquals(
            200,
            $status,
            'Deletion request to a wrong URL unexpectedly returned HTTP 200 (success).'
        );

        $this->assertContains(
            $status,
            [404, 400, 401, 403],
            'Wrong-URL deletion request should return a not-found/bad-request/auth error status, got ' . $status
        );

        // Body must not resemble a success/deletion payload.
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $this->assertArrayNotHasKey(
                'deletedLocationId',
                $decoded,
                'Error response for wrong URL must not contain a deletion-confirmation field.'
            );
        } else {
            // Non-JSON (e.g. HTML 404 page) is acceptable as long as it is not a success payload.
            $this->assertStringNotContainsStringIgnoringCase(
                'deletedLocationId',
                $body,
                'Raw error body must not reference a successful deletion.'
            );
        }
    }

    protected function tearDown(): void
    {
        // No state is created by these negative-path requests; nothing to clean up.
    }
}
