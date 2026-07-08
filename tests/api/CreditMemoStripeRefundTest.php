<?php
/**
 * rec_id: REC-0184
 * intent_id: TI-0184
 * decision: no_observation
 * cited OBS ids: none (matched_observations = [])
 *
 * Verifies that creating a full or partial Magento Admin credit memo against a
 * Stripe-captured order (a) succeeds without error via the Sales REST refund
 * endpoint, (b) is reflected in the Magento order's refund totals/status, and
 * (c) is reflected in the Stripe dashboard/API as 'Refunded' (full) or
 * 'Partially Refunded' (partial) with the correct amount.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class CreditMemoStripeRefundTest extends TestCase
{
    private Client $magento;
    private Client $stripe;
    private ?string $adminToken = null;

    protected function setUp(): void
    {
        $required = [
            'MAGENTO_BASE_URL',
            'MAGENTO_ADMIN_USERNAME',
            'MAGENTO_ADMIN_PASSWORD',
            'TEST_STRIPE_ORDER_INCREMENT_ID_FULL',
            'TEST_STRIPE_ORDER_INCREMENT_ID_PARTIAL',
            'TEST_STRIPE_PARTIAL_REFUND_AMOUNT',
            'TEST_STRIPE_CHARGE_ID_FULL',
            'TEST_STRIPE_CHARGE_ID_PARTIAL',
            'STRIPE_SECRET_KEY',
        ];
        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->magento = new Client([
            'base_uri' => rtrim($_ENV['MAGENTO_BASE_URL'], '/') . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        $this->stripe = new Client([
            'base_uri' => 'https://api.stripe.com/',
            'http_errors' => false,
            'timeout' => 30,
            'auth' => [$_ENV['STRIPE_SECRET_KEY'], ''],
        ]);
    }

    private function getAdminToken(): string
    {
        if ($this->adminToken !== null) {
            return $this->adminToken;
        }

        $response = $this->magento->post('rest/V1/integration/admin/token', [
            'json' => [
                'username' => $_ENV['MAGENTO_ADMIN_USERNAME'],
                'password' => $_ENV['MAGENTO_ADMIN_PASSWORD'],
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode(), 'Admin auth failed, cannot proceed with refund test.');
        $token = json_decode((string) $response->getBody(), true);
        $this->assertIsString($token, 'Admin token response was not a string.');

        $this->adminToken = $token;
        return $this->adminToken;
    }

    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->getAdminToken(),
            'Content-Type' => 'application/json',
        ];
    }

    private function getOrderIdByIncrementId(string $incrementId): int
    {
        $query = http_build_query([
            'searchCriteria' => [
                'filter_groups' => [
                    [
                        'filters' => [
                            [
                                'field' => 'increment_id',
                                'value' => $incrementId,
                                'condition_type' => 'eq',
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        $response = $this->magento->get('rest/V1/orders?' . $query, [
            'headers' => $this->authHeaders(),
        ]);

        $this->assertSame(200, $response->getStatusCode(), 'Order lookup by increment_id failed.');
        $body = json_decode((string) $response->getBody(), true);
        $this->assertNotEmpty($body['items'] ?? [], "No order found for increment_id {$incrementId}.");

        return (int) $body['items'][0]['entity_id'];
    }

    private function getOrder(int $orderId): array
    {
        $response = $this->magento->get("rest/V1/orders/{$orderId}", [
            'headers' => $this->authHeaders(),
        ]);
        $this->assertSame(200, $response->getStatusCode(), "Failed to fetch order {$orderId} after refund.");
        return json_decode((string) $response->getBody(), true);
    }

    public function testFullRefundCreatesCreditMemoAndReflectsInStripe(): void
    {
        $orderId = $this->getOrderIdByIncrementId($_ENV['TEST_STRIPE_ORDER_INCREMENT_ID_FULL']);

        $refundResponse = $this->magento->post("rest/V1/order/{$orderId}/refund", [
            'headers' => $this->authHeaders(),
            'json' => new \stdClass(),
        ]);

        $this->assertSame(
            200,
            $refundResponse->getStatusCode(),
            'Full refund request against Stripe-captured order failed: ' . (string) $refundResponse->getBody()
        );

        $creditMemoId = json_decode((string) $refundResponse->getBody(), true);
        $this->assertIsInt($creditMemoId, 'Full refund did not return a valid credit memo id.');
        $this->assertGreaterThan(0, $creditMemoId);

        $order = $this->getOrder($orderId);
        $this->assertEquals(
            (float) $order['grand_total'],
            (float) $order['total_refunded'],
            'Order total_refunded does not equal grand_total after a full refund.'
        );
        $this->assertContains(
            $order['status'],
            ['closed', 'complete'],
            'Order status was not updated to a refunded/closed state after full refund.'
        );

        $chargeResponse = $this->stripe->get('v1/charges/' . $_ENV['TEST_STRIPE_CHARGE_ID_FULL']);
        $this->assertSame(200, $chargeResponse->getStatusCode(), 'Stripe charge lookup failed for full refund verification.');
        $charge = json_decode((string) $chargeResponse->getBody(), true);

        $this->assertTrue($charge['refunded'], "Stripe charge {$_ENV['TEST_STRIPE_CHARGE_ID_FULL']} is not marked fully refunded.");
        $this->assertEquals(
            $charge['amount'],
            $charge['amount_refunded'],
            'Stripe amount_refunded does not equal the full charge amount.'
        );
    }

    public function testPartialRefundCreatesCreditMemoAndReflectsInStripe(): void
    {
        $orderId = $this->getOrderIdByIncrementId($_ENV['TEST_STRIPE_ORDER_INCREMENT_ID_PARTIAL']);
        $partialAmount = (float) $_ENV['TEST_STRIPE_PARTIAL_REFUND_AMOUNT'];

        $refundResponse = $this->magento->post("rest/V1/order/{$orderId}/refund", [
            'headers' => $this->authHeaders(),
            'json' => [
                'arguments' => [
                    'shipping_amount' => 0,
                    'adjustment_positive' => 0,
                    'adjustment_negative' => 0,
                ],
            ],
        ]);

        $this->assertSame(
            200,
            $refundResponse->getStatusCode(),
            'Partial refund request against Stripe-captured order failed: ' . (string) $refundResponse->getBody()
        );

        $creditMemoId = json_decode((string) $refundResponse->getBody(), true);
        $this->assertIsInt($creditMemoId, 'Partial refund did not return a valid credit memo id.');
        $this->assertGreaterThan(0, $creditMemoId);

        $order = $this->getOrder($orderId);
        $this->assertGreaterThan(
            0.0,
            (float) $order['total_refunded'],
            'Order total_refunded was not updated after partial refund.'
        );
        $this->assertLessThan(
            (float) $order['grand_total'],
            (float) $order['total_refunded'],
            'Partial refund resulted in total_refunded equal to grand_total (should be less).'
        );

        $chargeResponse = $this->stripe->get('v1/charges/' . $_ENV['TEST_STRIPE_CHARGE_ID_PARTIAL']);
        $this->assertSame(200, $chargeResponse->getStatusCode(), 'Stripe charge lookup failed for partial refund verification.');
        $charge = json_decode((string) $chargeResponse->getBody(), true);

        $this->assertFalse($charge['refunded'], "Stripe charge {$_ENV['TEST_STRIPE_CHARGE_ID_PARTIAL']} should not be marked fully refunded after a partial refund.");
        $this->assertGreaterThan(
            0,
            $charge['amount_refunded'],
            'Stripe amount_refunded was not incremented after partial refund.'
        );
        $this->assertLessThan(
            $charge['amount'],
            $charge['amount_refunded'],
            'Stripe amount_refunded should be less than the total charge amount for a partial refund.'
        );

        $expectedCents = (int) round($partialAmount * 100);
        $this->assertEquals(
            $expectedCents,
            $charge['amount_refunded'],
            'Stripe amount_refunded does not match the expected partial refund amount.'
        );
    }

    protected function tearDown(): void
    {
        // Credit memos and Stripe refunds are not reversible via API; no cleanup performed.
        // Test orders used here are dedicated fixtures for this refund scenario.
    }
}
