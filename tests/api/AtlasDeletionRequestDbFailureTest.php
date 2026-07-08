<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0217
 * intent_id: TI-0217
 * decision: no_observation
 * cited_obs: none
 *
 * Verifies that when the Portal's backing database/dependent service is
 * unavailable, the Atlas deletion-request ingestion endpoint responds with
 * HTTP 503 and the documented JSON error body
 * ({"success":"false","salesforceCaseId":"500Ek00000TrXtEIAV","message":"Service Unavailable"}).
 *
 * No source for the Atlas ingestion controller (nor a dedicated inbound-log
 * table) was resolvable from the portal snapshot, so this test asserts only
 * the observable HTTP contract described in TI-0217 / REC-0217, and relies
 * on env vars (rather than a guessed internal route) to locate the endpoint
 * and confirm the DB-failure precondition has been simulated by the test
 * environment.
 */
class AtlasDeletionRequestDbFailureTest extends TestCase
{
    private ?Client $client = null;
    private string $baseUrl;
    private string $endpoint;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');

        // The Atlas deletion-request ingestion route was not resolvable from
        // any provided source, so it must be supplied explicitly rather than
        // guessed, to avoid asserting against a fabricated internal.
        $endpoint = $_ENV['ATLAS_DELETION_ENDPOINT'] ?? null;
        if (!$endpoint) {
            $this->markTestSkipped('ATLAS_DELETION_ENDPOINT is not set.');
        }
        $this->endpoint = $endpoint;

        // Precondition per TI-0217: the backing DB/dependent service must
        // already be simulated as unavailable in this environment for this
        // sanity test to be meaningful.
        $dbFailureSimulated = $_ENV['ATLAS_DB_FAILURE_SIMULATED'] ?? null;
        if ($dbFailureSimulated !== 'true') {
            $this->markTestSkipped('ATLAS_DB_FAILURE_SIMULATED is not "true"; DB failure precondition not confirmed for this environment.');
        }

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => CookieJar::fromArray([], (string) parse_url($this->baseUrl, PHP_URL_HOST)),
        ]);
    }

    public function testAtlasDeletionRequestReturns503OnDbFailure(): void
    {
        $salesforceCaseId = '500Ek00000TrXtEIAV';

        $payload = [
            'salesforceCaseId' => $salesforceCaseId,
            'ids' => ['1001', '1002'],
        ];

        $response = $this->client->request('POST', $this->endpoint, [
            'json' => $payload,
            'headers' => ['Content-Type' => 'application/json'],
            'allow_redirects' => false,
        ]);

        $this->assertSame(
            503,
            $response->getStatusCode(),
            'Expected the Atlas ingestion endpoint to return HTTP 503 when the backing DB/service is unavailable.'
        );

        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray($decoded, 'Expected a JSON object in the 503 response body, got: ' . $body);
        $this->assertArrayHasKey('success', $decoded);
        $this->assertArrayHasKey('salesforceCaseId', $decoded);
        $this->assertArrayHasKey('message', $decoded);

        $this->assertSame(
            'false',
            (string) $decoded['success'],
            'Expected the "success" field to be the string "false".'
        );
        $this->assertSame(
            $salesforceCaseId,
            $decoded['salesforceCaseId'],
            'Expected the salesforceCaseId from the request to be echoed back unchanged in the error body.'
        );
        $this->assertSame(
            'Service Unavailable',
            $decoded['message'],
            'Expected the documented "Service Unavailable" error message.'
        );
    }

    protected function tearDown(): void
    {
        $this->client = null;
    }
}
