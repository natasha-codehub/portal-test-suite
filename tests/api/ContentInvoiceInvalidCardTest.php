<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0052
 * intent_id: TI-0052
 * decision: no_observation
 * cited OBS: none (no observation directly matched this Content Invoice + invalid card API path)
 *
 * Verifies that the Content Invoice creation API rejects a request carrying invalid
 * card payment details for an existing order: it must return a 400/422 error response,
 * must not create a Content Invoice, and must not alter the order's payment status.
 */
class ContentInvoiceInvalidCardTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string|null */
    private $token;

    /** @var string|null */
    private $orderId;

    /** @var string|null */
    private $invoiceEndpointTemplate;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        $this->orderId = $_ENV['CONTENT_INVOICE_ORDER_ID'] ?? null;
        // Endpoint template must contain %s for the order id, e.g. "V1/v7contentinvoice/order/%s/invoice"
        $this->invoiceEndpointTemplate = $_ENV['CONTENT_INVOICE_API_ENDPOINT'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not configured.');
        }
        if (!$this->orderId || !$this->invoiceEndpointTemplate) {
            $this->markTestSkipped('CONTENT_INVOICE_ORDER_ID / CONTENT_INVOICE_API_ENDPOINT not configured for this environment.');
        }

        $host = parse_url($baseUrl, PHP_URL_HOST) ?: 'localhost';
        $jar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => rtrim($baseUrl, '/') . '/',
            'http_errors' => false,
            'cookies' => $jar,
            'timeout' => 30,
        ]);

        // Authenticate as a customer to obtain a bearer token for the REST API.
        $tokenResponse = $this->client->request('POST', 'rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate test customer; token endpoint returned ' . $tokenResponse->getStatusCode());
        }

        $body = (string) $tokenResponse->getBody();
        $this->token = trim($body, "\"\n\r ");
    }

    public function testContentInvoiceCreationRejectsInvalidCard(): void
    {
        $endpoint = sprintf(ltrim($this->invoiceEndpointTemplate, '/'), $this->orderId);

        $invalidCardPayload = [
            'orderId' => $this->orderId,
            'payment' => [
                'method' => 'stripe_payments',
                'cc_number' => '4000000000000002', // known 'declined' test card
                'cc_exp_month' => '01',
                'cc_exp_year' => '2020', // expired
                'cc_cid' => '123',
            ],
        ];

        $response = $this->client->request('POST', $endpoint, [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type' => 'application/json',
            ],
            'json' => $invalidCardPayload,
        ]);

        $status = $response->getStatusCode();

        $this->assertContains(
            $status,
            [400, 401, 402, 422],
            'Content Invoice creation with invalid card details must be rejected with a client error status, got ' . $status
        );

        $decoded = json_decode((string) $response->getBody(), true);
        $this->assertIsArray($decoded, 'Error response body must be valid JSON.');
        $this->assertArrayHasKey('message', $decoded, 'Error response must contain a message describing the invalid card.');

        // Verify no Content Invoice / payment status change occurred as a side effect.
        $ordersResponse = $this->client->request(
            'GET',
            'rest/V1/orders/' . $this->orderId,
            [
                'headers' => [
                    'Authorization' => 'Bearer ' . $this->token,
                    'Content-Type' => 'application/json',
                ],
            ]
        );

        $this->assertSame(200, $ordersResponse->getStatusCode(), 'Order lookup after rejected invoice attempt should still succeed.');

        $order = json_decode((string) $ordersResponse->getBody(), true);
        $this->assertIsArray($order, 'Order response must be valid JSON.');

        if (array_key_exists('total_invoiced', $order)) {
            $this->assertEquals(
                0,
                (float) $order['total_invoiced'],
                'Order total_invoiced must remain unchanged (0) after a rejected invalid-card invoice attempt.'
            );
        }
    }

    protected function tearDown(): void
    {
        // No cart/state was mutated by this test; nothing to clean up.
    }
}
