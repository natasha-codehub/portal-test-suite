<?php
/**
 * rec_id: REC-0213
 * intent_id: TI-0213
 * decision: no_observation
 * cited OBS ids: none (no_observation - no matching production log evidence found for this ingestion validation path)
 *
 * Sanity test: Portal ingestion API (Atlas -> Portal location deletion request) must reject
 * a payload missing the mandatory bevPortalParentId field with HTTP 400 and a specific JSON body.
 *
 * NOTE: No direct controller source was resolvable for the Atlas deletion-ingestion endpoint in
 * the provided codebase excerpts (Venture7\LocationAccount and Venture7\LocationMessage modules
 * shown do not implement this route), so this test asserts the observable HTTP contract
 * documented in the reconciled behavior / test intent rather than fabricated internals.
 * The endpoint path is configurable via TEST_ATLAS_LOCATION_DELETE_ENDPOINT to avoid hardcoding
 * an unverified route; it defaults to the conventional REST path for this integration.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class AtlasLocationDeletionMissingParentIdTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $endpoint;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        // Allow override for the exact ingestion route; fall back to the documented
        // conventional REST path if not explicitly provided by the environment.
        $path = $_ENV['TEST_ATLAS_LOCATION_DELETE_ENDPOINT'] ?? '/rest/V1/atlas/location/delete';

        $this->endpoint = rtrim($baseUrl, '/') . $path;

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/'),
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    public function testMissingBevPortalParentIdReturns400WithValidationMessage(): void
    {
        // Payload intentionally omits bevPortalParentId entirely per test_data_hints.
        $payload = [
            'bevPortalLocationId' => 198,
            'bevPortalUserId' => 125,
            'salesforceCaseId' => '500Ek00000TrXtEIAV',
        ];

        $response = $this->client->request('POST', $this->endpoint, [
            'json' => $payload,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);

        $this->assertSame(
            400,
            $response->getStatusCode(),
            'Expected HTTP 400 Bad Request when bevPortalParentId is missing from the deletion payload.'
        );

        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray(
            $decoded,
            'Response body must be valid JSON. Raw body: ' . $body
        );

        $this->assertArrayHasKey('success', $decoded);
        $this->assertArrayHasKey('salesforceCaseId', $decoded);
        $this->assertArrayHasKey('message', $decoded);

        $this->assertSame('false', (string) $decoded['success'], 'success flag must be the string "false".');
        $this->assertSame(
            '500Ek00000TrXtEIAV',
            $decoded['salesforceCaseId'],
            'Original salesforceCaseId must be echoed back unchanged.'
        );
        $this->assertSame(
            'Missing mandatory field bevPortalParentId',
            $decoded['message'],
            'Validation message must identify the missing mandatory field.'
        );
    }

    protected function tearDown(): void
    {
        // No cart/order/session state is created by this validation-only request; nothing to clean up.
    }
}
