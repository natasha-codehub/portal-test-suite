<?php
/**
 * rec_id: REC-0215
 * intent_id: TI-0215
 * decision: no_observation
 * cited_obs: []
 *
 * Sanity test for the Atlas -> Portal deletion-ingestion API.
 * No production log observation is tied to this exact scenario (decision=no_observation);
 * this test asserts the reconciled/expected contract for an invalid (non-existing)
 * bevPortalLocationId as specified by the originating test intent (TI-0215).
 *
 * The concrete endpoint path is read from ATLAS_LOCATION_DELETE_ENDPOINT so we do not
 * fabricate a Magento route/controller that was not shown in the resolved source.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class AtlasLocationDeletionInvalidIdTest extends TestCase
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
        $endpointPath = $_ENV['ATLAS_LOCATION_DELETE_ENDPOINT'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        if (!$endpointPath) {
            $this->markTestSkipped('ATLAS_LOCATION_DELETE_ENDPOINT is not set; the deletion-ingestion route was not resolved from source, so it must be provided via env config.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->endpointPath = '/' . ltrim($endpointPath, '/');

        $cookieJar = CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST));

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $cookieJar,
            'timeout' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        // No portal state is created by this scenario: the location ID under test
        // (99999) does not exist and no deletion should occur, so there is nothing
        // to roll back.
    }

    public function testInvalidLocationIdReturnsExpectedErrorContract(): void
    {
        $payload = [
            'bevPortalLocationId' => 99999,
            'bevPortalParentId' => 298,
            'bevPortalUserId' => 125,
            'salesforceCaseId' => '500Ek00000TrXtEIAV',
        ];

        $response = $this->client->request('POST', $this->endpointPath, [
            'json' => $payload,
            'headers' => [
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
            ],
            'allow_redirects' => false,
        ]);

        $status = $response->getStatusCode();

        // The endpoint must not crash / return a server error for an invalid ID.
        $this->assertLessThan(
            500,
            $status,
            sprintf('Expected a non-server-error status for invalid Location ID, got HTTP %d', $status)
        );

        $rawBody = (string) $response->getBody();
        $body = json_decode($rawBody, true);

        $this->assertIsArray(
            $body,
            'Response body must be valid JSON. Raw body: ' . $rawBody
        );

        $this->assertArrayHasKey('success', $body, 'Response JSON must contain a "success" key.');
        $this->assertArrayHasKey('salesforceCaseId', $body, 'Response JSON must contain a "salesforceCaseId" key.');
        $this->assertArrayHasKey('message', $body, 'Response JSON must contain a "message" key.');

        $this->assertSame(
            'false',
            (string) $body['success'],
            'success must be the string "false" for an invalid/non-existing bevPortalLocationId.'
        );

        $this->assertSame(
            '500Ek00000TrXtEIAV',
            (string) $body['salesforceCaseId'],
            'The original salesforceCaseId must be echoed back unchanged.'
        );

        $this->assertSame(
            'Invalid Location ID',
            (string) $body['message'],
            'message must be exactly "Invalid Location ID" for a non-existing bevPortalLocationId.'
        );
    }
}
