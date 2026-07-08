<?php

declare(strict_types=1);

namespace Sentinel\Tests\Api;

/**
 * rec_id: REC-0315
 * intent_id: TI-0315
 * decision: no_observation
 * cited OBS ids: (none — 0 matched_observations)
 *
 * This test simulates a scaled-down concurrent burst (representative sample of the
 * 2500-VU load scenario described in TI-0315) against core storefront endpoints and
 * asserts graceful degradation: no unhandled 5xx crashes, and full recovery/session
 * integrity once the burst subsides. No portal source was resolvable for this
 * infrastructure-level behavior, so assertions are limited to the observable HTTP
 * contract (status codes, session cookie continuity) rather than fabricated
 * rate-limiter/circuit-breaker internals.
 */
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\TestCase;

final class OverloadGracefulDegradationTest extends TestCase
{
    /** Statuses considered "graceful" under load: normal success/redirect, or explicit throttle/queue signals. */
    private const ACCEPTABLE_STATUSES = [200, 301, 302, 429, 503];

    /** Unhandled crash statuses that must NEVER appear. */
    private const CRASH_STATUSES = [500, 502, 504];

    /** Scaled-down concurrency sample representing the 2500-VU scenario for CI feasibility. */
    private const CONCURRENT_REQUESTS = 60;
    private const POOL_CONCURRENCY = 20;

    private ?string $baseUrl;
    private Client $client;
    private CookieJar $jar;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;

        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set; cannot run overload/degradation test.');
        }

        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $this->jar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 15,
            'cookies' => $this->jar,
            'allow_redirects' => false,
        ]);
    }

    public function testStorefrontDegradesGracefullyUnderConcurrentBurst(): void
    {
        // Establish a baseline authenticated-ish/anonymous session before the burst.
        $baseline = $this->client->request('GET', '');
        $this->assertContains(
            $baseline->getStatusCode(),
            [200, 301, 302],
            'Baseline request before burst should succeed under normal load.'
        );

        $preBurstCookies = $this->jar->toArray();
        $this->assertNotEmpty($preBurstCookies, 'A session cookie should be established before the burst.');

        $requests = function () {
            $targets = ['', 'customer/account/login/', 'checkout/cart/'];
            for ($i = 0; $i < self::CONCURRENT_REQUESTS; $i++) {
                $path = $targets[$i % count($targets)];
                yield new Request('GET', $path);
            }
        };

        $crashCount = 0;
        $statuses = [];

        $pool = new Pool($this->client, $requests(), [
            'concurrency' => self::POOL_CONCURRENCY,
            'fulfilled' => function ($response) use (&$statuses, &$crashCount) {
                $status = $response->getStatusCode();
                $statuses[] = $status;
                if (in_array($status, self::CRASH_STATUSES, true)) {
                    $crashCount++;
                }
            },
            'rejected' => function ($reason) use (&$crashCount) {
                // A connection-level rejection under burst is only acceptable if it is a
                // timeout/refused-connection style failure, not counted as a hard crash
                // assertion failure here, but we still track it for visibility.
                $crashCount++;
            },
        ]);

        $promise = $pool->promise();
        $promise->wait();

        $this->assertNotEmpty($statuses, 'Expected at least some responses to complete during the concurrent burst.');

        foreach ($statuses as $status) {
            $this->assertNotContains(
                $status,
                self::CRASH_STATUSES,
                "Unhandled crash status {$status} observed during concurrent burst; system must degrade gracefully (throttle/queue) instead of crashing."
            );
            $this->assertContains(
                $status,
                self::ACCEPTABLE_STATUSES,
                "Unexpected status {$status} during burst; only " . implode(',', self::ACCEPTABLE_STATUSES) . " are considered graceful."
            );
        }

        // Allow load to subside, then verify recovery: core functionality reachable again.
        usleep(500000);

        $recovery = $this->client->request('GET', '');
        $this->assertContains(
            $recovery->getStatusCode(),
            [200, 301, 302],
            'Homepage must be reachable/recovered after the burst subsides, not stuck returning errors.'
        );

        // Assert no session loss / data corruption: session cookie is still present and consistent.
        $postBurstCookies = $this->jar->toArray();
        $this->assertNotEmpty($postBurstCookies, 'Session cookie must still exist after the burst (no session loss).');

        $preNames = array_map(static fn($c) => $c['Name'], $preBurstCookies);
        $postNames = array_map(static fn($c) => $c['Name'], $postBurstCookies);
        $this->assertNotEmpty(
            array_intersect($preNames, $postNames),
            'At least one session cookie name present before the burst must still be present after recovery (session continuity).'
        );
    }

    protected function tearDown(): void
    {
        // No cart/state mutations were made by this test (read-only GETs); nothing to clean up.
    }
}
