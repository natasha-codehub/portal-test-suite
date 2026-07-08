<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0208
 * intent_id: TI-0208
 * decision: no_observation
 * Cited OBS ids: none (matched_observations empty; reconciliation found no supporting production
 * log cluster for this Atlas-to-Portal deletion ingestion flow — OBS-0830/OBS-1221/OBS-3329/
 * OBS-3340/OBS-3855/OBS-0004 were all ruled out as unrelated).
 *
 * No controller/route source for the Atlas deletion-ingestion endpoint was resolvable from the
 * portal codebase, so this test asserts only the OBSERVABLE contract from the reconciled
 * final_expected_behavior: HTTP status and exact JSON success shape returned by the Portal
 * when Atlas forwards a structured deletion request for Location/Parent/User records.
 */
class AtlasDeletionRequestSuccessTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var string|null */
    private $endpointPath;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        // The Portal endpoint that ingests Atlas deletion requests is not exposed in any
        // resolved source file; its path must be supplied via env so this test never
        // fabricates a Magento internal route.
        $this->endpointPath = $_ENV['ATLAS_DELETION_ENDPOINT'] ?? null;

        if (!$this->endpointPath) {
            $this->markTestSkipped('ATLAS_DELETION_ENDPOINT is not set; cannot resolve the Portal Atlas deletion-ingestion route.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    public function testDeletionRequestReturnsSuccessResponse(): void
    {
        $headers = ['Content-Type' => 'application/json'];

        // Some Atlas-to-Portal integrations are token authenticated; include only if configured.
        if (!empty($_ENV['ATLAS_API_TOKEN'])) {
            $headers['Authorization'] = 'Bearer ' . $_ENV['ATLAS_API_TOKEN'];
        }

        $payload = [
            'bevPortalLocationId' => 198,
            'bevPortalParentId' => 298,
            'bevPortalUserId' => 125,
            'salesforceCaseId' => '500Ek00000TrXtEIAV',
        ];

        $response = $this->client->request('POST', ltrim($this->endpointPath, '/'), [
            'headers' => $headers,
            'json' => $payload,
        ]);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Expected the Portal Atlas deletion-ingestion endpoint to return HTTP 200 for a valid deletion request.'
        );

        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray($decoded, 'Expected the Portal response to be valid JSON.');

        $this->assertArrayHasKey('success', $decoded);
        $this->assertArrayHasKey('salesforceCaseId', $decoded);
        $this->assertArrayHasKey('message', $decoded);

        $this->assertEquals(
            'true',
            (string) $decoded['success'],
            'Expected success flag to indicate the deletion request was processed successfully.'
        );
        $this->assertSame(
            '500Ek00000TrXtEIAV',
            $decoded['salesforceCaseId'],
            'Expected the response to echo back the originating Salesforce Case ID.'
        );
        $this->assertSame(
            'Deletion request processed successfully.',
            $decoded['message'],
            'Expected the exact success message defined by the reconciled behavior.'
        );
    }

    protected function tearDown(): void
    {
        // This test only asserts the response contract of a deletion that the fixture
        // data (Location 198 / Parent 298 / User 125) is expected to already support;
        // no additional state is created by this test to clean up.
    }
}
