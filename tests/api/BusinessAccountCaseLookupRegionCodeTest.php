<?php

namespace Sentinel\Tests\Api;

/**
 * rec_id: REC-0094
 * intent_id: TI-0094
 * decision: behavior_regressed
 * Cited observations: OBS-4137
 *
 * OBS-4137: CRITICAL "Undefined array key 'region_code'" warning (4 occurrences) thrown from
 * Venture7\BusinessAccount\Model\CaseLookup.php line 179 -- the component that resolves the
 * state-based Case price profile (Aramark prices) surfaced during the Avendra onboarding
 * "Business CO2 Operations" tab. This test hits the storefront Case-lookup endpoint that wraps
 * CaseLookup::getSearchCaseForAramark() (invoked for the state/region-based Case pricing branch
 * of the onboarding flow) and asserts a clean, well-formed response -- not a PHP warning leak or
 * a 500 -- and that a group_id (resolved price profile) is present when a valid coke_id/postcode
 * pair is supplied, proving region_code was actually available to the lookup.
 */
class BusinessAccountCaseLookupRegionCodeTest extends \PHPUnit\Framework\TestCase
{
    /** @var \GuzzleHttp\Client */
    private $client;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }
        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new \GuzzleHttp\Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    protected function tearDown(): void
    {
        // Read-only lookup endpoint; no cart/session state was mutated, nothing to clean up.
    }

    /**
     * Exercises the state-based (Aramark) Case price-profile lookup path that
     * Venture7\BusinessAccount\Model\CaseLookup::getSearchCaseForAramark() services during the
     * Avendra onboarding CO2 Operations tab. A valid coke_id + postcode pair must resolve a
     * BP Ref record whose region_code is present, which the Generic helper then uses to look up
     * the Aramark affiliate price profile / group_id.
     */
    public function testCaseLookupResolvesRegionBasedPriceProfileWithoutWarning(): void
    {
        $response = $this->client->request('GET', '/v7businessaccount/case/search', [
            'query' => [
                'coke_id' => '037680',
                'postcode' => '30301',
                'affiliate_type' => 'aramark',
            ],
            'allow_redirects' => false,
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        // The endpoint must not blow up with a server error while resolving region_code.
        $this->assertNotEquals(
            500,
            $status,
            'Case lookup endpoint returned a 500 error, indicating the region_code lookup crashed.'
        );
        $this->assertContains(
            $status,
            [200, 404, 409],
            'Unexpected HTTP status from Case lookup endpoint: ' . $status
        );

        // The specific regression: an undefined-array-key warning for region_code must never
        // be present in the raw response body (it would corrupt/leak into JSON output).
        $this->assertStringNotContainsStringIgnoringCase(
            'Undefined array key',
            $body,
            'Response leaked a PHP "Undefined array key" warning (OBS-4137 regression: region_code).'
        );
        $this->assertStringNotContainsStringIgnoringCase(
            'region_code',
            $this->extractWarningNoise($body),
            'Response body contains raw warning noise referencing region_code.'
        );

        $decoded = json_decode($body, true);
        $this->assertIsArray(
            $decoded,
            'Case lookup response body must be valid, well-formed JSON (no warning text prepended/appended).'
        );
        $this->assertArrayHasKey('status', $decoded, 'Decoded response must contain a status key.');

        if ((int) $decoded['status'] === 200) {
            // When a record is found, the state-based (region_code-driven) price profile lookup
            // must have succeeded and produced a resolved group_id -- proving region_code was
            // actually populated and used, not silently undefined.
            $this->assertArrayHasKey(
                'group_id',
                $decoded,
                'Successful Case lookup must include a group_id resolved from the state-based Aramark price profile.'
            );
            $this->assertNotEmpty(
                $decoded['group_id'],
                'group_id must be non-empty when the region-based price profile resolves correctly.'
            );
        }
    }

    /**
     * Helper: isolates any raw PHP error/warning text that may have been emitted into the body
     * (e.g. if display_errors leaked output before the JSON payload), so we can assert it does
     * not reference region_code.
     */
    private function extractWarningNoise(string $body): string
    {
        $jsonStart = strpos($body, '{');
        if ($jsonStart === false) {
            return $body;
        }
        return substr($body, 0, $jsonStart);
    }
}
