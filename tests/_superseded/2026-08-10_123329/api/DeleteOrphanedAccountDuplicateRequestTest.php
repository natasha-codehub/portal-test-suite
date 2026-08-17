<?php
/**
 * rec_id: REC-0224
 * intent_id: TI-0224
 * decision: no_observation
 * cited OBS ids: (none matched - OBS-0004 ruled unrelated mismatched-parent-id path; OBS-0830, OBS-1221, OBS-3329, OBS-3340, OBS-3855 ruled unrelated Salesforce case-priority updates)
 *
 * Verifies idempotent/safe handling of a duplicate POST request to the
 * delete-orphaned-account endpoint: first call succeeds, second identical
 * call must NOT surface a 500-level failure and should return a graceful
 * informational response (e.g. "Entity already deleted").
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountDuplicateRequestTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $baseUrl;

    /** @var string|null */
    private $adminToken;

    /** @var string|null */
    private $locationId;

    /** @var string|null */
    private $parentId;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        if (!$email || !$password) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD are not set.');
        }

        // These identify a real orphaned Location/Parent pair prepared as test fixtures.
        // Without them we cannot safely exercise a real deletion, so skip rather than fabricate IDs.
        $this->locationId = $_ENV['TEST_ORPHANED_LOCATION_ID'] ?? null;
        $this->parentId = $_ENV['TEST_ORPHANED_PARENT_ID'] ?? null;
        if (!$this->locationId || !$this->parentId) {
            $this->markTestSkipped('TEST_ORPHANED_LOCATION_ID / TEST_ORPHANED_PARENT_ID are not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
            'cookies' => CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST)),
        ]);

        // Obtain an admin/integration token to authenticate against the REST endpoint.
        $tokenResponse = $this->client->post('rest/V1/integration/admin/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Unable to obtain auth token for REST calls; skipping duplicate-deletion test.');
        }

        $token = json_decode((string) $tokenResponse->getBody(), true);
        $this->adminToken = is_string($token) ? $token : null;

        if (!$this->adminToken) {
            $this->markTestSkipped('Auth token response was not in the expected format.');
        }
    }

    protected function tearDown(): void
    {
        // No local state to clean up: the endpoint under test performs its own
        // deletion/idempotency handling server-side.
    }

    public function testDuplicateDeleteOrphanedAccountRequestIsHandledGracefully(): void
    {
        $payload = [
            'json' => [
                'locationId' => $this->locationId,
                'parentId' => $this->parentId,
            ],
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->adminToken,
            ],
        ];

        // First request: should succeed and remove the orphaned Location/Parent entity.
        $firstResponse = $this->client->post('rest/V1/delete-orphaned-account', $payload);
        $firstStatus = $firstResponse->getStatusCode();

        $this->assertGreaterThanOrEqual(
            200,
            $firstStatus,
            'First delete-orphaned-account request should not fail outright.'
        );
        $this->assertLessThan(
            300,
            $firstStatus,
            'First delete-orphaned-account request is expected to succeed (2xx).'
        );

        // Second, identical request: must NOT surface an unhandled 500-level error.
        $secondResponse = $this->client->post('rest/V1/delete-orphaned-account', $payload);
        $secondStatus = $secondResponse->getStatusCode();
        $secondBody = (string) $secondResponse->getBody();

        $this->assertLessThan(
            500,
            $secondStatus,
            'Duplicate delete-orphaned-account request must not return a 500-level unhandled error, got status ' . $secondStatus . ' body: ' . $secondBody
        );

        $decodedBody = json_decode($secondBody, true);
        $messageHaystack = is_array($decodedBody)
            ? strtolower(json_encode($decodedBody))
            : strtolower($secondBody);

        $this->assertTrue(
            (strpos($messageHaystack, 'already deleted') !== false)
                || (strpos($messageHaystack, 'already removed') !== false)
                || (strpos($messageHaystack, 'not found') !== false)
                || (strpos($messageHaystack, 'no longer exists') !== false),
            'Second identical delete-orphaned-account request should return a graceful informational message ' .
            'such as "Entity already deleted"; got: ' . $secondBody
        );
    }
}
