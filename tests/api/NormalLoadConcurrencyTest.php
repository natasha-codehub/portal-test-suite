<?php

declare(strict_types=1);

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Exception\RequestException;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0313
 * intent_id: TI-0313
 * decision: no_observation
 * Cited OBS ids: (none — no log observations matched this load/performance intent)
 *
 * Reconciled expected behavior:
 * "Under a sustained load of 500 concurrent users, all pages respond within the
 * accepted threshold of under 2 seconds; no errors, timeouts, or application
 * degradation are observed."
 *
 * This test approximates a normal-load scenario at the API/headless level by
 * fanning 500 concurrent GET requests (via GuzzleHttp\Pool) across the key
 * EspriGas portal pages called out in the intent's test_data_hints (home,
 * product listing/category, cart, checkout landing). It asserts:
 *   1. No transport-level failures (timeouts / connection errors) occur.
 *   2. No response returns a 5xx (application degradation/error) status.
 *   3. Every individual response completes in under the 2-second threshold.
 *
 * This is a lightweight, CI-safe proxy for a full JMeter/k6 500-VU load test —
 * it does not replace a dedicated load-testing tool run, but it fails fast if
 * the portal cannot sustain a concurrent burst within the agreed SLA.
 */
final class NormalLoadConcurrencyTest extends TestCase
{
    private const CONCURRENT_USERS = 500;
    private const RESPONSE_THRESHOLD_SECONDS = 2.0;

    private ?Client $client = null;
    private string $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (empty($baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set; cannot run normal-load concurrency test.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'timeout' => self::RESPONSE_THRESHOLD_SECONDS + 3, // allow the transport to complete so we can measure/observe the overage rather than hard-abort
            'allow_redirects' => true,
        ]);
    }

    protected function tearDown(): void
    {
        // No cart/checkout state is mutated by this test (all requests are GET
        // against publicly reachable storefront pages), so there is nothing to
        // clean up.
        $this->client = null;
    }

    public function testFiveHundredConcurrentUsersOnKeyPagesRespondUnderThresholdWithNoErrors(): void
    {
        $keyPaths = [
            '',                 // home page
            'catalogsearch/result/?q=gas', // product listing / search results
            'checkout/cart/',   // cart
            'checkout/',        // checkout landing
        ];

        $requestGenerator = function () use ($keyPaths) {
            for ($i = 0; $i < self::CONCURRENT_USERS; $i++) {
                $path = $keyPaths[$i % count($keyPaths)];
                yield new Request('GET', $path);
            }
        };

        $durations = [];
        $statusCodes = [];
        $transportErrors = [];

        $pool = new Pool($this->client, $requestGenerator(), [
            'concurrency' => self::CONCURRENT_USERS,
            'options' => [
                'on_stats' => function (\GuzzleHttp\TransferStats $stats) use (&$durations) {
                    $durations[] = $stats->getTransferTime();
                },
            ],
            'fulfilled' => function ($response, $index) use (&$statusCodes) {
                $statusCodes[$index] = $response->getStatusCode();
            },
            'rejected' => function ($reason, $index) use (&$transportErrors) {
                $message = $reason instanceof RequestException
                    ? $reason->getMessage()
                    : (string) $reason;
                $transportErrors[$index] = $message;
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        // 1. No transport-level failures (timeouts / connection resets) under load.
        $this->assertCount(
            0,
            $transportErrors,
            sprintf(
                'Expected zero transport-level errors (timeouts/connection failures) across %d concurrent requests, found %d: %s',
                self::CONCURRENT_USERS,
                count($transportErrors),
                json_encode(array_slice($transportErrors, 0, 5))
            )
        );

        // 2. No application degradation: zero 5xx server error responses.
        $serverErrors = array_filter($statusCodes, static fn ($code) => $code >= 500);
        $this->assertCount(
            0,
            $serverErrors,
            sprintf(
                'Expected zero 5xx responses under a %d-concurrent-user normal load, found %d.',
                self::CONCURRENT_USERS,
                count($serverErrors)
            )
        );

        $this->assertCount(
            self::CONCURRENT_USERS,
            $statusCodes,
            'Expected every one of the 500 concurrent requests to complete with a response.'
        );

        foreach ($statusCodes as $index => $code) {
            $this->assertLessThan(
                500,
                $code,
                sprintf('Request #%d returned server error status %d under concurrent load.', $index, $code)
            );
        }

        // 3. Every response completes within the accepted 2-second threshold.
        $slowRequests = array_filter($durations, static fn ($t) => $t >= self::RESPONSE_THRESHOLD_SECONDS);

        $this->assertCount(
            0,
            $slowRequests,
            sprintf(
                'Expected all %d concurrent requests to respond in under %.1f seconds; %d exceeded the threshold (max observed: %.3fs).',
                count($durations),
                self::RESPONSE_THRESHOLD_SECONDS,
                count($slowRequests),
                empty($durations) ? 0.0 : max($durations)
            )
        );
    }
}
