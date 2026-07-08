<?php

/**
 * rec_id: REC-0198
 * intent_id: TI-0198
 * decision: no_observation
 * cited OBS ids: (none - no matched observations for this behavior)
 *
 * This test exercises the Stripe webhook ingest endpoint directly over HTTP.
 * No portal-specific Stripe webhook controller/class was resolvable from the
 * provided source set (only unrelated Mageplaza_Osc files were supplied), so
 * assertions are scoped to the observable HTTP contract described in the
 * originating test intent (TI-0198): HMAC-signed events for each supported
 * Stripe event type are accepted (HTTP 200) and improperly signed requests
 * are rejected (HTTP 4xx, never a 500).
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class StripeWebhookEventProcessingTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $webhookSecret;

    /** @var string */
    private $webhookPath = '/rest/V1/stripe/webhooks';

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $this->webhookSecret = $_ENV['STRIPE_WEBHOOK_SECRET'] ?? null;

        if (empty($baseUrl)) {
            $this->markTestSkipped('MAGENTO_BASE_URL is not set.');
        }

        if (empty($this->webhookSecret)) {
            $this->markTestSkipped('STRIPE_WEBHOOK_SECRET is not set; cannot construct valid Stripe-Signature header.');
        }

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/'),
            'http_errors' => false,
            'timeout' => 15,
        ]);
    }

    /**
     * Builds a Stripe-style signed webhook request signature header.
     *
     * @param string $payload
     * @param int    $timestamp fixed (non-volatile) timestamp for deterministic assertions
     * @return string
     */
    private function buildSignatureHeader(string $payload, int $timestamp): string
    {
        $signedPayload = $timestamp . '.' . $payload;
        $signature = hash_hmac('sha256', $signedPayload, $this->webhookSecret);

        return sprintf('t=%d,v1=%s', $timestamp, $signature);
    }

    private function buildEventPayload(string $eventType, string $eventId): string
    {
        $event = [
            'id' => $eventId,
            'object' => 'event',
            'type' => $eventType,
            'livemode' => false,
            'data' => [
                'object' => [
                    'id' => 'pi_test_' . str_replace('.', '_', $eventType),
                    'object' => 'payment_intent',
                    'status' => 'succeeded',
                ],
            ],
        ];

        return json_encode($event);
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function supportedEventTypesProvider(): array
    {
        return [
            ['payment_intent.succeeded', 'evt_test_pi_succeeded'],
            ['payment_intent.payment_failed', 'evt_test_pi_failed'],
            ['charge.refunded', 'evt_test_charge_refunded'],
            ['charge.dispute.created', 'evt_test_charge_dispute_created'],
        ];
    }

    /**
     * @dataProvider supportedEventTypesProvider
     */
    public function testSupportedStripeEventTypesAreAcceptedWithValidSignature(string $eventType, string $eventId): void
    {
        // Fixed timestamp keeps this test deterministic (no time()/rand() in assertions).
        $fixedTimestamp = 1700000000;
        $payload = $this->buildEventPayload($eventType, $eventId);
        $signatureHeader = $this->buildSignatureHeader($payload, $fixedTimestamp);

        $response = $this->client->post($this->webhookPath, [
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => $signatureHeader,
            ],
            'body' => $payload,
        ]);

        $status = $response->getStatusCode();

        self::assertNotEquals(
            404,
            $status,
            sprintf(
                'Webhook endpoint %s was not found; expected event type %s to be routable.',
                $this->webhookPath,
                $eventType
            )
        );

        self::assertLessThan(
            500,
            $status,
            sprintf(
                'Webhook endpoint returned a server error (%d) for signed event type %s; expected clean processing.',
                $status,
                $eventType
            )
        );

        self::assertContains(
            $status,
            [200, 201, 202],
            sprintf(
                'Expected a successful acceptance status for correctly HMAC-signed event %s, got %d.',
                $eventType,
                $status
            )
        );
    }

    public function testWebhookRejectsRequestWithInvalidSignature(): void
    {
        $fixedTimestamp = 1700000000;
        $payload = $this->buildEventPayload('payment_intent.succeeded', 'evt_test_invalid_sig');

        // Tamper with the signature so HMAC validation must fail.
        $tamperedSignature = sprintf('t=%d,v1=%s', $fixedTimestamp, str_repeat('0', 64));

        $response = $this->client->post($this->webhookPath, [
            'headers' => [
                'Content-Type' => 'application/json',
                'Stripe-Signature' => $tamperedSignature,
            ],
            'body' => $payload,
        ]);

        $status = $response->getStatusCode();

        self::assertLessThan(
            500,
            $status,
            sprintf('Invalid-signature request caused a server error (%d) instead of a clean rejection.', $status)
        );

        self::assertContains(
            $status,
            [400, 401, 403],
            sprintf('Expected the webhook endpoint to reject an invalid Stripe-Signature with a 4xx status, got %d.', $status)
        );
    }

    public function testWebhookRejectsRequestWithMissingSignatureHeader(): void
    {
        $payload = $this->buildEventPayload('charge.refunded', 'evt_test_missing_sig');

        $response = $this->client->post($this->webhookPath, [
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body' => $payload,
        ]);

        $status = $response->getStatusCode();

        self::assertLessThan(
            500,
            $status,
            sprintf('Missing-signature request caused a server error (%d) instead of a clean rejection.', $status)
        );

        self::assertContains(
            $status,
            [400, 401, 403],
            sprintf('Expected the webhook endpoint to reject a request with no Stripe-Signature header, got %d.', $status)
        );
    }

    protected function tearDown(): void
    {
        // No portal state mutated by this test suite (webhook payloads target
        // synthetic Stripe object ids); nothing to clean up.
    }
}
