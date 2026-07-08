<?php
/**
 * rec_id: REC-0322
 * intent_id: TI-0322
 * decision: no_observation
 * cited_observations: none (no matched OBS ids; behavior asserted from spec / standard Magento checkout REST contract)
 *
 * Behavior under test: multiple simultaneous checkout sessions (via the Legacy API v2019-05 / underlying
 * Magento checkout REST pipeline) must each produce a distinct, valid order with no race conditions,
 * no duplicate order creation, and no API errors.
 *
 * Since no direct Legacy-API-v2019-05 source or production observation was resolvable, this test asserts
 * the observable outcome directly: firing concurrent guest-checkout flows against the standard Magento
 * checkout REST endpoints and verifying each yields a distinct order id with clean HTTP responses.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Promise\Utils;
use PHPUnit\Framework\TestCase;

class CheckoutConcurrentSessionsTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string[] cart ids created during the test, kept for reference/cleanup notes */
    private $createdCartIds = [];

    /** Number of simultaneous checkout sessions to simulate */
    private const CONCURRENT_SESSIONS = 3;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // Guest orders placed via checkmo cannot be deleted through the public REST API without
        // admin credentials/scope beyond the documented env vars, so no destructive cleanup is
        // performed here. Order ids are recorded in $this->createdCartIds for manual/CI review.
        $this->createdCartIds = [];
    }

    public function testConcurrentGuestCheckoutSessionsProduceDistinctValidOrders(): void
    {
        $sku = $_ENV['TEST_PRODUCT_SKU'] ?? null;
        if (!$sku) {
            $this->markTestSkipped('TEST_PRODUCT_SKU is not set; a real in-stock SKU is required to run a concurrent checkout test.');
        }

        $sessions = self::CONCURRENT_SESSIONS;

        // --- Step 1: create N guest carts concurrently (simulates N distinct simultaneous sessions) ---
        $cartPromises = [];
        for ($i = 0; $i < $sessions; $i++) {
            $cartPromises[$i] = $this->client->postAsync('rest/V1/guest-carts');
        }
        $cartResponses = Utils::unwrap($cartPromises);

        $cartIds = [];
        foreach ($cartResponses as $i => $response) {
            $this->assertSame(
                200,
                $response->getStatusCode(),
                "Guest cart creation for session {$i} did not return 200; got {$response->getStatusCode()}"
            );
            $cartId = trim((string) $response->getBody(), "\"\n ");
            $this->assertNotEmpty($cartId, "Session {$i} did not receive a cart id.");
            $cartIds[$i] = $cartId;
        }
        $this->createdCartIds = $cartIds;

        // Sanity: N distinct carts were created (no cart id collisions under concurrency)
        $this->assertCount(
            $sessions,
            array_unique($cartIds),
            'Concurrent cart creation produced duplicate/colliding cart ids.'
        );

        // --- Step 2: add the same SKU/qty to each cart concurrently (stresses shared inventory) ---
        $itemPromises = [];
        foreach ($cartIds as $i => $cartId) {
            $itemPromises[$i] = $this->client->postAsync("rest/V1/guest-carts/{$cartId}/items", [
                'json' => [
                    'cartItem' => [
                        'sku' => $sku,
                        'qty' => 1,
                        'quote_id' => $cartId,
                    ],
                ],
            ]);
        }
        $itemResponses = Utils::unwrap($itemPromises);
        foreach ($itemResponses as $i => $response) {
            $this->assertSame(
                200,
                $response->getStatusCode(),
                "Add-to-cart for session {$i} did not return 200; got {$response->getStatusCode()} body=" . (string) $response->getBody()
            );
        }

        // --- Step 3: submit shipping-information concurrently for every session ---
        $address = [
            'region' => 'California',
            'region_id' => 12,
            'region_code' => 'CA',
            'country_id' => 'US',
            'street' => ['123 Concurrency Ave'],
            'postcode' => '90001',
            'city' => 'Los Angeles',
            'firstname' => 'Concurrent',
            'lastname' => 'Tester',
            'email' => 'concurrent.tester@example.com',
            'telephone' => '5551234567',
        ];

        $shipPromises = [];
        foreach ($cartIds as $i => $cartId) {
            $shipPromises[$i] = $this->client->postAsync("rest/V1/guest-carts/{$cartId}/shipping-information", [
                'json' => [
                    'addressInformation' => [
                        'shipping_address' => $address,
                        'billing_address' => $address,
                        'shipping_carrier_code' => 'flatrate',
                        'shipping_method_code' => 'flatrate',
                    ],
                ],
            ]);
        }
        $shipResponses = Utils::unwrap($shipPromises);
        foreach ($shipResponses as $i => $response) {
            $this->assertContains(
                $response->getStatusCode(),
                [200],
                "shipping-information for session {$i} did not return 200; got {$response->getStatusCode()} body=" . (string) $response->getBody()
            );
        }

        // --- Step 4: place all N orders concurrently via payment-information ---
        $orderPromises = [];
        foreach ($cartIds as $i => $cartId) {
            $sessionEmail = "concurrent.session.{$i}@example.com";
            $orderPromises[$i] = $this->client->postAsync("rest/V1/guest-carts/{$cartId}/payment-information", [
                'json' => [
                    'paymentMethod' => ['method' => 'checkmo'],
                    'billingAddress' => array_merge($address, ['email' => $sessionEmail]),
                    'email' => $sessionEmail,
                ],
            ]);
        }
        $orderResponses = Utils::unwrap($orderPromises);

        $orderIds = [];
        foreach ($orderResponses as $i => $response) {
            // No API errors: every concurrent placement must complete cleanly, never a 5xx/malformed response.
            $this->assertSame(
                200,
                $response->getStatusCode(),
                "Order placement for session {$i} did not return 200 (possible race condition/API error); got {$response->getStatusCode()} body=" . (string) $response->getBody()
            );

            $orderId = trim((string) $response->getBody(), "\"\n ");
            $this->assertNotEmpty($orderId, "Session {$i} did not receive a valid order increment id.");
            $this->assertMatchesRegularExpression(
                '/^[0-9A-Za-z\-]+$/',
                $orderId,
                "Session {$i} order id '{$orderId}' does not look like a valid order increment id."
            );
            $orderIds[$i] = $orderId;
        }

        // Core assertion: each concurrent session produced a DISTINCT order - no duplicate order creation,
        // no two sessions colliding on the same order id under concurrency.
        $this->assertCount(
            $sessions,
            array_unique($orderIds),
            'Concurrent checkout sessions did not each produce a distinct order id; possible duplicate order creation / race condition. Order ids: ' . implode(', ', $orderIds)
        );
    }
}
