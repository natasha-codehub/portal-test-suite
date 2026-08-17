<?php
/**
 * rec_id: REC-0207
 * intent_id: TI-0207
 * decision: agree
 * Cited observations: OBS-0004 (CRITICAL - parent id mismatch log), OBS-0682 (location data lookup for location_id 69739),
 *                     OBS-0040, OBS-0043, OBS-0044 (BEV-2939 default location fixing corroboration)
 *
 * Asserts the negative/error path of the Atlas -> Portal 'DeleteOrphanedLocation' inbound API:
 * when Bev_Portal_Parent_ID__c does not match the actual stored parent id for the given
 * Bev_Portal_Location_ID__c, the Portal must NOT delete the location and must return a
 * structured, non-500 error response whose message matches the mismatch pattern logged in
 * OBS-0004: "Provided parent id (X) is not aligned with parent id(Y) of provided location (Z)".
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedLocationMismatchTest extends TestCase
{
    private ?Client $client = null;
    private string $endpoint;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $atlasToken = $_ENV['ATLAS_API_TOKEN'] ?? null;

        if (empty($baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set; skipping Atlas DeleteOrphanedLocation API test.');
        }

        if (empty($atlasToken)) {
            $this->markTestSkipped('ATLAS_API_TOKEN not set; skipping Atlas DeleteOrphanedLocation API test (auth required).');
        }

        $this->endpoint = $_ENV['ATLAS_DELETE_ORPHANED_LOCATION_ENDPOINT'] ?? '/rest/V1/atlas/location/delete-orphaned';

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/'),
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        // This test only exercises the negative/mismatch path, which is a no-op by design
        // (no deletion occurs), so there is no state to clean up.
        $this->client = null;
    }

    public function testMismatchedParentIdReturnsStructuredErrorAndDoesNotDelete(): void
    {
        // Real-world values drawn from OBS-0004 / OBS-0682: location 69739 actually
        // belongs to parent (company_id) 13985; we deliberately send the mismatched
        // parent id 32389 observed in the CRITICAL log line.
        $payload = [
            'Bev_Portal_Location_ID__c' => '69739',
            'Bev_Portal_Parent_ID__c'   => '32389',
            'Bev_Portal_User_ID__c'     => '125',
            'Salesforce_Case_ID'        => '500Ek00000TrXtEIAV',
        ];

        $response = $this->client->post($this->endpoint, [
            'headers' => [
                'Content-Type'  => 'application/json',
                'Accept'        => 'application/json',
                'Authorization' => 'Bearer ' . $_ENV['ATLAS_API_TOKEN'],
            ],
            'json' => $payload,
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        // 1) The controller must not crash: no 500-class response for a detectable
        //    business-rule mismatch — this must be a controlled rejection.
        $this->assertLessThan(
            500,
            $status,
            'DeleteOrphanedLocation must return a controlled error response for a parent id ' .
            'mismatch, not an unhandled server error. Got HTTP ' . $status . ' body: ' . $body
        );

        // 2) The response must be a structured error, not a success/deleted indication.
        $decoded = json_decode($body, true);
        $this->assertIsArray(
            $decoded,
            'Expected a JSON object/array response body from DeleteOrphanedLocation, got: ' . $body
        );

        $flattened = strtolower(json_encode($decoded));
        $this->assertStringNotContainsString(
            '"success":true',
            $flattened,
            'A parent id mismatch must not be reported as a successful deletion.'
        );
        $this->assertStringNotContainsString(
            '"deleted":true',
            $flattened,
            'A parent id mismatch must not result in the location being marked as deleted.'
        );

        // 3) The error message must reflect the mismatch pattern logged in OBS-0004:
        //    "Provided parent id (X) is not aligned with parent id(Y) of provided location (Z)"
        $messageFields = array_filter([
            $decoded['message'] ?? null,
            $decoded['error'] ?? null,
            $decoded['error_message'] ?? null,
            is_array($decoded['errors'] ?? null) ? implode(' ', $decoded['errors']) : ($decoded['errors'] ?? null),
        ]);
        $combinedMessage = implode(' | ', $messageFields) ?: $body;

        $this->assertMatchesRegularExpression(
            '/not aligned with parent id/i',
            $combinedMessage,
            'Expected the mismatch error message to match the pattern observed in OBS-0004 ' .
            '("Provided parent id (X) is not aligned with parent id(Y) of provided location (Z)"). ' .
            'Got: ' . $combinedMessage
        );
    }
}
