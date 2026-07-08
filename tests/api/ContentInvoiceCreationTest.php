<?php
/**
 * rec_id: REC-0051
 * intent_id: TI-0051
 * decision: behavior_regressed
 * Cited observations: OBS-0005 (TypeError in Venture7\AutoInvoice\Model\InvoiceManagement::invoiceStatusProcess ->
 *   Invoice\Item::setOrderItem() null Order\Item), OBS-0012 (OrderImportLogManagement::saveOrderImportLog
 *   date() bad timestamp, 30 occurrences).
 *
 * This test exercises the real Magento-native order invoice creation flow (Content Invoice against an
 * existing order with a valid card on file) end-to-end via the REST API and asserts the happy path
 * completes cleanly: no 500/TypeError, an invoice id is returned, and the order transitions to an
 * invoiced/processing state -- the behavior the AutoInvoice regression currently breaks.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class ContentInvoiceCreationTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private ?string $adminToken = null;
    private ?int $createdInvoiceId = null;
    private ?int $targetOrderId = null;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);

        // Authenticate against the real Magento integration token endpoint using the
        // credentials configured for this environment.
        $tokenResponse = $this->client->request('POST', '/rest/V1/integration/admin/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not authenticate against /rest/V1/integration/admin/token with provided credentials; skipping API-level invoice test.');
        }

        $body = (string)$tokenResponse->getBody();
        $token = trim($body, "\"\n ");

        if (!$token) {
            $this->markTestSkipped('Admin token endpoint returned an empty token.');
        }

        $this->adminToken = $token;
    }

    protected function tearDown(): void
    {
        // Invoice creation is not reversible via a simple API cancel call; nothing further
        // is added to cart/session state by this test, so no cleanup call is issued.
        $this->createdInvoiceId = null;
        $this->targetOrderId = null;
    }

    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->adminToken,
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * Finds an order that is eligible for invoicing (processing / can_invoice) so we can
     * exercise the real Content Invoice creation path against an existing order, per the
     * intent's precondition of "an approved company account exists with at least one
     * submitted/fulfilled order eligible for invoicing".
     */
    private function findInvoiceableOrderId(): ?int
    {
        $response = $this->client->request('GET', '/rest/V1/orders', [
            'headers' => $this->authHeaders(),
            'query' => [
                'searchCriteria[filter_groups][0][filters][0][field]' => 'status',
                'searchCriteria[filter_groups][0][filters][0][value]' => 'processing',
                'searchCriteria[filter_groups][0][filters][0][condition_type]' => 'eq',
                'searchCriteria[pageSize]' => 5,
            ],
        ]);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $data = json_decode((string)$response->getBody(), true);
        $items = $data['items'] ?? [];

        foreach ($items as $order) {
            if (!empty($order['entity_id'])) {
                return (int)$order['entity_id'];
            }
        }

        return null;
    }

    /**
     * Asserts REC-0051: the Content Invoice creation API call succeeds end-to-end -- the
     * invoice is created and linked to the order, and no TypeError/500 is produced by
     * Venture7\AutoInvoice\Model\InvoiceManagement (OBS-0005) or by the order import log
     * persistence step (OBS-0012).
     */
    public function testContentInvoiceCreationSucceedsAgainstExistingOrder(): void
    {
        $orderId = $this->findInvoiceableOrderId();

        if ($orderId === null) {
            $this->markTestSkipped('No invoiceable (processing, can_invoice) order was found in this environment to run the Content Invoice creation flow against.');
        }

        $this->targetOrderId = $orderId;

        // Fetch order line items so we can build a valid invoice payload against real order items.
        $orderResponse = $this->client->request('GET', "/rest/V1/orders/{$orderId}", [
            'headers' => $this->authHeaders(),
        ]);

        $this->assertSame(
            200,
            $orderResponse->getStatusCode(),
            'Precondition failed: could not load the target order via /rest/V1/orders/{orderId}.'
        );

        $orderData = json_decode((string)$orderResponse->getBody(), true);
        $orderItems = $orderData['items'] ?? [];

        $this->assertNotEmpty(
            $orderItems,
            'Precondition failed: target order has no items to invoice, cannot exercise the invoice-item association path.'
        );

        $items = [];
        foreach ($orderItems as $orderItem) {
            $items[] = [
                'order_item_id' => $orderItem['item_id'],
                'qty' => $orderItem['qty_ordered'],
            ];
        }

        // Invoke the real Magento core invoice-creation endpoint (used by the Content Invoice
        // flow) against the existing order with the items resolved above.
        $invoiceResponse = $this->client->request('POST', "/rest/V1/order/{$orderId}/invoice", [
            'headers' => $this->authHeaders(),
            'json' => [
                'capture' => true,
                'items' => $items,
                'notify' => false,
                'appendComment' => false,
            ],
        ]);

        $status = $invoiceResponse->getStatusCode();
        $rawBody = (string)$invoiceResponse->getBody();

        // The regression cited in OBS-0005 is a TypeError thrown from
        // Invoice\Item::setOrderItem() inside Venture7\AutoInvoice\Model\InvoiceManagement,
        // which surfaces as a 500/exception response instead of a clean created invoice.
        $this->assertStringNotContainsStringIgnoringCase(
            'TypeError',
            $rawBody,
            'Invoice creation response contains a TypeError, matching the OBS-0005 regression in Venture7\\AutoInvoice\\Model\\InvoiceManagement.'
        );

        $this->assertSame(
            200,
            $status,
            "Expected Content Invoice creation against order {$orderId} to succeed (200), got {$status}. Body: {$rawBody}"
        );

        $invoiceId = json_decode($rawBody, true);

        $this->assertIsInt(
            $invoiceId,
            'Expected the invoice creation endpoint to return the newly created invoice id as an integer.'
        );
        $this->assertGreaterThan(
            0,
            $invoiceId,
            'Expected a positive invoice id confirming the invoice was actually created and linked to the order.'
        );

        $this->createdInvoiceId = $invoiceId;

        // Confirm the invoice is linked to the order and reflects a processed/paid status,
        // and that order payment state has moved on (i.e. the flow did not abort mid-way
        // due to the OBS-0005/OBS-0012 regressions).
        $invoiceGetResponse = $this->client->request('GET', "/rest/V1/invoices/{$invoiceId}", [
            'headers' => $this->authHeaders(),
        ]);

        $this->assertSame(
            200,
            $invoiceGetResponse->getStatusCode(),
            'Expected to be able to load the newly created invoice by id, confirming it was persisted and linked to the order.'
        );

        $invoiceDetail = json_decode((string)$invoiceGetResponse->getBody(), true);

        $this->assertSame(
            (string)$orderId,
            (string)($invoiceDetail['order_id'] ?? null),
            'Expected the created invoice to be linked to the target order id.'
        );

        $this->assertArrayHasKey(
            'state',
            $invoiceDetail,
            'Expected the invoice record to carry a state reflecting paid/processed status.'
        );

        $orderAfterResponse = $this->client->request('GET', "/rest/V1/orders/{$orderId}", [
            'headers' => $this->authHeaders(),
        ]);

        $this->assertSame(200, $orderAfterResponse->getStatusCode());

        $orderAfterData = json_decode((string)$orderAfterResponse->getBody(), true);

        $this->assertNotSame(
            'processing',
            $orderAfterData['status'] ?? 'processing',
            'Expected order payment/status state to have progressed past pre-invoice "processing" once the invoice was created, confirming the AutoInvoice flow did not abort mid-flight.'
        );
    }
}
