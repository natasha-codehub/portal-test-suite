<?php
/**
 * rec_id: REC-0214
 * intent_id: TI-0214
 * decision: no_observation
 * cited OBS: none (OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 reviewed but confirmed unrelated - Salesforce Case priority INFO logs, not Atlas deletion-request ingestion)
 *
 * This test targets the Atlas-to-Portal deletion-request ingestion endpoint referenced in
 * TI-0214 ("Portal to ingest deletion request from Atlas"). No direct controller/route source
 * was resolvable for this specific endpoint (the only Salesforce-area source available,
 * Venture7_ContactPortalSalesforce, backs an unrelated BP->SF contact sync log grid), so this
 * test asserts only the observable HTTP contract described in the reconciled behavior: sending
 * a deletion-request payload without salesforceCaseId yields HTTP 200 and a response body that
 * omits the salesforceCaseId field, confirming the field is optional and does not break ingestion.
 *
 * The concrete ingestion endpoint path/method is environment-supplied (ATLAS_DELETION_REQUEST_PATH)
 * since it was not present in the provided source set; the test is skipped if that (or base URL)
 * env var is not configured, per the "assert observable outcome, don't fabricate internals" rule.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class AtlasDeletionRequestSalesforceCaseIdOptionalTest extends TestCase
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
        $endpointPath = $_ENV['ATLAS_DELETION_REQUEST_PATH'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL env var not set.');
        }

        if (!$endpointPath) {
            $this->markTestSkipped('ATLAS_DELETION_REQUEST_PATH env var not set; Atlas deletion-request ingestion route was not resolvable from provided source.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->endpointPath = '/' . ltrim($endpointPath, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    public function testDeletionRequestWithoutSalesforceCaseIdReturns200AndOmitsField(): void
    {
        $payload = [
            'bevPortalLocationId' => 198,
            'bevPortalParentId' => 298,
            'bevPortalUserId' => 125,
            // salesforceCaseId intentionally omitted (field absent, not null)
        ];

        $response = $this->client->request('POST', $this->endpointPath, [
            'json' => $payload,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
        ]);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Atlas deletion-request ingestion endpoint must return HTTP 200 when salesforceCaseId is omitted from the payload.'
        );

        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);

        $this->assertIsArray(
            $decoded,
            'Expected the ingestion endpoint response body to be valid JSON.'
        );

        $this->assertArrayNotHasKey(
            'salesforceCaseId',
            $decoded,
            'Response body must not include a salesforceCaseId field when it was omitted from the request, confirming the field is genuinely optional.'
        );
    }

    protected function tearDown(): void
    {
        // No portal state (cart/session) is mutated by this ingestion call; nothing to clean up.
    }
}
