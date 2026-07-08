<?php

declare(strict_types=1);

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Promise\Utils;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0324
 * intent_id: TI-0324
 * decision: no_observation
 * cited OBS ids: (none - matched_observations is empty for this reconciled behavior)
 *
 * No production log evidence exists for concurrent-load behavior of the
 * "Legacy API v2019-05" checkout endpoint. This test exercises the endpoint
 * directly with genuinely concurrent HTTP requests (via Guzzle's async Pool)
 * and asserts only observable outcomes named in the reconciled expected
 * behavior: no errors, no duplicated orders, and responses within an
 * acceptable time threshold. It is skipped when the environment does not
 * define the endpoint/config needed to safely target the Legacy API v2019-05
 * checkout route, rather than fabricating unseen Magento internals.
 */
class LegacyApiV20190501CheckoutConcurrencyTest extends TestCase
{
    private const CONCURRENCY = 5;

    private Client $client;
    private string $baseUrl;
    private string $legacyApiPath;
    private array $createdCartIds = [];

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $legacyApiPath = $_ENV['LEGACY_API_V2019_05_BASE_PATH'] ?? null; // e.g. "/rest/V2019_05"
        $sku = $_ENV['TEST_PRODUCT_SKU'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }
        if (!$legacyApiPath) {
            $this->markTestSkipped('LEGACY_API_V2019_05_BASE_PATH is not set; cannot target the Legacy API v2019-05 checkout endpoint.');
        }
        if (!$sku) {
            $this->markTestSkipped('TEST_PRODUCT_SKU is not set; a known-in-stock SKU is required for concurrent checkout sessions.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->legacyApiPath = '/' . trim($legacyApiPath, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST)),
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // Best-effort cleanup of any guest carts created but not converted to orders.
        foreach ($this->createdCartIds as $cartId) {
            $this->client->request(
                'DELETE',
                $this->legacyApiPath . '/guest-carts/' . rawurlencode((string) $cartId)
            );
        }
    }

    public function testConcurrentCheckoutSessionsCompleteWithoutErrorsOrDuplication(): void
    {
        $sku = $_ENV['TEST_PRODUCT_SKU'];
        $thresholdMs = (int) ($_ENV['ACCEPTABLE_RESPONSE_TIME_MS'] ?? 5000);

        // Step 1: create N guest carts concurrently (simulating N concurrent sessions).
        $cartPromises = [];
        for ($i = 0; $i < self::CONCURRENCY; $i++) {
            $cartPromises[$i] = $this->client->postAsync($this->legacyApiPath . '/guest-carts', [
                'headers' => ['Content-Type' => 'application/json'],
            ]);
        }
        $cartResponses = Utils::settle($cartPromises)->wait();

        $cartIds = [];
        foreach ($cartResponses as $index => $result) {
            $this->assertSame(
                'fulfilled',
                $result['state'],
                "Cart creation request #{$index} did not complete (possible race condition/error under concurrency)."
            );
            $response = $result['value'];
            $this->assertContains(
                $response->getStatusCode(),
                [200, 201],
                "Cart creation request #{$index} returned an unexpected status under concurrent load: " . $response->getStatusCode()
            );
            $cartId = trim((string) $response->getBody(), "\" \t\n\r\0\x0B");
            $this->assertNotSame('', $cartId, "Cart creation request #{$index} did not return a cart id.");
            $cartIds[$index] = $cartId;
            $this->createdCartIds[] = $cartId;
        }

        // All cart ids must be distinct - a shared/duplicated cart id under
        // concurrency would indicate session/data corruption.
        $this->assertCount(
            count($cartIds),
            array_unique($cartIds),
            'Concurrent guest-cart creation produced duplicate cart identifiers, indicating a race condition.'
        );

        // Step 2: add the same SKU to each cart concurrently.
        $itemPromises = [];
        foreach ($cartIds as $index => $cartId) {
            $itemPromises[$index] = $this->client->postAsync(
                $this->legacyApiPath . '/guest-carts/' . rawurlencode($cartId) . '/items',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'json' => [
                        'cartItem' => [
                            'sku' => $sku,
                            'qty' => 1,
                            'quote_id' => $cartId,
                        ],
                    ],
                ]
            );
        }
        $itemResponses = Utils::settle($itemPromises)->wait();
        foreach ($itemResponses as $index => $result) {
            $this->assertSame(
                'fulfilled',
                $result['state'],
                "Add-item request #{$index} did not complete under concurrent load."
            );
            $response = $result['value'];
            $this->assertContains(
                $response->getStatusCode(),
                [200, 201],
                "Add-item request #{$index} failed under concurrent load: " . $response->getStatusCode() . ' body=' . (string) $response->getBody()
            );
        }

        // Step 3: place all orders concurrently, measuring elapsed time per request.
        $orderPromises = [];
        $startedAt = [];
        foreach ($cartIds as $index => $cartId) {
            $startedAt[$index] = microtime(true);
            $orderPromises[$index] = $this->client->postAsync(
                $this->legacyApiPath . '/guest-carts/' . rawurlencode($cartId) . '/order',
                [
                    'headers' => ['Content-Type' => 'application/json'],
                    'json' => [
                        'paymentMethod' => ['method' => 'checkmo'],
                        'billingAddress' => [
                            'email' => 'concurrency.test+' . $index . '@example.com',
                            'firstname' => 'Concurrency',
                            'lastname' => 'Tester',
                            'street' => ['1 Test Street'],
                            'city' => 'TestCity',
                            'region' => 'CA',
                            'postcode' => '90001',
                            'countryId' => 'US',
                            'telephone' => '5555555555',
                        ],
                    ],
                ]
            );
        }

        $orderResponses = Utils::settle($orderPromises)->wait();

        $orderRefs = [];
        foreach ($orderResponses as $index => $result) {
            $elapsedMs = (int) round((microtime(true) - $startedAt[$index]) * 1000);

            $this->assertSame(
                'fulfilled',
                $result['state'],
                "Order placement request #{$index} did not complete under concurrent load (possible race condition)."
            );
            $response = $result['value'];
            $this->assertContains(
                $response->getStatusCode(),
                [200, 201],
                "Order placement request #{$index} failed under concurrent load (expected clean success, not error/500): "
                . $response->getStatusCode() . ' body=' . (string) $response->getBody()
            );
            $this->assertLessThanOrEqual(
                $thresholdMs,
                $elapsedMs,
                "Order placement request #{$index} exceeded the acceptable response-time threshold of {$thresholdMs}ms under concurrency (took {$elapsedMs}ms)."
            );

            $orderRef = trim((string) $response->getBody(), "\" \t\n\r\0\x0B");
            $this->assertNotSame('', $orderRef, "Order placement request #{$index} did not return an order reference.");
            $orderRefs[$index] = $orderRef;
        }

        // The core assertion of the reconciled behavior: concurrent sessions
        // must each produce exactly one, uniquely-recorded order - no
        // duplication and no data corruption across simultaneous checkouts.
        $this->assertCount(
            self::CONCURRENCY,
            $orderRefs,
            'Not all concurrent checkout sessions produced an order reference.'
        );
        $this->assertCount(
            count($orderRefs),
            array_unique($orderRefs),
            'Concurrent checkout sessions against the Legacy API v2019-05 endpoint produced duplicate order references, indicating order duplication under concurrent load.'
        );
    }
}
