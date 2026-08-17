<?php
/**
 * rec_id: REC-0224
 * intent_id: TI-0224
 * decision: behavior_regressed
 * Cited OBS: OBS-0010, OBS-0037, OBS-0004
 *
 * Verifies that duplicate DELETE requests to the delete-orphaned-account
 * endpoint are handled idempotently. The first request should remove the
 * orphaned Location/Parent entity; the second identical request must NOT
 * surface an unhandled Magento\Framework\Exception\NoSuchEntityException
 * ("No such entity with addressId = ") as a raw 404/500 response, but
 * instead return a graceful informational 2xx response (e.g. 'Entity
 * already deleted').
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountDuplicateRequestTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var string|null */
    private $adminToken;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        if (empty($_ENV['TEST_PRIMARY_USER_EMAIL']) || empty($_ENV['TEST_PRIMARY_USER_PASSWORD'])) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD are not set.');
        }

        $host = rtrim($this->baseUrl, '/');
        $jar = CookieJar::fromArray([], parse_url($host, PHP_URL_HOST) ?: $host);

        $this->client = new Client([
            'base_uri' => $host,
            'http_errors' => false,
            'cookies' => $jar,
            'timeout' => 30,
        ]);

        // Attempt to obtain an integration/customer token for the REST call.
        // If the portal requires admin token instead, this still exercises
        // the endpoint's error-handling path (unauthenticated calls should
        // still not 500 with an unhandled exception trace).
        $tokenResponse = $this->client->post('/rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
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
        // No cart/state mutations performed by this test beyond the
        // idempotent deletion endpoint itself; nothing additional to clean up.
    }

    private function buildHeaders(): array
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($this->adminToken) {
            $headers['Authorization'] = 'Bearer ' . $this->adminToken;
        }
        return $headers;
    }

    public function testDuplicateDeleteOrphanedAccountRequestIsHandledGracefully(): void
    {
        // Identical payload used for both calls, per test_data_hints.
        $payload = [
            'locationId' => 69739,
            'parentId' => 13985,
        ];

        $firstResponse = $this->client->request('POST', '/rest/V1/delete-orphaned-account', [
            'headers' => $this->buildHeaders(),
            'json' => $payload,
            'allow_redirects' => false,
        ]);

        $firstStatus = $firstResponse->getStatusCode();
        $firstBody = (string) $firstResponse->getBody();

        // First call should either succeed outright, or (if this fixture
        // location/parent doesn't exist in this environment) at minimum must
        // not blow up with a raw framework stack trace. We assert it is not
        // an unhandled 500 exposing the internal exception class.
        $this->assertNotEquals(
            500,
            $firstStatus,
            'First delete-orphaned-account request must not return an unhandled 500 error. Body: ' . $firstBody
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'NoSuchEntityException',
            $firstBody,
            'First response must not leak an unhandled NoSuchEntityException stack trace.'
        );

        // Second, identical request -- this is the duplicate/idempotent case
        // under test. It must NOT throw an unhandled NoSuchEntityException
        // ("No such entity with addressId = ") nor a parent/location mismatch
        // error (OBS-0004); it must return a controlled 2xx informational
        // response instead.
        $secondResponse = $this->client->request('POST', '/rest/V1/delete-orphaned-account', [
            'headers' => $this->buildHeaders(),
            'json' => $payload,
            'allow_redirects' => false,
        ]);

        $secondStatus = $secondResponse->getStatusCode();
        $secondBody = (string) $secondResponse->getBody();

        $this->assertGreaterThanOrEqual(
            200,
            $secondStatus,
            'Second (duplicate) delete-orphaned-account request must return a real HTTP status.'
        );
        $this->assertLessThan(
            300,
            $secondStatus,
            sprintf(
                'Second (duplicate) delete-orphaned-account request must return a 2xx informational response, not an unhandled error. Got status %d, body: %s',
                $secondStatus,
                $secondBody
            )
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'NoSuchEntityException',
            $secondBody,
            'Second response must not surface the unhandled NoSuchEntityException ("No such entity with addressId = ") seen in OBS-0010/OBS-0037.'
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'is not aligned with parent id',
            $secondBody,
            'Second response must not surface the raw DeleteOrphanedLocation parent/location mismatch error seen in OBS-0004.'
        );

        $decodedSecondBody = json_decode($secondBody, true);
        $messageHaystack = is_array($decodedSecondBody)
            ? json_encode($decodedSecondBody)
            : $secondBody;

        $this->assertMatchesRegularExpression(
            '/already\s*deleted|no\s*action\s*required|already\s*removed/i',
            $messageHaystack,
            'Second (duplicate) response body should contain a graceful informational message such as "Entity already deleted". Body: ' . $secondBody
        );
    }
}
