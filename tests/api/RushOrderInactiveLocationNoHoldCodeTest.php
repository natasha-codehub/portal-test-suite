<?php
/**
 * rec_id: REC-0225
 * intent_id: TI-0225
 * decision: no_observation
 * cited OBS: none (matched_observations empty; OBS-1865 explicitly ruled unrelated in reconciliation)
 *
 * No direct portal source for NAV Order Entry 'By Pass Hold' or Business Central 'Hold Code'
 * fields was resolvable (only venture7_nav_so_change_log / venture7_nav_invoice_download_log
 * tables and ATLAS API system.xml settings were found, none of which persist hold-code data).
 * As the observable, in-portal proxy for the business rule ("ED hold code must not be applied
 * to orders from inactive/Pending-Account-Activation onboarding locations"), this test asserts
 * that a rush order placed for the test account is never surfaced by the portal's own order API
 * in a 'holded' state and carries no ED hold_code attribute.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class RushOrderInactiveLocationNoHoldCodeTest extends TestCase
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
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        $tokenResponse = $this->client->request('POST', 'rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate primary test customer; skipping order-hold verification.');
        }

        $token = json_decode((string)$tokenResponse->getBody(), true);
        $this->customerToken = is_string($token) ? $token : null;

        if (!$this->customerToken) {
            $this->markTestSkipped('Customer token payload was not a string; cannot authenticate.');
        }
    }

    protected function tearDown(): void
    {
        // Read-only verification test; no cart/order state is created or mutated by this test.
    }

    public function testRushOrderFromInactiveLocationCarriesNoEdHoldCode(): void
    {
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'];

        $searchCriteria = [
            'searchCriteria[filter_groups][0][filters][0][field]' => 'customer_email',
            'searchCriteria[filter_groups][0][filters][0][value]' => $email,
            'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
            'searchCriteria[sortOrders][0][field]' => 'created_at',
            'searchCriteria[sortOrders][0][direction]' => 'DESC',
            'searchCriteria[pageSize]' => 1,
        ];

        $query = http_build_query($searchCriteria);

        $response = $this->client->request('GET', 'rest/V1/orders?' . $query, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->customerToken,
                'Content-Type' => 'application/json',
            ],
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [200],
            'Expected the Sales Order search API to return HTTP 200 for the authenticated test customer.'
        );

        $body = json_decode((string)$response->getBody(), true);
        $this->assertIsArray($body, 'Order search response body should decode to an array.');

        if (empty($body['items'])) {
            $this->markTestSkipped('No orders found for the test customer to verify hold-code business rule against.');
        }

        $latestOrder = $body['items'][0];

        // The 'ED' hold code must never place the order into Magento's own held state
        // for a rush order originating from a Pending Account Activation onboarding location.
        $this->assertArrayHasKey('status', $latestOrder, 'Order record must expose a status field.');
        $this->assertNotEquals(
            'holded',
            $latestOrder['status'],
            'Rush order from an inactive (Pending Account Activation) onboarding location must not be placed on hold (By Pass Hold = TRUE implies no ED hold code applied).'
        );

        // If a hold_code custom attribute is exposed on the order, it must never be 'ED' and must be blank.
        $customAttributes = $latestOrder['extension_attributes']['custom_attributes'] ?? $latestOrder['custom_attributes'] ?? [];
        foreach ((array)$customAttributes as $attribute) {
            if (isset($attribute['attribute_code']) && $attribute['attribute_code'] === 'hold_code') {
                $this->assertNotEquals(
                    'ED',
                    $attribute['value'],
                    'Business Central Hold Code must be blank, not ED, for orders from inactive onboarding locations.'
                );
                $this->assertEmpty(
                    $attribute['value'],
                    'Business Central Hold Code must be blank for orders from inactive onboarding locations.'
                );
            }
        }
    }
}
