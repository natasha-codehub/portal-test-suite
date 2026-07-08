<?php
/**
 * rec_id: REC-0223
 * intent_id: TI-0223
 * decision: no_observation
 * cited OBS: none (matched_observations empty; OBS-0004/OBS-0830/OBS-1221/OBS-3329/OBS-3340/OBS-3855 reviewed and excluded as unrelated)
 *
 * Verifies that a successful POST to /rest/V1/delete-orphaned-account is accepted by the
 * Atlas/Portal endpoint and that the response confirms capture of the Salesforce_Case_ID
 * and all relevant entity IDs (Location, Parent, User) targeted by the deletion request.
 *
 * No db_schema.xml for the delete-orphaned-account inbound log table was resolvable from
 * the provided source (only the unrelated venture7_bp_sf_contact_log table was shown), so
 * this test asserts the observable HTTP/JSON contract of the endpoint instead of
 * fabricating unseen DB internals.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class DeleteOrphanedAccountLoggingTest extends TestCase
{
    private ?Client $client = null;
    private string $baseUrl = '';

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, and TEST_PRIMARY_USER_PASSWORD must be set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    private function getAdminToken(): ?string
    {
        $response = $this->client->request('POST', '/rest/V1/integration/admin/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $body = json_decode((string) $response->getBody(), true);

        return is_string($body) ? $body : null;
    }

    public function testDeleteOrphanedAccountRequestIsAcceptedAndEchoesIdentifiers(): void
    {
        $token = $this->getAdminToken();

        if ($token === null) {
            $this->markTestSkipped('Could not obtain an admin/API token for the QA environment; skipping endpoint verification.');
        }

        $payload = [
            'location_id' => 'TEST-LOC-0223',
            'parent_id' => 'TEST-PARENT-0223',
            'user_id' => 'TEST-USER-0223',
            'salesforce_case_id' => 'TEST-CASE-0223',
        ];

        $response = $this->client->request('POST', '/rest/V1/delete-orphaned-account', [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Content-Type' => 'application/json',
            ],
            'json' => $payload,
            'allow_redirects' => false,
        ]);

        $statusCode = $response->getStatusCode();

        $this->assertContains(
            $statusCode,
            [200, 201],
            'Expected the deletion request to be accepted with a success status, got ' . $statusCode
            . '. Body: ' . (string) $response->getBody()
        );

        $rawBody = (string) $response->getBody();
        $decoded = json_decode($rawBody, true);

        $this->assertNotNull(
            $decoded,
            'Expected a JSON response body confirming the deletion request was captured, got: ' . $rawBody
        );

        $flattened = strtolower($rawBody);

        foreach ($payload as $value) {
            $this->assertStringContainsStringIgnoringCase(
                (string) $value,
                $rawBody,
                sprintf(
                    'Expected the response to confirm capture of submitted identifier "%s" (Salesforce_Case_ID / Location / Parent / User) but it was not found in the response body: %s',
                    $value,
                    $rawBody
                )
            );
        }

        // Sanity: response should not look like an unhandled exception/500-style body.
        $this->assertStringNotContainsStringIgnoringCase(
            'exception',
            $flattened,
            'Response body indicates an unhandled exception rather than a captured/logged deletion request.'
        );
    }

    protected function tearDown(): void
    {
        $this->client = null;
    }
}
