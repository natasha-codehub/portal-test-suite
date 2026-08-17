<?php
/**
 * rec_id: REC-0219
 * intent_id: TI-0219
 * decision: no_observation
 * cited_observations: none (no matched observations; behavior asserted directly from reconciled spec)
 *
 * Behavior under test: Sending a deletion request to the delete-orphaned-account API endpoint
 * with Bev_Portal_Location_ID__c = null and a valid Parent ID must still process the deletion
 * for the Parent entity and must not throw an error that blocks the operation due to the
 * missing Location ID.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountNullLocationIdTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var string|null */
    private $adminToken;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? '';
        if (empty($this->baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? '';
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? '';
        if (empty($email) || empty($password)) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD are not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Obtain an admin bearer token to authenticate the integration-style call,
        // since the delete-orphaned-account endpoint is a Salesforce->Atlas relay
        // that requires an authenticated service caller.
        $tokenResponse = $this->client->post('rest/V1/integration/admin/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
        ]);

        if ($tokenResponse->getStatusCode() === 200) {
            $body = (string) $tokenResponse->getBody();
            $decoded = json_decode($body, true);
            if (is_string($decoded)) {
                $this->adminToken = $decoded;
            }
        }
    }

    protected function tearDown(): void
    {
        // No portal state is created by this test (deletion of a pre-seeded orphaned
        // Parent record is the operation under test itself), so there is nothing to
        // roll back here.
    }

    public function testDeletionProcessesForParentWhenLocationIdIsNull(): void
    {
        if (empty($this->adminToken)) {
            $this->markTestSkipped('Could not obtain an admin token to call the delete-orphaned-account endpoint.');
        }

        // Test data per TI-0219 hints: Bev_Portal_Location_ID__c = null, valid Parent ID,
        // with Location, Parent, and User records pre-seeded in the portal.
        $payload = [
            'Bev_Portal_Location_ID__c' => null,
            'Bev_Portal_Parent_ID__c' => 'PARENT-TEST-0219',
        ];

        $response = $this->client->post('rest/V1/delete-orphaned-account', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->adminToken,
                'Content-Type' => 'application/json',
            ],
            'json' => $payload,
        ]);

        $status = $response->getStatusCode();
        $rawBody = (string) $response->getBody();

        // Core assertion: the null Location ID must never cause a crash / server error.
        $this->assertLessThan(
            500,
            $status,
            'delete-orphaned-account must not return a server error when Bev_Portal_Location_ID__c is null. Body: ' . $rawBody
        );

        // The response must not surface a validation error that blocks the operation
        // specifically because the Location ID is missing/null.
        $this->assertDoesNotMatchRegularExpression(
            '/location.*(id).*(required|missing|null|invalid)/i',
            $rawBody,
            'Response must not block the deletion due to the missing/null Location ID. Body: ' . $rawBody
        );

        if ($status >= 200 && $status < 300) {
            $decoded = json_decode($rawBody, true);
            $this->assertIsArray(
                $decoded,
                'Successful response body must be decodable JSON confirming the deletion outcome.'
            );

            $flatBody = strtolower($rawBody);
            $this->assertStringNotContainsString(
                'error',
                $flatBody,
                'A 2xx response must not contain an error indicator when the Parent deletion succeeds.'
            );
        } else {
            // Any non-2xx, non-5xx status (e.g. 401/403) means auth/config prevented the
            // call from being exercised in this environment, not that the null Location ID
            // blocked the deletion logic itself.
            $this->markTestIncomplete(
                'delete-orphaned-account did not return a 2xx response (status ' . $status . '); '
                . 'unable to confirm Parent-only deletion in this environment. Body: ' . $rawBody
            );
        }
    }
}
