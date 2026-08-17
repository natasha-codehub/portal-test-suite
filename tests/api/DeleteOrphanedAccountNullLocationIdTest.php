<?php
/**
 * rec_id: REC-0219
 * intent_id: TI-0219
 * decision: behavior_regressed
 * Cited observations: OBS-0010, OBS-0037, OBS-0004
 *
 * Verifies that POSTing a deletion request to the delete-orphaned-account
 * endpoint with a null Bev_Portal_Location_ID__c and a valid Parent ID
 * still completes the Parent-only deletion instead of throwing
 * Magento\Framework\Exception\NoSuchEntityException ("No such entity with
 * addressId = ") or surfacing the 'DeleteOrphanedLocation Error' parent/
 * location id mismatch seen in production logs.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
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
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }
        if (!$email || !$password) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL/TEST_PRIMARY_USER_PASSWORD are not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST)),
            'timeout' => 30,
        ]);

        // Attempt to obtain an admin/API token to authorize the Salesforce relay endpoint call.
        $tokenResponse = $this->client->request('POST', '/rest/V1/integration/admin/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() === 200) {
            $body = json_decode((string) $tokenResponse->getBody(), true);
            if (is_string($body)) {
                $this->adminToken = $body;
            }
        }
    }

    protected function tearDown(): void
    {
        // Endpoint under test performs a destructive delete on pre-seeded
        // orphaned test fixtures; no additional cart/session state was
        // created by this test that requires cleanup.
    }

    public function testDeletionProceedsForParentWhenLocationIdIsNull(): void
    {
        $parentId = $_ENV['TEST_ORPHANED_PARENT_ID'] ?? null;
        if (!$parentId) {
            $this->markTestSkipped(
                'TEST_ORPHANED_PARENT_ID is not set; a pre-seeded orphaned Parent record id is required to exercise this endpoint safely.'
            );
        }

        $headers = ['Content-Type' => 'application/json'];
        if ($this->adminToken) {
            $headers['Authorization'] = 'Bearer ' . $this->adminToken;
        }

        $response = $this->client->request('POST', '/rest/V1/delete-orphaned-account', [
            'headers' => $headers,
            'json' => [
                'Bev_Portal_Location_ID__c' => null,
                'Bev_Portal_Parent_ID__c' => $parentId,
            ],
            'allow_redirects' => false,
        ]);

        $statusCode = $response->getStatusCode();
        $rawBody = (string) $response->getBody();

        // The regression: a 500 with an uncaught NoSuchEntityException, or a
        // 200 body that still surfaces the exception/mismatch message.
        $this->assertNotEquals(
            500,
            $statusCode,
            'Endpoint must not 500 / throw an uncaught exception when Location ID is null. Body: ' . $rawBody
        );

        $this->assertContains(
            $statusCode,
            [200, 201],
            'Expected a success status code for Parent-only deletion when Location ID is null. Got ' . $statusCode . '. Body: ' . $rawBody
        );

        $this->assertStringNotContainsString(
            'NoSuchEntityException',
            $rawBody,
            'Response must not surface Magento\\Framework\\Exception\\NoSuchEntityException when addressId/Location ID is null.'
        );

        $this->assertStringNotContainsString(
            'No such entity with addressId',
            $rawBody,
            'Response must not surface the "No such entity with addressId =" error for a null Location ID.'
        );

        $this->assertStringNotContainsString(
            'DeleteOrphanedLocation Error',
            $rawBody,
            'Response must not surface a DeleteOrphanedLocation parent/location id mismatch error when Location ID is null.'
        );

        $decoded = json_decode($rawBody, true);
        if (is_array($decoded)) {
            $flattened = json_encode($decoded);
            $this->assertStringNotContainsString(
                'error',
                strtolower((string) ($decoded['status'] ?? '')),
                'Response status field must not indicate an error for Parent-only deletion with null Location ID.'
            );
        }
    }
}
