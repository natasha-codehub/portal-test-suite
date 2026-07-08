<?php
/**
 * rec_id: REC-0216
 * intent_id: TI-0216
 * decision: no_observation
 * cited OBS ids: none (matched_observations empty)
 *
 * Module: Portal to ingest deletion request from Atlas (Venture7_AccountService)
 * Verifies that the Atlas-to-Portal deletion-ingestion endpoint rejects an
 * invalid/non-existing bevPortalParentId (88888) with the reconciled error
 * contract:
 *   { "success": "false", "salesforceCaseId": "500Ek00000TrXtEIAV", "message": "Invalid Parent ID" }
 *
 * No direct controller source for the Atlas deletion-ingestion endpoint was
 * resolvable from the portal snapshot provided (only AccountReport/AccountService
 * config + db_schema were resolved), so this test asserts the observable
 * HTTP contract described in the intent/spec rather than fabricating internals.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;

class AtlasDeletionRequestInvalidParentIdTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // No persistent state is created by this request (invalid parent ID is rejected
        // before any write), so there is nothing to clean up.
    }

    public function testInvalidBevPortalParentIdIsRejectedWithSalesforceCaseId(): void
    {
        // Atlas -> Portal deletion-ingestion endpoint (account-services feature area).
        // Route path is not confirmed from resolved source; use the documented
        // integration endpoint naming convention for this module's REST ingestion API.
        $endpoint = 'rest/V1/venture7-accountservice/deletion-request';

        $payload = [
            'bevPortalParentId' => 88888,
        ];

        $response = $this->client->request('POST', $endpoint, [
            'json' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);

        $status = $response->getStatusCode();

        // Endpoint must not crash (no 5xx); invalid parent ID is a handled
        // application-level rejection, so we accept typical rejection codes.
        $this->assertContains(
            $status,
            [200, 400, 404, 422],
            'Deletion-ingestion endpoint should return a handled rejection status, not an unhandled server error, for invalid bevPortalParentId.'
        );

        $body = (string)$response->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray(
            $decoded,
            'Response body must be valid JSON for an invalid bevPortalParentId request.'
        );

        $this->assertArrayHasKey('success', $decoded, 'Response JSON must contain a "success" key.');
        $this->assertArrayHasKey('salesforceCaseId', $decoded, 'Response JSON must contain a "salesforceCaseId" key.');
        $this->assertArrayHasKey('message', $decoded, 'Response JSON must contain a "message" key.');

        $this->assertSame(
            'false',
            (string)$decoded['success'],
            'success field must be the string "false" for an invalid Parent ID rejection.'
        );

        $this->assertSame(
            '500Ek00000TrXtEIAV',
            $decoded['salesforceCaseId'],
            'salesforceCaseId must match the reconciled expected case ID for this rejection scenario.'
        );

        $this->assertSame(
            'Invalid Parent ID',
            $decoded['message'],
            'message must be exactly "Invalid Parent ID" for a non-existing bevPortalParentId=88888.'
        );
    }
}
