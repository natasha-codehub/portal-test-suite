<?php
/**
 * rec_id: REC-0209
 * intent_id: TI-0209
 * decision: no_observation
 * cited OBS ids: none (no matching observation cluster in window)
 *
 * Sends a deletion request (as relayed by Atlas) containing an invalid
 * bevPortalLocationId to the Portal ingestion endpoint and asserts the
 * structured error response contract defined by REC-0209.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class AtlasLocationDeletionInvalidIdTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $endpoint;

    /** @var string|null */
    private $token;

    protected function setUp(): void
    {
        $this->endpoint = $_ENV['ATLAS_API_ENDPOINT'] ?? null;
        $this->token = $_ENV['ATLAS_API_TOKEN'] ?? null;

        if (empty($this->endpoint)) {
            $this->markTestSkipped('ATLAS_API_ENDPOINT is not set; cannot reach Atlas-to-Portal deletion relay.');
        }

        $this->client = new Client([
            'base_uri' => $this->endpoint,
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        // Negative test: invalid Location ID must not mutate any state,
        // so there is nothing created/modified to clean up.
    }

    public function testInvalidLocationIdDeletionRequestReturnsStructuredError(): void
    {
        $payload = [
            'bevPortalLocationId' => '19878888888888888888',
            'bevPortalParentId' => '298',
            'bevPortalUserId' => '125',
            'salesforceCaseId' => '500Ek00000TrXtEIAV',
        ];

        $headers = ['Content-Type' => 'application/json'];
        if (!empty($this->token)) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }

        $response = $this->client->request('POST', '/deletelocation', [
            'headers' => $headers,
            'json' => $payload,
        ]);

        $status = $response->getStatusCode();
        $this->assertContains(
            $status,
            [200, 400, 404, 422],
            'Expected a well-formed error response status, not a server crash (5xx).'
        );

        $bodyRaw = (string) $response->getBody();
        $body = json_decode($bodyRaw, true);

        $this->assertIsArray(
            $body,
            'Response body must be valid JSON for an invalid Location ID deletion request.'
        );

        $this->assertArrayHasKey('success', $body);
        $this->assertArrayHasKey('salesforceCaseId', $body);
        $this->assertArrayHasKey('message', $body);
        $this->assertArrayHasKey('portalResponse', $body);

        // success must be represented as boolean-false or string "false" -- normalize for assertion
        $successValue = $body['success'];
        $isFalsey = ($successValue === false)
            || $successValue === 'false'
            || $successValue === 0
            || $successValue === '0';
        $this->assertTrue(
            $isFalsey,
            'success must indicate failure for a non-existent bevPortalLocationId, got: ' . var_export($successValue, true)
        );

        $this->assertSame(
            '500Ek00000TrXtEIAV',
            (string) $body['salesforceCaseId'],
            'salesforceCaseId in the error response must match the case ID from the original request.'
        );

        $this->assertSame(
            'Invalid Location ID',
            $body['message'],
            'message must be the exact structured error text for an unknown bevPortalLocationId.'
        );

        $this->assertSame(
            'Location not found',
            $body['portalResponse'],
            'portalResponse must be the exact structured Portal error text for an unknown bevPortalLocationId.'
        );
    }
}
