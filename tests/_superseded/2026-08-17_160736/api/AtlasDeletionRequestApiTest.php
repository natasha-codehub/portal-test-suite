<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0211
 * intent_id: TI-0211
 * decision: no_observation
 * cited OBS ids: (none matched)
 *
 * Verifies the Portal API endpoint that ingests Atlas deletion requests
 * accepts a valid payload for bevPortalLocationId=198, bevPortalParentId=298,
 * bevPortalUserId=125 and returns the exact reconciled success contract:
 * HTTP 200 with { success: 'true', salesforceCaseId: '500Ek00000TrXtEIAV',
 * message: 'Deletion request processed successfully.' }
 *
 * The endpoint path is intentionally read from ATLAS_DELETION_ENDPOINT (env)
 * rather than hardcoded, because the real webapi.xml route for this
 * Venture7\AccountService Atlas-deletion flow was not present in the
 * resolved source set; the test skips rather than fabricating a route.
 */
class AtlasDeletionRequestApiTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var string */
    private $endpointPath;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $endpointPath = $_ENV['ATLAS_DELETION_ENDPOINT'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }
        if (!$endpointPath) {
            $this->markTestSkipped('ATLAS_DELETION_ENDPOINT not set; real Atlas deletion ingestion route was not resolved from source.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->endpointPath = '/' . ltrim($endpointPath, '/');

        $cookieJar = CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST));

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $cookieJar,
            'timeout' => 30,
        ]);
    }

    public function testAtlasDeletionRequestReturnsExpectedSuccessContract(): void
    {
        $payload = [
            'bevPortalLocationId' => '198',
            'bevPortalParentId' => '298',
            'bevPortalUserId' => '125',
        ];

        $response = $this->client->request('POST', $this->endpointPath, [
            'json' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Expected HTTP 200 OK from the Atlas deletion ingestion endpoint for a valid payload.'
        );

        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray(
            $decoded,
            'Expected a JSON object response body from the Atlas deletion ingestion endpoint, got: ' . $body
        );

        $this->assertArrayHasKey('success', $decoded);
        $this->assertArrayHasKey('salesforceCaseId', $decoded);
        $this->assertArrayHasKey('message', $decoded);

        $this->assertSame('true', (string) $decoded['success'], 'success flag must be the string "true".');
        $this->assertSame(
            '500Ek00000TrXtEIAV',
            $decoded['salesforceCaseId'],
            'salesforceCaseId must match the reconciled expected case id.'
        );
        $this->assertSame(
            'Deletion request processed successfully.',
            $decoded['message'],
            'message must match the reconciled expected success message.'
        );
    }

    protected function tearDown(): void
    {
        // No cart/session state was mutated by this endpoint call that requires
        // client-side cleanup; the deletion itself is the intended terminal state.
    }
}
