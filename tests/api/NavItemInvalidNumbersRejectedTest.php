<?php
declare(strict_types=1);

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0085
 * intent_id: TI-0085
 * decision: no_observation
 * cited OBS ids: (none matched - OBS-1865 considered and excluded as unrelated "ACR" sync log)
 *
 * Asserts the reconciled expected behavior: a product/item submission carrying an invalid
 * NAV item number and an invalid BP item number is rejected as a blocking validation failure,
 * even though the SKU and description supplied are otherwise correctly formed, and the item
 * is never created in Magento (and therefore never reaches the downstream NAV/BP system).
 *
 * No Venture7 source file for the actual NAV/BP item-number validation controller was
 * resolvable in the provided portal source (only SO-number change logging and invoice
 * download logging modules were available), so this test asserts the observable outcome
 * through Magento's core product REST API rather than a fabricated internal class/route.
 */
class NavItemInvalidNumbersRejectedTest extends TestCase
{
    private Client $client;
    private ?string $adminToken = null;
    private string $testSku = 'QA-NAV-0085-TEST-SKU';

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
        }

        $jar = CookieJar::fromArray([], parse_url($baseUrl, PHP_URL_HOST) ?: 'localhost');

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'cookies' => $jar,
            'timeout' => 30,
        ]);

        // Attempt to obtain an admin REST token using the provided primary test credentials.
        // If these credentials do not have admin API access, the token request will fail and
        // the test is skipped rather than reported as a false failure.
        $tokenResponse = $this->client->request('POST', 'rest/V1/integration/admin/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not obtain an admin token with the provided TEST_PRIMARY_USER credentials; cannot exercise the item creation API.');
        }

        $body = (string) $tokenResponse->getBody();
        $decoded = json_decode($body, true);

        if (!is_string($decoded) || $decoded === '') {
            $this->markTestSkipped('Admin token response did not contain a usable token.');
        }

        $this->adminToken = $decoded;
    }

    protected function tearDown(): void
    {
        // Defensive cleanup: if the invalid submission was NOT correctly blocked and the
        // product ended up being created, remove it so the environment stays clean.
        if ($this->adminToken !== null) {
            $this->client->request('DELETE', 'rest/V1/products/' . rawurlencode($this->testSku), [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->adminToken,
                ],
            ]);
        }
    }

    public function testInvalidNavAndBpItemNumbersBlockProductCreation(): void
    {
        // Precondition: confirm the SKU we are about to submit does not already exist,
        // so we can unambiguously assert non-creation after the rejected submission.
        $precheck = $this->client->request('GET', 'rest/V1/products/' . rawurlencode($this->testSku), [
            'headers' => ['Authorization' => 'Bearer ' . $this->adminToken],
        ]);

        if ($precheck->getStatusCode() === 200) {
            $this->markTestSkipped('Test SKU already exists in the catalog; cannot validate non-creation semantics.');
        }

        // Submit a new product/item with:
        //  - a correctly formatted SKU (does not previously exist)
        //  - a correct/valid description
        //  - an INVALID/non-existent NAV item number
        //  - an INVALID/non-existent BP item number
        $createResponse = $this->client->request('POST', 'rest/V1/products', [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->adminToken,
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'product' => [
                    'sku' => $this->testSku,
                    'name' => 'QA NAV/BP Invalid Item Numbers Test Product',
                    'price' => 1.00,
                    'status' => 1,
                    'visibility' => 4,
                    'type_id' => 'simple',
                    'attribute_set_id' => 4,
                    'custom_attributes' => [
                        ['attribute_code' => 'description', 'value' => 'Correct, valid product description for QA-0085.'],
                        ['attribute_code' => 'nav_item_number', 'value' => 'NAV-DOES-NOT-EXIST-0085'],
                        ['attribute_code' => 'bp_item_number', 'value' => 'BP-DOES-NOT-EXIST-0085'],
                    ],
                ],
            ],
        ]);

        $createStatus = $createResponse->getStatusCode();

        self::assertNotEquals(
            200,
            $createStatus,
            'Submission with an invalid NAV item number and invalid BP item number must be rejected (non-200) even though the SKU and description are correctly supplied.'
        );
        self::assertContains(
            $createStatus,
            [400, 401, 403, 422],
            'Expected a blocking client-side validation error status for invalid NAV/BP item numbers, got HTTP ' . $createStatus
        );

        // Confirm the product/item record was NOT created in Magento as a result of the
        // rejected submission (and therefore could never have been synced downstream to NAV/BP).
        $postCheck = $this->client->request('GET', 'rest/V1/products/' . rawurlencode($this->testSku), [
            'headers' => ['Authorization' => 'Bearer ' . $this->adminToken],
        ]);

        self::assertEquals(
            404,
            $postCheck->getStatusCode(),
            'The product/item record must not exist in Magento after a submission with invalid NAV and BP item numbers was rejected.'
        );
    }
}
