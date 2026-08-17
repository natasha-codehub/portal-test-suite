<?php
/**
 * rec_id: REC-0207
 * intent_id: TI-0207
 * decision: behavior_regressed
 * OBS: OBS-0004, OBS-0010, OBS-0037, OBS-0682
 *
 * Routes to API level: the DeleteOrphanedLocation flow is invoked as an inbound
 * Atlas API request against the Portal (Venture7\CorporateAccount\Model\LocationManagement).
 * OBS-0004 confirms the parent-id-mismatch negative path already logs correctly and
 * skips deletion (expected behavior). OBS-0010/OBS-0037 show that when the orphaned
 * location's address reference is missing/empty, the same flow throws an UNCAUGHT
 * Magento\Framework\Exception\NoSuchEntityException ("No such entity with addressId = ")
 * instead of returning a controlled error/success response -- this is the regression
 * under test. This test asserts the endpoint never surfaces a raw 500/uncaught exception
 * for either scenario.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class DeleteOrphanedLocationTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var array<int, array{location_id:?string, parent_id:?string}> */
    private $createdRequests = [];

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $cookieJar,
            'timeout' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        // Deletion requests are idempotent/no-op against the API for this suite;
        // nothing persistent is created by these read/negative-path calls, but we
        // clear any tracked request payloads defensively.
        $this->createdRequests = [];
    }

    /**
     * OBS-0004: parent id mismatch -> Atlas logs the mismatch, skips deletion,
     * and MUST return a controlled error response to Salesforce (not a 500).
     */
    public function testMismatchedParentIdReturnsControlledErrorNotDeletion(): void
    {
        $payload = [
            'location_id' => '69739',
            // Deliberately wrong parent id relative to the location's actual
            // parent (company_id 13985 per OBS-0682's Location Data payload).
            'parent_id' => '32389',
            'salesforce_case_id' => '500Ek00000TrXtEIAV',
        ];

        $response = $this->client->post('/rest/V1/corporate-account/location/delete-orphaned', [
            'json' => $payload,
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        $status = $response->getStatusCode();

        $this->assertNotEquals(
            500,
            $status,
            'Parent-id mismatch must not surface as an unhandled server error (HTTP 500).'
        );

        $this->assertContains(
            $status,
            [200, 400, 404, 409, 422],
            'Parent-id mismatch must return a controlled client-error or business-error status, not a crash.'
        );

        $body = (string)$response->getBody();
        $this->assertNotEmpty($body, 'A controlled error response body must be returned to Salesforce/Atlas.');

        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded, 'Response body must be valid JSON describing the mismatch/error.');
    }

    /**
     * OBS-0010 / OBS-0037 (regression): when the orphaned location's address
     * reference is missing/empty, the deletion request must NOT crash with an
     * uncaught Magento\Framework\Exception\NoSuchEntityException
     * ("No such entity with addressId = ") from LocationManagement.php.
     * It must complete the deletion or return a controlled error instead.
     */
    public function testNullAddressReferenceDoesNotThrowUncaughtNoSuchEntityException(): void
    {
        $payload = [
            // Per TI-0207 test data hints: location/parent ids can be null,
            // representing an orphaned Location B with no address reference.
            'location_id' => null,
            'parent_id' => null,
            'bev_portal_user_id' => '125',
            'salesforce_case_id' => '500Ek00000TrXtEIAV',
        ];

        $response = $this->client->post('/rest/V1/corporate-account/location/delete-orphaned', [
            'json' => $payload,
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'A null/missing addressId must not produce an unhandled NoSuchEntityException (HTTP 500); '
            . 'response body was: ' . $body
        );

        $this->assertStringNotContainsString(
            'No such entity with addressId',
            $body,
            'Raw NoSuchEntityException message leaked to the API response instead of a controlled error.'
        );

        $this->assertContains(
            $status,
            [200, 400, 404, 422],
            'Missing address reference must yield a controlled success or business-error status.'
        );

        $decoded = json_decode($body, true);
        $this->assertIsArray(
            $decoded,
            'Response body must be well-formed JSON (either deletion confirmation or a structured error), not a stack trace.'
        );
    }
}
