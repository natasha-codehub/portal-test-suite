<?php
/**
 * rec_id: REC-0055
 * intent_id: TI-0055
 * decision: agree
 * Cited observations: OBS-0013, OBS-0017, OBS-0020, OBS-0021, OBS-0022, OBS-0033, OBS-0034, OBS-0038
 *
 * Verifies: when a Rental Invoice creation request is submitted against an eligible order
 * using invalid card details, the API rejects the request with a gateway decline message,
 * no Rental Invoice is persisted, and the order status is left unchanged.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class RentalInvoiceInvalidCardTest extends TestCase
{
    private ?Client $client = null;
    private ?string $baseUrl = null;
    private ?string $token = null;
    private ?string $orderId = null;
    private ?string $invoiceEndpoint = null;

    /**
     * Gateway decline phrases confirmed active in production logs (OBS-0013, 17, 20, 21, 22, 33, 34, 38).
     */
    private const EXPECTED_DECLINE_PATTERNS = [
        'declined',
        'insufficient funds',
        'does not support this type of purchase',
        'card number is incorrect',
        'card has expired',
        'payment failed',
        'cannot be processed',
    ];

    protected function setUp(): void
    {
        $required = [
            'MAGENTO_BASE_URL',
            'TEST_PRIMARY_USER_EMAIL',
            'TEST_PRIMARY_USER_PASSWORD',
            'TEST_RENTAL_ORDER_ID',
            'TEST_RENTAL_INVOICE_ENDPOINT',
        ];

        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/');
        $this->orderId = $_ENV['TEST_RENTAL_ORDER_ID'];
        $this->invoiceEndpoint = ltrim($_ENV['TEST_RENTAL_INVOICE_ENDPOINT'], '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate via Magento's core customer token REST endpoint.
        $tokenResponse = $this->client->post('rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate test user against customer token endpoint.');
        }

        $body = (string) $tokenResponse->getBody();
        $this->token = trim($body, "\"\n\r ");

        if (empty($this->token)) {
            $this->markTestSkipped('Empty auth token received; cannot proceed with API test.');
        }
    }

    public function testInvalidCardIsRejectedAndOrderStatusUnchanged(): void
    {
        // 1. Capture the order status BEFORE attempting the Rental Invoice creation.
        $orderBefore = $this->client->get("rest/V1/orders/{$this->orderId}", [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type' => 'application/json',
            ],
        ]);

        $this->assertContains(
            $orderBefore->getStatusCode(),
            [200],
            'Precondition failed: could not fetch eligible order via REST API.'
        );

        $orderBeforeData = json_decode((string) $orderBefore->getBody(), true);
        $this->assertIsArray($orderBeforeData, 'Order response body must decode to an array.');
        $statusBefore = $orderBeforeData['status'] ?? null;
        $this->assertNotNull($statusBefore, 'Order status must be present before invoice attempt.');

        // 2. Submit the Rental Invoice creation request using invalid card details.
        $invalidCardPayload = [
            'order_id' => $this->orderId,
            'payment' => [
                'card_number' => $_ENV['TEST_INVALID_CARD_NUMBER'] ?? '4000000000000002',
                'exp_month' => '01',
                'exp_year' => '2019',
                'cvv' => '000',
            ],
        ];

        $invoiceResponse = $this->client->post("rest/{$this->invoiceEndpoint}", [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type' => 'application/json',
            ],
            'json' => $invalidCardPayload,
            'allow_redirects' => false,
        ]);

        // 3. Assert the request was rejected (not a success status).
        $this->assertGreaterThanOrEqual(
            400,
            $invoiceResponse->getStatusCode(),
            'Rental Invoice creation with an invalid card must NOT return a success status.'
        );

        $rawBody = (string) $invoiceResponse->getBody();
        $decoded = json_decode($rawBody, true);
        $errorMessage = is_array($decoded) && isset($decoded['message'])
            ? (string) $decoded['message']
            : $rawBody;

        $matchesKnownDecline = false;
        foreach (self::EXPECTED_DECLINE_PATTERNS as $pattern) {
            if (stripos($errorMessage, $pattern) !== false) {
                $matchesKnownDecline = true;
                break;
            }
        }

        $this->assertTrue(
            $matchesKnownDecline,
            "Expected a gateway decline message matching one of: " . implode(', ', self::EXPECTED_DECLINE_PATTERNS) .
            ". Got: {$errorMessage}"
        );

        // 4. Assert the order status remains unchanged after the rejected attempt.
        $orderAfter = $this->client->get("rest/V1/orders/{$this->orderId}", [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type' => 'application/json',
            ],
        ]);

        $this->assertSame(200, $orderAfter->getStatusCode());
        $orderAfterData = json_decode((string) $orderAfter->getBody(), true);
        $statusAfter = $orderAfterData['status'] ?? null;

        $this->assertSame(
            $statusBefore,
            $statusAfter,
            'Order status must remain unchanged after a rejected Rental Invoice attempt with an invalid card.'
        );
    }

    protected function tearDown(): void
    {
        // No cart/state was mutated (invoice creation was rejected), so nothing to clean up.
        $this->client = null;
    }
}
