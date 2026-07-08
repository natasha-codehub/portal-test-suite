<?php
/**
 * rec_id: REC-0212
 * intent_id: TI-0212
 * decision: no_observation
 * cited OBS ids: (none - no matched observations for this behavior)
 *
 * Sanity/contract test for the Atlas-to-Portal deletion-request ingestion API.
 * Verifies that omitting the mandatory bevPortalLocationId field in the
 * deletion-request payload results in an HTTP 400 response carrying a JSON
 * body with success:'false', the echoed salesforceCaseId, and the exact
 * mandatory-field validation message.
 *
 * The concrete endpoint path is not present in the resolved portal source for
 * this behavior (no controller/route file was resolvable for the Atlas
 * ingestion endpoint), so the path is configurable via the
 * ATLAS_DELETE_LOCATION_ENDPOINT environment variable with a conventional
 * Magento REST fallback. If MAGENTO_BASE_URL is not configured the test is
 * skipped rather than failing on a connection error.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class AtlasDeletionRequestMissingLocationIdTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $endpoint;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set; cannot reach the portal API.');
        }

        // Endpoint for the Atlas -> Portal deletion-request ingestion API.
        // Overridable via env since no concrete controller/route source was
        // resolvable for this behavior; falls back to the conventional
        // Magento custom REST path for Atlas location deletion ingestion.
        $this->endpoint = $_ENV['ATLAS_DELETE_LOCATION_ENDPOINT'] ?? '/rest/V1/atlas/location/delete';

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/'),
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    public function testMissingBevPortalLocationIdReturns400WithValidationMessage(): void
    {
        $salesforceCaseId = '500Ek00000TrXtEIAV';

        $payload = [
            'bevPortalParentId' => '298',
            'bevPortalUserId' => '125',
            'salesforceCaseId' => $salesforceCaseId,
            // bevPortalLocationId intentionally omitted
        ];

        $response = $this->client->request('POST', $this->endpoint, [
            'json' => $payload,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'allow_redirects' => false,
        ]);

        $this->assertSame(
            400,
            $response->getStatusCode(),
            'Expected HTTP 400 Bad Request when bevPortalLocationId is omitted from the deletion-request payload.'
        );

        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray(
            $decoded,
            'Expected a JSON object response body for the failed deletion-request validation.'
        );

        $this->assertArrayHasKey('success', $decoded);
        $this->assertSame(
            'false',
            (string) $decoded['success'],
            "Expected success field to be the string 'false' in the validation error response."
        );

        $this->assertArrayHasKey('salesforceCaseId', $decoded);
        $this->assertSame(
            $salesforceCaseId,
            $decoded['salesforceCaseId'],
            'Expected the response to echo back the submitted salesforceCaseId.'
        );

        $this->assertArrayHasKey('message', $decoded);
        $this->assertSame(
            'Missing mandatory field bevPortalLocationId',
            $decoded['message'],
            'Expected the exact mandatory-field validation message for the omitted bevPortalLocationId.'
        );
    }

    protected function tearDown(): void
    {
        // No state is created (request is rejected before persistence),
        // so there is nothing to clean up.
    }
}
