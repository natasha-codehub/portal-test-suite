<?php
/**
 * rec_id: REC-0318
 * intent_id: TI-0318
 * decision: no_observation
 * cited_obs: none (matched_observations is empty; no direct log evidence for Stripe auth/version handshake)
 *
 * Reconciled expected behavior under test:
 * "The Stripe API returns a successful authentication response using the configured API keys
 *  against version 2023-08; no connectivity or authentication errors are raised, confirming the
 *  payment gateway integration is operational and ready to process transactions."
 *
 * No Magento controller/DB/config source for the Stripe integration was resolvable from the
 * provided portal artifacts (only an unrelated Mageplaza_Osc module was supplied), so this test
 * asserts the observable outcome of a real handshake against Stripe's API using the configured
 * test-mode secret key and the pinned API version, rather than fabricating internal Magento
 * Stripe-module class/config details that were never shown.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class StripeApiHandshakeTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $secretKey;

    protected function setUp(): void
    {
        $this->secretKey = $_ENV['STRIPE_SECRET_KEY'] ?? null;

        if (empty($this->secretKey)) {
            $this->markTestSkipped('STRIPE_SECRET_KEY env var not set; cannot exercise live Stripe API handshake.');
        }

        $this->client = new Client([
            'base_uri' => 'https://api.stripe.com',
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        // No state is mutated by a GET /v1/balance handshake call; nothing to clean up.
    }

    public function testStripeApiAuthenticationHandshakeSucceedsForPinnedVersion(): void
    {
        $pinnedVersion = '2023-08';

        $response = $this->client->request('GET', '/v1/balance', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->secretKey,
                'Stripe-Version' => $pinnedVersion,
            ],
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        $this->assertSame(
            200,
            $status,
            'Expected a successful (200) authentication response from Stripe API v' . $pinnedVersion
            . ' using the configured secret key, but got HTTP ' . $status . '. Body: ' . $body
        );

        $this->assertIsArray($decoded, 'Expected Stripe API response body to be valid JSON.');
        $this->assertArrayNotHasKey(
            'error',
            $decoded,
            'Stripe API response contained an error payload, indicating a connectivity/authentication failure: '
            . json_encode($decoded['error'] ?? null)
        );
        $this->assertArrayHasKey(
            'object',
            $decoded,
            'Expected a well-formed Stripe balance object confirming successful authentication.'
        );
        $this->assertSame('balance', $decoded['object']);

        $echoedVersionHeader = $response->getHeaderLine('Stripe-Version');
        $this->assertSame(
            $pinnedVersion,
            $echoedVersionHeader,
            'Expected Stripe to echo back the pinned API version ' . $pinnedVersion
            . ' confirming the handshake was made against the correct version, got: ' . $echoedVersionHeader
        );
    }
}
