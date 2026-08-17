<?php
/**
 * rec_id: REC-0220
 * intent_id: TI-0220
 * decision: human_review
 * Cited observations: OBS-0004, OBS-0010
 *
 * NOTE (human_review flag from reconciliation): production logs (OBS-0004) confirm the
 * delete-orphaned-account endpoint enforces a parent-id/location alignment check for
 * NON-NULL mismatched parent ids. It is unconfirmed whether a NULL parent id is explicitly
 * exempted from that check (per the intent spec) or also rejected. This test asserts the
 * reconciled expected behavior: a null Bev_Portal_Parent_ID__c bypasses the alignment check
 * and results in deletion of only the targeted Location, evidenced by (a) a successful,
 * non-crashing response on first call and (b) a not-found/NoSuchEntity-type response on an
 * immediate repeat call proving the record was actually removed (not a no-op).
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedLocationNullParentIdTest extends TestCase
{
    private Client $client;
    private ?string $baseUrl;
    private ?string $locationId;
    private ?string $adminUser;
    private ?string $adminPass;
    private ?string $adminToken = null;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->locationId = $_ENV['TEST_ORPHANED_LOCATION_ID'] ?? null;
        $this->adminUser = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $this->adminPass = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }
        if (!$this->locationId) {
            $this->markTestSkipped('TEST_ORPHANED_LOCATION_ID not set; a valid, disposable orphaned Location ID is required for this test.');
        }
        if (!$this->adminUser || !$this->adminPass) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        $tokenResponse = $this->client->post('rest/V1/integration/admin/token', [
            'json' => [
                'username' => $this->adminUser,
                'password' => $this->adminPass,
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate admin/integration user to call delete-orphaned-account endpoint.');
        }

        $token = json_decode((string)$tokenResponse->getBody(), true);
        if (!is_string($token)) {
            $this->markTestSkipped('Admin token response did not return an expected token string.');
        }
        $this->adminToken = $token;
    }

    protected function tearDown(): void
    {
        // Endpoint is destructive by design (deletes the orphaned Location). Nothing
        // additional to clean up: the pre-supplied TEST_ORPHANED_LOCATION_ID is expected
        // to be a disposable fixture record for this test's exclusive use.
    }

    public function testNullParentIdDeletesOnlyLocationWithoutTriggeringAlignmentError(): void
    {
        $payload = [
            'Bev_Portal_Parent_ID__c' => null,
            'locationId' => $this->locationId,
        ];

        $firstResponse = $this->client->post('rest/V1/delete-orphaned-account', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->adminToken,
                'Content-Type' => 'application/json',
            ],
            'json' => $payload,
        ]);

        $firstStatus = $firstResponse->getStatusCode();
        $firstBody = (string)$firstResponse->getBody();

        // Guard against the controller crashing (500) on a null parent id payload.
        $this->assertNotEquals(
            500,
            $firstStatus,
            'delete-orphaned-account must not 500 when Bev_Portal_Parent_ID__c is null. Body: ' . $firstBody
        );

        // A null parent id must NOT trigger the parent/location alignment rejection
        // that production logs show for non-null mismatched parent ids (OBS-0004).
        $this->assertStringNotContainsStringIgnoringCase(
            'is not aligned with parent id',
            $firstBody,
            'Null Bev_Portal_Parent_ID__c unexpectedly triggered the parent/location alignment error (OBS-0004 path). Body: ' . $firstBody
        );

        $this->assertContains(
            $firstStatus,
            [200, 201],
            'Expected a successful deletion response for a valid Location ID with null parent id. Body: ' . $firstBody
        );

        // Repeat the exact same call: if the Location was truly deleted (not a no-op),
        // this second call should now fail to find the entity (NoSuchEntity-style, per
        // OBS-0010), proving deletion actually happened rather than silently succeeding
        // without persisting a change.
        $secondResponse = $this->client->post('rest/V1/delete-orphaned-account', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->adminToken,
                'Content-Type' => 'application/json',
            ],
            'json' => $payload,
        ]);

        $secondStatus = $secondResponse->getStatusCode();
        $secondBody = (string)$secondResponse->getBody();

        $this->assertNotEquals(
            500,
            $secondStatus,
            'Repeat delete-orphaned-account call must not 500. Body: ' . $secondBody
        );

        $this->assertNotEquals(
            200,
            $secondStatus,
            'Repeating deletion for the same Location ID succeeded a second time, indicating the first call did not actually delete the Location record. Body: ' . $secondBody
        );

        $this->assertMatchesRegularExpression(
            '/no such entity/i',
            $secondBody,
            'Expected a NoSuchEntity-style not-found response on the repeat call confirming the Location was deleted by the first call. Body: ' . $secondBody
        );
    }
}
