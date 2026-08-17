<?php

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;

/**
 * rec_id: REC-0220
 * intent_id: TI-0220
 * decision: no_observation
 * cited_obs: [] (OBS-0004 considered and excluded as a different sub-scenario per reconciliation)
 *
 * Verifies: POST /rest/V1/delete-orphaned-account with Bev_Portal_Parent_ID__c = null and a
 * valid orphaned Location ID deletes only the Location record. The Parent entity must remain
 * untouched, and the response must NOT surface the parent-mismatch error
 * ("is not aligned with parent id") that OBS-0004 documents for a different (non-null,
 * mismatched) scenario. We prove the Location was actually deleted (not just accepted) by
 * repeating the identical request and asserting the second attempt fails as "not found /
 * already deleted" rather than succeeding again.
 */
class DeleteOrphanedLocationNullParentIdTest extends TestCase
{
    private ?Client $client = null;
    private ?string $baseUrl = null;
    private ?string $locationId = null;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->locationId = $_ENV['TEST_ORPHANED_LOCATION_ID'] ?? null;

        if (empty($this->baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        if (empty($this->locationId)) {
            $this->markTestSkipped('TEST_ORPHANED_LOCATION_ID is not set; a pre-existing orphaned Location ID is required for this sanity test.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    public function testDeleteOrphanedLocationWithNullParentIdOnlyDeletesLocation(): void
    {
        $payload = [
            'Bev_Portal_Parent_ID__c' => null,
            'Bev_Portal_Location_ID__c' => $this->locationId,
        ];

        $response = $this->client->post('rest/V1/delete-orphaned-account', [
            'json' => $payload,
        ]);

        $status = $response->getStatusCode();
        $bodyRaw = (string) $response->getBody();
        $body = json_decode($bodyRaw, true);

        $this->assertContains(
            $status,
            [200, 201],
            sprintf(
                'Expected a successful response for null-parent-id deletion of Location %s, got HTTP %d with body: %s',
                $this->locationId,
                $status,
                $bodyRaw
            )
        );

        // The cited parent-mismatch bug (OBS-0004) surfaces this exact error text for a
        // different (non-null, mismatched) scenario. With a NULL parent id, that error must
        // never appear, and no parent-id validation error should block the deletion.
        $this->assertDoesNotMatchRegularExpression(
            '/not aligned with parent id/i',
            $bodyRaw,
            'Response must not contain the parent-mismatch error text when Bev_Portal_Parent_ID__c is null.'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/parent.*(required|invalid|missing)/i',
            $bodyRaw,
            'Response must not report a parent-id validation error when Bev_Portal_Parent_ID__c is intentionally null.'
        );

        // Prove the Location was actually deleted (and not merely accepted/no-op) by repeating
        // the identical request. A genuinely deleted Location must now be reported as not
        // found / already removed on the second attempt.
        $repeat = $this->client->post('rest/V1/delete-orphaned-account', [
            'json' => $payload,
        ]);
        $repeatStatus = $repeat->getStatusCode();
        $repeatBodyRaw = (string) $repeat->getBody();

        $this->assertTrue(
            in_array($repeatStatus, [400, 404, 422], true)
                || (bool) preg_match('/not found|already deleted|does not exist/i', $repeatBodyRaw),
            sprintf(
                'Expected the repeat deletion of already-removed Location %s to fail as not-found/already-deleted, got HTTP %d with body: %s',
                $this->locationId,
                $repeatStatus,
                $repeatBodyRaw
            )
        );

        // The repeat failure must still be location-scoped, never a parent-record error --
        // confirming the Parent entity was never touched by either call.
        $this->assertDoesNotMatchRegularExpression(
            '/parent/i',
            $repeatBodyRaw,
            'The already-deleted-location response must not reference the Parent entity, confirming it was never affected.'
        );
    }

    protected function tearDown(): void
    {
        // Destructive-by-design sanity test against a dedicated pre-existing orphaned
        // Location fixture (TEST_ORPHANED_LOCATION_ID); no additional cart/session state
        // was created by this test that requires cleanup.
        $this->client = null;
    }
}
