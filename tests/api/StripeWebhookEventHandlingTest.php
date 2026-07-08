<?php
/**
 * rec_id: REC-0199
 * intent_id: TI-0199
 * decision: no_observation
 * cited OBS: none (matched_observations empty; OBS-0011/OBS-0005/OBS-0012 considered but ruled out as unrelated to inbound webhook dispatch)
 *
 * No direct source for the Stripe webhook controller/route was resolvable in the provided
 * portal files (only unrelated Mageplaza_Osc sources were returned for this feature area).
 * This test therefore asserts only the OBSERVABLE contract from the reconciled behavior:
 *  - every inbound webhook call (recognized or not) returns HTTP 200 to Stripe
 *  - a payment_intent.succeeded event results in the linked order having an invoice
 *    (standard Magento sales_invoice table) once resolvable
 *  - a payment_intent.payment_failed event does NOT result in an invoice / fulfillment
 *
 * The webhook path and signing secret are read from environment variables; the test
 * skips cleanly (never fails on missing infra) when they are not configured.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class StripeWebhookEventHandlingTest extends TestCase
{
    private const FIXED_TIMESTAMP = 1750000000; // deterministic, avoids time()

    /** @var Client */
    private $client;

    /** @var string|null */
    private $baseUrl;

    /** @var string|null */
    private $webhookPath;

    /** @var string|null */
    private $webhookSecret;

    /** @var \PDO|null */
    private $pdo;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->webhookPath = $_ENV['STRIPE_WEBHOOK_PATH'] ?? null;
        $this->webhookSecret = $_ENV['STRIPE_WEBHOOK_SECRET'] ?? null;

        if (!$this->baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }
        if (!$this->webhookPath) {
            $this->markTestSkipped('STRIPE_WEBHOOK_PATH not set; Stripe webhook route unknown for this environment.');
        }
        if (!$this->webhookSecret) {
            $this->markTestSkipped('STRIPE_WEBHOOK_SECRET not set; cannot sign webhook payload for authenticated delivery.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/'),
            'http_errors' => false,
            'allow_redirects' => false,
        ]);

        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $dbUser = $_ENV['TEST_DB_USER'] ?? null;
        $dbPass = $_ENV['TEST_DB_PASS'] ?? null;

        if ($host && $dbName && $dbUser !== null) {
            try {
                $this->pdo = new \PDO(
                    "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                    $dbUser,
                    $dbPass
                );
                $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            } catch (\Throwable $e) {
                $this->pdo = null;
            }
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    private function buildEventPayload(string $eventType, string $paymentIntentId = 'pi_test_placeholder'): array
    {
        return [
            'id' => 'evt_test_' . str_replace('.', '_', $eventType),
            'type' => $eventType,
            'data' => [
                'object' => [
                    'id' => $paymentIntentId,
                    'amount' => 22759, // Invoice Total $227.59 in cents
                    'currency' => 'usd',
                    'metadata' => [
                        'portalOrderNumber' => 'STG012303951',
                        'invoiceNumber' => 'WIN05801353go',
                        'navCustomerNumber' => 'C086556',
                        'portalCustomerId' => '0',
                        'orderType' => 'CONTENT',
                    ],
                ],
            ],
        ];
    }

    private function sendWebhook(array $event): \Psr\Http\Message\ResponseInterface
    {
        $payload = json_encode($event);
        $signedPayload = self::FIXED_TIMESTAMP . '.' . $payload;
        $signature = hash_hmac('sha256', $signedPayload, $this->webhookSecret);
        $stripeSignatureHeader = 't=' . self::FIXED_TIMESTAMP . ',v1=' . $signature;

        return $this->client->request('POST', $this->webhookPath, [
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => $stripeSignatureHeader,
            ],
            'body' => $payload,
        ]);
    }

    private function findOrderEntityId(string $incrementId): ?string
    {
        if (!$this->pdo) {
            return null;
        }
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $stmt = $this->pdo->prepare(
            "SELECT entity_id, status, state FROM {$prefix}sales_order WHERE increment_id = :incrementId LIMIT 1"
        );
        $stmt->execute(['incrementId' => $incrementId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ? $row['entity_id'] : null;
    }

    private function orderHasInvoice(string $orderEntityId): bool
    {
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS cnt FROM {$prefix}sales_invoice WHERE order_id = :orderId"
        );
        $stmt->execute(['orderId' => $orderEntityId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row && (int) $row['cnt'] > 0;
    }

    private function orderStatus(string $orderEntityId): array
    {
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $stmt = $this->pdo->prepare(
            "SELECT status, state FROM {$prefix}sales_order WHERE entity_id = :orderId LIMIT 1"
        );
        $stmt->execute(['orderId' => $orderEntityId]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: ['status' => null, 'state' => null];
    }

    public function testPaymentIntentSucceededReturnsHttp200AndMarksOrderInvoiced(): void
    {
        $event = $this->buildEventPayload('payment_intent.succeeded', 'pi_test_succeeded');
        $response = $this->sendWebhook($event);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Stripe webhook endpoint must return HTTP 200 for payment_intent.succeeded to prevent Stripe retries.'
        );

        if (!$this->pdo) {
            $this->markTestSkipped('DB credentials not set; cannot verify order/invoice linkage beyond HTTP 200.');
        }

        $orderEntityId = $this->findOrderEntityId('STG012303951');
        if ($orderEntityId === null) {
            $this->markTestSkipped('No matching sales_order row for portalOrderNumber STG012303951 in this environment.');
        }

        $this->assertTrue(
            $this->orderHasInvoice($orderEntityId),
            'Order linked to payment_intent.succeeded webhook must have an associated sales_invoice row marking it paid.'
        );
    }

    public function testPaymentIntentPaymentFailedReturnsHttp200AndDoesNotInvoiceOrFulfill(): void
    {
        $event = $this->buildEventPayload('payment_intent.payment_failed', '');
        $response = $this->sendWebhook($event);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Stripe webhook endpoint must return HTTP 200 for payment_intent.payment_failed to prevent Stripe retries, even with an empty paymentIntentId.'
        );

        if (!$this->pdo) {
            $this->markTestSkipped('DB credentials not set; cannot verify order status beyond HTTP 200.');
        }

        $orderEntityId = $this->findOrderEntityId('STG012303951');
        if ($orderEntityId === null) {
            $this->markTestSkipped('No matching sales_order row for portalOrderNumber STG012303951 in this environment.');
        }

        $status = $this->orderStatus($orderEntityId);
        $this->assertNotContains(
            $status['status'],
            ['complete', 'processing', 'shipped'],
            'Order must be flagged with a failure status (not a fulfilled/processing status) after payment_intent.payment_failed.'
        );
        $this->assertFalse(
            $this->orderHasInvoice($orderEntityId),
            'No fulfillment (invoice) should be created when the linked payment_intent has failed.'
        );
    }

    public function testUnrecognizedEventTypeIsIgnoredGracefullyWithHttp200(): void
    {
        $event = $this->buildEventPayload('charge.dispute.funds_reinstated', 'pi_test_unrecognized');
        $response = $this->sendWebhook($event);

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Unrecognized/irrelevant Stripe event types must be ignored gracefully and still return HTTP 200.'
        );

        $body = (string) $response->getBody();
        $this->assertStringNotContainsStringIgnoringCase(
            'exception',
            $body,
            'Response body for an unrecognized event type must not surface an unhandled server exception.'
        );
    }
}
