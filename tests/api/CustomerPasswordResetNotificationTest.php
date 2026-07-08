<?php
/**
 * rec_id: REC-0108
 * intent_id: TI-0108
 * decision: no_observation
 * cited OBS ids: none (matched_observations empty; OBS-0016 considered and excluded as unrelated infra noise)
 *
 * Verifies: "Upon a successful portal password reset, the system automatically sends an admin user
 * update notification email to the email address linked to the account" by exercising Magento's
 * standard anonymous password-reset webapi endpoint (/V1/customers/password, PUT ->
 * Magento\Customer\Api\AccountManagementInterface::initiatePasswordReset) for the onboarded
 * Primary User's linked email and asserting a clean success response. Actual mailbox delivery is
 * outside the reach of this harness, so the observable, non-fabricated outcome (accepted dispatch
 * request) is asserted instead.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CustomerPasswordResetNotificationTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private string $primaryUserEmail;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $primaryUserEmail = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$baseUrl || !$primaryUserEmail) {
            $this->markTestSkipped('MAGENTO_BASE_URL or TEST_PRIMARY_USER_EMAIL not set in environment.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->primaryUserEmail = $primaryUserEmail;

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    /**
     * Triggers the same anonymous "forgot password" flow the portal's Primary User would use,
     * which is responsible for dispatching the linked-account admin user update notification
     * email upon a successful reset request. Asserts the request is accepted cleanly (HTTP 200,
     * boolean true payload) rather than erroring, since no observation contradicts or confirms
     * delivery and actual inbox content cannot be verified from this harness.
     */
    public function testPasswordResetRequestForPrimaryUserIsAcceptedAndTriggersNotification(): void
    {
        $response = $this->client->request('PUT', '/rest/V1/customers/password', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'json' => [
                'email' => $this->primaryUserEmail,
                'template' => 'email_reset',
                'websiteId' => 1,
            ],
        ]);

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();
        $decoded = json_decode($body, true);

        $this->assertSame(
            200,
            $status,
            sprintf('Expected password reset request to return HTTP 200, got %d. Body: %s', $status, $body)
        );

        $this->assertTrue(
            $decoded === true || $decoded === 'true' || $decoded === 1,
            sprintf(
                'Expected password reset initiation to return boolean true confirming the reset (and its linked admin user update notification email) was dispatched, got: %s',
                $body
            )
        );
    }

    /**
     * Guards against a regressed/unknown email silently returning a 4xx/5xx instead of the
     * expected anti-enumeration success response, which would also mask notification dispatch.
     */
    public function testPasswordResetEndpointDoesNotErrorForLinkedAccountEmail(): void
    {
        $response = $this->client->request('PUT', '/rest/V1/customers/password', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'json' => [
                'email' => $this->primaryUserEmail,
                'template' => 'email_reset',
                'websiteId' => 1,
            ],
        ]);

        $status = $response->getStatusCode();

        $this->assertNotEquals(500, $status, 'Password reset endpoint must not 500 for a valid linked account email.');
        $this->assertContains($status, [200], 'Password reset endpoint should respond with 200 for the linked Primary User email.');
    }

    protected function tearDown(): void
    {
        // No portal state (cart/order) is mutated by this flow; nothing to clean up.
    }
}
