<?php
/**
 * rec_id: REC-0054
 * intent_id: TI-0054
 * decision: behavior_regressed
 * Cited observations: OBS-0005 (TypeError: Invoice\Item::setOrderItem() received null instead of Order\Item,
 *   thrown from Venture7\AutoInvoice\Model\InvoiceManagement.php), OBS-0012 (OrderImportLogManagement date type error).
 *
 * This test asserts the REAL Magento invoice-creation REST flow (POST /rest/V1/order/{orderId}/invoice)
 * succeeds cleanly for an order containing rental line items, and that the resulting invoice record,
 * retrieved via GET /rest/V1/invoices/{invoiceId}, has every line item correctly associated to its
 * order item (order_item_id is not null) -- the exact association that OBS-0005's TypeError breaks.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class RentalInvoiceCreationTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private ?string $adminToken = null;
    private ?int $createdInvoiceId = null;
    private string $orderId;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $adminUser = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $adminPass = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        $orderId = $_ENV['TEST_RENTAL_ORDER_ID'] ?? null;

        if (!$baseUrl || !$adminUser || !$adminPass) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }
        if (!$orderId) {
            $this->markTestSkipped('TEST_RENTAL_ORDER_ID not set: requires an existing approved order id containing a rental line item.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->orderId = (string) $orderId;

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate as admin to obtain a bearer token with invoice-creation scope.
        $tokenResponse = $this->client->post('/rest/V1/integration/admin/token', [
            'json' => [
                'username' => $adminUser,
                'password' => $adminPass,
            ],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate admin API user; skipping invoice creation test.');
        }

        $body = (string) $tokenResponse->getBody();
        $token = json_decode($body, true);
        $this->assertIsString($token, 'Admin token endpoint did not return a token string.');
        $this->adminToken = $token;
    }

    public function testCreateRentalInvoiceSucceedsWithCorrectLineItemAssociation(): void
    {
        // Act: create an invoice against the existing rental order via the real Magento REST endpoint.
        $response = $this->client->post("/rest/V1/order/{$this->orderId}/invoice", [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->adminToken,
                'Content-Type' => 'application/json',
            ],
            'json' => new \stdClass(), // default: invoice all remaining items with card already on order
        ]);

        $statusCode = $response->getStatusCode();
        $rawBody = (string) $response->getBody();

        // Assert: no server-side TypeError / crash. The cited regression (OBS-0005) manifests as a 500
        // with a TypeError message when Invoice\Item::setOrderItem() is fed a null Order\Item.
        $this->assertNotEquals(500, $statusCode, "Invoice creation crashed with HTTP 500. Body: {$rawBody}");
        $this->assertStringNotContainsStringIgnoringCase(
            'TypeError',
            $rawBody,
            'Response body indicates a PHP TypeError was thrown during invoice creation (regression OBS-0005).'
        );
        $this->assertEquals(200, $statusCode, "Expected HTTP 200 for successful rental invoice creation. Body: {$rawBody}");

        $decoded = json_decode($rawBody, true);
        $this->assertIsNumeric($decoded, 'Successful invoice creation must return a numeric invoice id.');
        $this->createdInvoiceId = (int) $decoded;
        $this->assertGreaterThan(0, $this->createdInvoiceId);

        // Assert: the invoice is retrievable and correctly persisted with rental line items associated
        // to their order items (this is exactly what OBS-0005's null Order\Item would break).
        $invoiceResponse = $this->client->get("/rest/V1/invoices/{$this->createdInvoiceId}", [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->adminToken,
            ],
        ]);

        $this->assertEquals(200, $invoiceResponse->getStatusCode(), 'Could not retrieve the newly created invoice via API.');
        $invoiceBody = (string) $invoiceResponse->getBody();
        $invoiceData = json_decode($invoiceBody, true);

        $this->assertIsArray($invoiceData, 'Invoice retrieval response must be a JSON object/array.');
        $this->assertArrayHasKey('order_id', $invoiceData);
        $this->assertArrayHasKey('items', $invoiceData);
        $this->assertNotEmpty($invoiceData['items'], 'Invoice must contain at least one rental line item.');

        foreach ($invoiceData['items'] as $item) {
            $this->assertArrayHasKey('order_item_id', $item, 'Each invoice item must carry an order_item_id reference.');
            $this->assertNotNull(
                $item['order_item_id'],
                'Invoice item order_item_id is null - this is the exact null Order\\Item association bug reported in OBS-0005.'
            );
            $this->assertIsNumeric($item['order_item_id']);
        }

        // Assert: invoice status accurately reflects Paid or Open, retrievable via subsequent API query.
        $this->assertArrayHasKey('state', $invoiceData);
        $this->assertContains(
            (int) $invoiceData['state'],
            [1, 2], // Magento\Sales\Model\Order\Invoice::STATE_OPEN = 1, STATE_PAID = 2
            'Invoice state must be Open or Paid after successful creation/charge.'
        );
    }

    protected function tearDown(): void
    {
        // Invoice creation against a real order is not safely reversible via REST; no destructive
        // cleanup is performed. The created invoice id is left in place for audit/inspection.
        $this->createdInvoiceId = null;
    }
}
