<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0314
 * intent_id: TI-0314
 * decision: no_observation
 * cited OBS ids: (none)
 *
 * This test cannot literally spin up 1500 concurrent virtual users from within
 * a PHPUnit process (that requires dedicated load-testing tooling such as
 * JMeter/Gatling/k6/Locust plus APM instrumentation, per the intent's
 * test_data_hints). As a best-effort, cheapest-level proxy for the
 * reconciled expectation "all pages load within 3 seconds; the system
 * remains stable with no errors, timeouts, or degraded responses", this test
 * fires a scaled-down concurrent batch of requests at representative
 * storefront journeys (home page, catalog category listing) and asserts
 * every response is HTTP 200 and completes under the 3-second SLA threshold.
 *
 * The concurrency level is configurable via TEST_LOAD_CONCURRENCY (defaults
 * to 25) to allow CI environments to scale it without editing the test.
 */
class PeakLoadPageResponseTimeTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var int */
    private $concurrency;

    /** @var float */
    private const SLA_SECONDS = 3.0;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (empty($baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set; cannot execute peak-load smoke test.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->concurrency = isset($_ENV['TEST_LOAD_CONCURRENCY'])
            ? (int) $_ENV['TEST_LOAD_CONCURRENCY']
            : 25;

        if ($this->concurrency < 1) {
            $this->concurrency = 25;
        }

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'timeout' => 10,
        ]);
    }

    protected function tearDown(): void
    {
        // No portal state is mutated by GET requests; nothing to clean up.
        $this->client = null;
    }

    /**
     * Representative journeys hinted by the intent: home page and catalog
     * browse. Login/cart/checkout are intentionally excluded from this
     * lightweight proxy to avoid mutating shared portal state under
     * concurrent load; those flows should be covered by dedicated
     * load-testing tooling as noted in the intent's test_data_hints.
     */
    private function representativePaths(): array
    {
        return [
            '',
            'catalogsearch/result/?q=gas',
        ];
    }

    public function testConcurrentRequestsCompleteWithinSlaWithoutErrors(): void
    {
        $paths = $this->representativePaths();
        $requests = [];

        for ($i = 0; $i < $this->concurrency; $i++) {
            $path = $paths[$i % count($paths)];
            $requests[] = new Request('GET', $path);
        }

        $results = [];

        $pool = new Pool($this->client, $this->generateRequests($requests, $results), [
            'concurrency' => $this->concurrency,
            'fulfilled' => function ($response, $index) use (&$results) {
                $results[$index]['status'] = $response->getStatusCode();
            },
            'rejected' => function ($reason, $index) use (&$results) {
                $results[$index]['status'] = 0;
                $results[$index]['error'] = (string) $reason;
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        $this->assertCount(
            $this->concurrency,
            $results,
            'Expected a response (or rejection) recorded for every concurrent request sent.'
        );

        foreach ($results as $index => $result) {
            $elapsed = $result['elapsed'] ?? null;
            $status = $result['status'] ?? 0;

            $this->assertNotNull(
                $elapsed,
                "Request #{$index} did not record a response time; possible timeout or dropped connection under load."
            );

            $this->assertEquals(
                200,
                $status,
                "Request #{$index} returned HTTP status {$status} instead of 200 under concurrent load; system is not stable."
            );

            $this->assertLessThan(
                self::SLA_SECONDS,
                $elapsed,
                sprintf(
                    'Request #%d took %.3fs, exceeding the %.1fs page-load SLA threshold under concurrent load.',
                    $index,
                    $elapsed,
                    self::SLA_SECONDS
                )
            );
        }
    }

    /**
     * Wraps each request with start/elapsed timing captured via Guzzle's
     * 'on_stats' request option, since Pool does not expose timing natively.
     *
     * @param Request[] $requests
     * @param array $results (by reference, populated with elapsed times)
     * @return \Generator
     */
    private function generateRequests(array $requests, array &$results): \Generator
    {
        foreach ($requests as $index => $request) {
            $results[$index] = ['elapsed' => null, 'status' => null];
            yield $index => function () use ($request, $index, &$results) {
                return $this->client->sendAsync($request, [
                    'on_stats' => function ($stats) use ($index, &$results) {
                        $results[$index]['elapsed'] = $stats->getTransferTime();
                    },
                ]);
            };
        }
    }
}
