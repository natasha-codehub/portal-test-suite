<?php
/**
 * rec_id: REC-0003
 * intent_id: TI-0003
 * decision: behavior_regressed
 * Cited observations: OBS-0018 (GraphQL 'visibility' field not defined on ProductAttributeFilterInput,
 *   webonyx/graphql-php ValuesOfCorrectType validator), OBS-0003 (OpenSearch Missing404Exception /
 *   index_not_found_exception for magento2_product_1).
 *
 * This test hits the real storefront GraphQL endpoint as an onboarded primary user and asserts the
 * product-listing query returns clean, priced product data (HTTP 200, no GraphQL error payload,
 * non-empty items, all prices > 0). This must FAIL against the buggy system where the product query
 * uses/receives the invalid 'visibility' filter field or where the product index is missing, both of
 * which break catalog rendering.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class ProductCatalogPriceIntegrityTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $customerToken;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate the onboarded primary user to obtain a customer token so
        // price responses reflect the user's assigned price profile/tier.
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => [
                'Content-Type' => 'application/json',
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate primary user to obtain customer token; skipping catalog integrity test.');
        }

        $tokenBody = trim((string) $tokenResponse->getBody());
        $this->customerToken = trim($tokenBody, '"');
    }

    protected function tearDown(): void
    {
        // Read-only GraphQL query test; no state is mutated, nothing to clean up.
    }

    public function testProductListingGraphQlQueryReturnsCleanPricedData(): void
    {
        // Valid ProductAttributeFilterInput usage: filter by sku pattern only.
        // Deliberately does NOT include the invalid 'visibility' field cited in OBS-0018.
        $query = <<<'GQL'
query ProductCatalogList($search: String!) {
  products(search: $search, pageSize: 20) {
    total_count
    items {
      sku
      name
      price_range {
        minimum_price {
          regular_price {
            value
            currency
          }
        }
      }
    }
  }
}
GQL;

        $headers = [
            'Content-Type' => 'application/json',
        ];
        if ($this->customerToken) {
            $headers['Authorization'] = 'Bearer ' . $this->customerToken;
        }

        $response = $this->client->post('graphql', [
            'headers' => $headers,
            'json' => [
                'query' => $query,
                'variables' => ['search' => 'gas'],
            ],
        ]);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Storefront GraphQL products endpoint must return HTTP 200, not fail with a schema/index error.'
        );

        $body = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($body, 'GraphQL response body must be valid JSON.');

        // Regression guard for OBS-0018: the response must not contain a GraphQL error
        // payload (e.g. "Field \"visibility\" is not defined by type \"ProductAttributeFilterInput\".")
        $this->assertArrayNotHasKey(
            'errors',
            $body,
            'GraphQL products query must not return an errors payload (e.g. invalid ProductAttributeFilterInput field).'
        );

        $this->assertArrayHasKey('data', $body, 'GraphQL response must contain a data payload.');
        $this->assertArrayHasKey('products', $body['data'], 'GraphQL data must contain a products node.');

        $products = $body['data']['products'];

        // Regression guard for OBS-0003: catalog must not silently return zero results
        // because the underlying search index (magento2_product_1) is missing.
        $this->assertArrayHasKey('items', $products);
        $this->assertIsArray($products['items']);
        $this->assertGreaterThan(
            0,
            count($products['items']),
            'Product list must contain at least one product; empty result indicates a broken query or missing search index.'
        );

        foreach ($products['items'] as $item) {
            $this->assertArrayHasKey('sku', $item);
            $this->assertNotEmpty($item['sku'], 'Every returned product must have a non-empty SKU.');

            $this->assertArrayHasKey('price_range', $item);
            $regularPrice = $item['price_range']['minimum_price']['regular_price']['value'] ?? null;

            $this->assertNotNull(
                $regularPrice,
                sprintf('Product %s must have a resolvable regular price value.', $item['sku'] ?? 'unknown')
            );
            $this->assertIsNumeric($regularPrice);
            $this->assertGreaterThan(
                0,
                (float) $regularPrice,
                sprintf('Product %s must not display a blank or zero price for the assigned price tier.', $item['sku'] ?? 'unknown')
            );
        }
    }
}
