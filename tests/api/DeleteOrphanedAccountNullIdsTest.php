<?php
/**
 * rec_id: REC-0221
 * intent_id: TI-0221
 * decision: no_observation
 * cited_observations: none (OBS-0004, OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 considered but not directly matching per reconciliation)
 *
 * Verifies: POST to the delete-orphaned-account endpoint with both
 * Bev_Portal_Location_ID__c and Bev_Portal_Parent_ID__c set to null
 * must return an error response (e.g. "Invalid request: No Location/Parent ID provided")
 * and must NOT behave as a successful deletion (no 200 success / no 500 crash).
 *
 * Since no production observation directly exercises this exact null/null code path,
 * this test asserts only the observable HTTP contract (status code + error message shape)
 * rather than any unverified internal implementation detail.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountNullIdsTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (empty($baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // No portal state is mutated by this test: the request under test is expected
        // to be rejected before any Location/Parent/User record is touched, so there is
        // nothing to clean up. Intentionally left as a no-op placeholder for symmetry.
    }

    /**
     * Sends the malformed deletion request and asserts the API rejects it cleanly
     * instead of performing a deletion or crashing with a server error.
     */
    public function testDeleteOrphanedAccountWithBothIdsNullReturnsInvalidRequestError(): void
    {
        $payload = [
            'Bev_Portal_Location_ID__c' => null,
            'Bev_Portal_Parent_ID__c' => null,
        ];

        $response = $this->client->request('POST', '/rest/V1/delete-orphaned-account', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'json' => $payload,
        ]);

        $statusCode = $response->getStatusCode();
        $rawBody = (string) $response->getBody();

        // Must not silently succeed as if a deletion occurred.
        $this->assertNotSame(
            200,
            $statusCode,
            'Expected the API to reject a delete request with both Location and Parent IDs null, '
            . 'but it returned HTTP 200 (possible unintended deletion). Body: ' . $rawBody
        );

        // Must not be an unhandled server crash (e.g. undefined-key / null pointer in the
        // deletion subsystem, as previously seen for the related mismatched-ID validation path).
        $this->assertLessThan(
            500,
            $statusCode,
            'Expected a clean client-error response for a malformed delete-orphaned-account request, '
            . 'but got a server error (HTTP ' . $statusCode . '). Body: ' . $rawBody
        );

        // Must be a recognizable client error status.
        $this->assertContains(
            $statusCode,
            [400, 401, 403, 422],
            'Expected an HTTP client-error status (400/401/403/422) for the null/null delete request, '
            . 'got HTTP ' . $statusCode . '. Body: ' . $rawBody
        );

        // The response body/message should indicate the request was invalid due to a
        // missing Location/Parent identifier, consistent with the reconciled expected
        // behavior: "Invalid request: No Location/Parent ID provided".
        $decoded = json_decode($rawBody, true);
        $message = '';

        if (is_array($decoded)) {
            if (isset($decoded['message'])) {
                $message = (string) $decoded['message'];
            } elseif (isset($decoded[0])) {
                $message = json_encode($decoded);
            }
        }

        if ($message === '') {
            $message = $rawBody;
        }

        $lowerMessage = strtolower($message);

        $mentionsInvalid = strpos($lowerMessage, 'invalid') !== false
            || strpos($lowerMessage, 'error') !== false
            || strpos($lowerMessage, 'required') !== false;

        $mentionsIdentifier = strpos($lowerMessage, 'location') !== false
            || strpos($lowerMessage, 'parent') !== false
            || strpos($lowerMessage, 'id') !== false;

        $this->assertTrue(
            $mentionsInvalid && $mentionsIdentifier,
            'Expected the error message to reference an invalid request due to a missing '
            . 'Location/Parent ID, but got: ' . $message
        );
    }
}
