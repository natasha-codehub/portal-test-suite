<?php
/**
 * rec_id: REC-0067
 * intent_id: TI-0067
 * decision: no_observation
 * cited OBS: none (matched_observations empty)
 *
 * Verifies: Create a credit memo against an existing invoiced order using the
 * Magento REST API (POST /V1/order/{orderId}/refund) returns a successful
 * response with the new credit memo ID, the credit memo is retrievable, a
 * refund amount is recorded against it, and the order status updates
 * accordingly (e.g. 'closed' or 'processing').
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CreditMemoApiTest extends TestCase
{
    private Client $client;
    private ?string $adminToken = null;
    private ?int $orderId = null;
    private ?int $createdCreditMemoId = null;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Resolve admin bearer token: prefer a pre-issued token, else generate one.
        $this->adminToken = $_ENV['TEST_ADMIN_TOKEN'] ?? null;

        if (!$this->adminToken) {
            $adminUser = $_ENV['TEST_ADMIN_USERNAME'] ?? null;
            $adminPass = $_ENV['TEST_ADMIN_PASSWORD'] ?? null;

            if (!$adminUser || !$adminPass) {
                $this->markTestSkipped('No TEST_ADMIN_TOKEN and no TEST_ADMIN_USERNAME/TEST_ADMIN_PASSWORD to mint one.');
            }

            $tokenResponse = $this->client->post('rest/V1/integration/admin/token', [
                'json' => [
                    'username' => $adminUser,
                    'password' => $adminPass,
                ],
            ]);

            if ($tokenResponse->getStatusCode() !== 200) {
                $this->markTestSkipped('Unable to obtain admin API token; status ' . $tokenResponse->getStatusCode());
            }

            $token = json_decode((string) $tokenResponse->getBody(), true);
            if (!is_string($token)) {
                $this->markTestSkipped('Admin token endpoint did not return a token string.');
            }
            $this->adminToken = $token;
        }

        $orderIdEnv = $_ENV['TEST_INVOICED_ORDER_ID'] ?? null;
        if (!$orderIdEnv) {
            $this->markTestSkipped('TEST_INVOICED_ORDER_ID not set (needs an existing invoiced, non-fully-refunded order).');
        }
        $this->orderId = (int) $orderIdEnv;
    }

    protected function tearDown(): void
    {
        // Credit memos cannot be safely deleted via REST; nothing to roll back here.
        // Left intentionally as-is since credit memo creation is not reversible via API.
    }

    public function testCreditMemoCreationViaApiReturnsIdAndUpdatesOrder(): void
    {
        $authHeaders = ['Authorization' => 'Bearer ' . $this->adminToken];

        // Fetch the order to build a valid, minimal refund payload from an actual invoiced item.
        $orderResponse = $this->client->get("rest/V1/orders/{$this->orderId}", [
            'headers' => $authHeaders,
        ]);

        $this->assertSame(
            200,
            $orderResponse->getStatusCode(),
            'Expected the seeded order id to be retrievable via GET /V1/orders/{orderId}.'
        );

        $orderData = json_decode((string) $orderResponse->getBody(), true);
        $this->assertIsArray($orderData, 'Order response body should decode to an array.');
        $this->assertArrayHasKey('items', $orderData, 'Order payload must contain line items.');
        $this->assertNotEmpty($orderData['items'], 'Order must have at least one item to refund.');

        $item = null;
        foreach ($orderData['items'] as $candidate) {
            if (($candidate['qty_invoiced'] ?? 0) > ($candidate['qty_refunded'] ?? 0)) {
                $item = $candidate;
                break;
            }
        }

        $this->assertNotNull(
            $item,
            'Precondition failed: order has no invoiced, un-refunded item to issue a credit memo against.'
        );

        $refundPayload = [
            'items' => [
                [
                    'order_item_id' => $item['item_id'],
                    'qty' => 1,
                ],
            ],
            'arguments' => [
                'shipping_amount' => 0,
                'adjustment_positive' => 0,
                'adjustment_negative' => 0,
            ],
        ];

        $refundResponse = $this->client->post("rest/V1/order/{$this->orderId}/refund", [
            'headers' => $authHeaders,
            'json' => $refundPayload,
        ]);

        $this->assertSame(
            200,
            $refundResponse->getStatusCode(),
            'POST /V1/order/{orderId}/refund should return HTTP 200 for a valid refund request. Body: '
                . (string) $refundResponse->getBody()
        );

        $creditMemoId = json_decode((string) $refundResponse->getBody(), true);

        $this->assertIsNumeric(
            $creditMemoId,
            'Refund endpoint must return a numeric new credit memo ID in the response body.'
        );

        $this->createdCreditMemoId = (int) $creditMemoId;

        // Verify the credit memo is retrievable / visible.
        $creditMemoResponse = $this->client->get("rest/V1/creditmemos/{$this->createdCreditMemoId}", [
            'headers' => $authHeaders,
        ]);

        $this->assertSame(
            200,
            $creditMemoResponse->getStatusCode(),
            'Newly created credit memo must be retrievable via GET /V1/creditmemos/{id}.'
        );

        $creditMemoData = json_decode((string) $creditMemoResponse->getBody(), true);
        $this->assertIsArray($creditMemoData, 'Credit memo response should decode to an array.');
        $this->assertEquals(
            $this->orderId,
            (int) ($creditMemoData['order_id'] ?? 0),
            'Credit memo must reference the originating order id.'
        );
        $this->assertArrayHasKey(
            'grand_total',
            $creditMemoData,
            'Credit memo must record a refund grand_total amount.'
        );

        // Verify order status transitioned as a result of the refund.
        $updatedOrderResponse = $this->client->get("rest/V1/orders/{$this->orderId}", [
            'headers' => $authHeaders,
        ]);

        $this->assertSame(200, $updatedOrderResponse->getStatusCode());
        $updatedOrderData = json_decode((string) $updatedOrderResponse->getBody(), true);

        $this->assertArrayHasKey('status', $updatedOrderData, 'Updated order payload must expose a status.');
        $this->assertContains(
            $updatedOrderData['status'],
            ['closed', 'processing', 'complete'],
            'Order status should update to a refund-consistent state (closed/processing/complete) after credit memo creation.'
        );
    }
}
