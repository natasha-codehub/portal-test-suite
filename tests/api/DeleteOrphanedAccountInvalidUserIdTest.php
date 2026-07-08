<?php
/**
 * rec_id: REC-0222
 * intent_id: TI-0222
 * decision: no_observation
 * cited OBS ids: (none matched - OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855, OBS-0004 reviewed and excluded as unrelated per REC-0222 reasoning)
 *
 * No direct source file for the /rest/V1/delete-orphaned-account endpoint or the
 * Bev_Portal_User_ID__c validation path was resolvable from the portal codebase
 * provided, so this test asserts the observable HTTP contract described in the
 * reconciled behavior: an invalid/non-existing Bev_Portal_User_ID__c must be
 * rejected with a proper error response, and must not indicate that any
 * Location, Parent, or User record was deleted.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountInvalidUserIdTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (empty($this->baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set; skipping delete-orphaned-account API test.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // No portal state is created by this test (the request is expected to be
        // rejected before any Location/Parent/User record is touched), so there
        // is nothing to clean up. Left intentionally explicit for auditability.
    }

    /**
     * Sends a Salesforce-style deletion request with an incorrect/non-existing
     * Bev_Portal_User_ID__c and asserts the endpoint rejects it with a proper
     * error response rather than performing a deletion.
     */
    public function testInvalidBevPortalUserIdIsRejectedWithoutDeletingRecords(): void
    {
        $invalidPayload = [
            'Bev_Portal_User_ID__c' => 'NON_EXISTENT_USER_ID_00000000',
        ];

        $response = $this->client->post('rest/V1/delete-orphaned-account', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'json' => $invalidPayload,
        ]);

        $status = $response->getStatusCode();
        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);

        // The endpoint must not silently succeed for an invalid user id, and it
        // must not crash with an unhandled server error.
        $this->assertNotSame(
            200,
            $status,
            'Expected the API to reject an invalid Bev_Portal_User_ID__c, but it returned HTTP 200 (success). Body: ' . $rawBody
        );

        $this->assertLessThan(
            500,
            $status,
            'Expected a client error status (4xx) for an invalid Bev_Portal_User_ID__c, but got a server error (' . $status . '). Body: ' . $rawBody
        );

        $this->assertGreaterThanOrEqual(
            400,
            $status,
            'Expected a client error status (>=400) for an invalid Bev_Portal_User_ID__c, but got ' . $status . '. Body: ' . $rawBody
        );

        $this->assertIsArray(
            $decoded,
            'Expected the error response body to be valid JSON. Raw body: ' . $rawBody
        );

        $errorMessage = '';
        if (is_array($decoded)) {
            foreach (['message', 'error', 'Error', 'errorMessage'] as $key) {
                if (isset($decoded[$key]) && is_string($decoded[$key])) {
                    $errorMessage = $decoded[$key];
                    break;
                }
            }
            if ($errorMessage === '' && isset($decoded[0]) && is_string($decoded[0])) {
                $errorMessage = $decoded[0];
            }
        }

        $this->assertNotSame(
            '',
            $errorMessage,
            'Expected the error response to contain a human-readable error message. Raw body: ' . $rawBody
        );

        $this->assertStringContainsStringIgnoringCase(
            'invalid',
            $errorMessage,
            'Expected the error message to indicate an invalid user id (e.g. "Invalid User ID"), got: ' . $errorMessage
        );

        // Ensure the response gives no indication that any Location, Parent, or
        // User record was deleted as part of this rejected request.
        $lowerBody = strtolower($rawBody);
        foreach (['"deleted":true', 'success":true', 'location deleted', 'parent deleted', 'user deleted'] as $forbiddenFragment) {
            $this->assertStringNotContainsString(
                $forbiddenFragment,
                $lowerBody,
                'Response must not indicate a Location/Parent/User record was deleted for an invalid request. Body: ' . $rawBody
            );
        }
    }
}
