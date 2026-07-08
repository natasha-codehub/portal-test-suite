<?php
/**
 * rec_id: REC-0053
 * intent_id: TI-0053
 * decision: behavior_regressed
 * cited OBS: OBS-0005, OBS-0012
 *
 * Regression target: Venture7\AutoInvoice\Model\InvoiceManagement.php threw
 * TypeError: Invoice\Item::setOrderItem(): Argument #1 ($item) must be of type
 * Magento\Sales\Model\Order\Item, null given (OBS-0005), aborting invoice
 * creation mid-flow. OBS-0012 shows a related AutoInvoice log-write failure.
 * This test asserts the CORRECT reconciled behavior: the invoice creation API
 * returns HTTP 200 with a valid invoice ID and the invoice is retrievable and
 * correctly associated to the order with ACH payment details, rather than a
 * TypeError/500.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

class ContentInvoiceAchCreationTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private ?string $adminToken = null;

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

        $tokenResponse = $this->client->request('POST', '/rest/V1/integration/admin/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() !== 200) {
            $this->markTestSkipped('Could not obtain an admin/API token with the configured test credentials; skipping API-authenticated invoice test.');
        }

        $token = json_decode((string) $tokenResponse->getBody(), true);
        if (!is_string($token) || $token === '') {
            $this->markTestSkipped('Token endpoint did not return a usable bearer token.');
        }

        $this->adminToken = $token;
    }

    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->adminToken,
            'Content-Type' => 'application/json',
        ];
    }

    /**
     * Locate an existing, invoiceable order (status=processing) to satisfy the
     * intent's precondition of "A submitted and approved order exists ... eligible
     * for invoicing" with ACH as its payment method.
     */
    private function findEligibleAchOrder(): ?array
    {
        $query = [
            'searchCriteria[filterGroups][0][filters][0][field]' => 'status',
            'searchCriteria[filterGroups][0][filters][0][value]' => 'processing',
            'searchCriteria[filterGroups][0][filters][0][conditionType]' => 'eq',
            'searchCriteria[sortOrders][0][field]' => 'created_at',
            'searchCriteria[sortOrders][0][direction]' => 'DESC',
            'searchCriteria[pageSize]' => 25,
        ];

        $response = $this->client->request('GET', '/rest/V1/orders', [
            'headers' => $this->authHeaders(),
            'query' => $query,
        ]);

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $body = json_decode((string) $response->getBody(), true);
        $items = $body['items'] ?? [];

        foreach ($items as $order) {
            $method = strtolower((string) ($order['payment']['method'] ?? ''));
            if ($method === 'ach') {
                return $order;
            }
        }

        return null;
    }

    public function testContentInvoiceCreationWithAchSucceedsWithoutTypeError(): void
    {
        $order = $this->findEligibleAchOrder();

        if ($order === null) {
            $this->markTestSkipped('No processing order with ACH payment method was found to exercise invoice creation against.');
        }

        $orderId = $order['entity_id'];
        $orderIncrementId = $order['increment_id'];

        // Call the invoice-creation API for the order (Content Invoice flow).
        // This is the code path underpinned by Venture7\AutoInvoice\Model\InvoiceManagement.php
        // where OBS-0005's TypeError previously aborted invoice creation mid-flow.
        $response = $this->client->request('POST', '/rest/V1/order/' . $orderId . '/invoice', [
            'headers' => $this->authHeaders(),
            'json' => [
                'capture' => false,
                'items' => [],
                'notify' => false,
                'appendComment' => false,
                'comment' => [
                    'extension_attributes' => [],
                ],
                'arguments' => [
                    'extension_attributes' => [],
                ],
            ],
        ]);

        $statusCode = $response->getStatusCode();
        $rawBody = (string) $response->getBody();

        // Assert clean success, not a 500/TypeError as seen in OBS-0005.
        $this->assertSame(
            200,
            $statusCode,
            sprintf(
                'Expected HTTP 200 creating a Content Invoice for order %s, got %d. Body: %s',
                $orderIncrementId,
                $statusCode,
                $rawBody
            )
        );

        $this->assertStringNotContainsStringIgnoringCase(
            'TypeError',
            $rawBody,
            'Response body must not contain a TypeError such as the setOrderItem() null-argument error from OBS-0005.'
        );

        $invoiceId = json_decode($rawBody, true);

        $this->assertNotNull($invoiceId, 'Invoice creation API must return a non-null invoice ID.');
        $this->assertIsNumeric($invoiceId, 'Invoice ID returned by the API must be numeric.');

        // Verify the invoice is retrievable and correctly associated with the order and ACH payment.
        $invoiceResponse = $this->client->request('GET', '/rest/V1/invoices/' . $invoiceId, [
            'headers' => $this->authHeaders(),
        ]);

        $this->assertSame(
            200,
            $invoiceResponse->getStatusCode(),
            'Newly created invoice must be retrievable via GET /V1/invoices/{id}.'
        );

        $invoiceBody = json_decode((string) $invoiceResponse->getBody(), true);

        $this->assertArrayHasKey('order_id', $invoiceBody);
        $this->assertEquals(
            $orderId,
            $invoiceBody['order_id'],
            'Invoice must be tied to the specified order.'
        );

        $this->assertArrayHasKey('grand_total', $invoiceBody);
        $this->assertNotNull($invoiceBody['grand_total'], 'Invoice must carry a computed invoice amount.');

        // Confirm ACH payment method is reflected on the originating order.
        $orderRecheck = $this->client->request('GET', '/rest/V1/orders/' . $orderId, [
            'headers' => $this->authHeaders(),
        ]);
        $orderBody = json_decode((string) $orderRecheck->getBody(), true);
        $this->assertSame(
            'ach',
            strtolower((string) ($orderBody['payment']['method'] ?? '')),
            'The invoiced order must record ACH as its payment method.'
        );
    }

    protected function tearDown(): void
    {
        // Magento's REST API does not expose an invoice-delete endpoint; no
        // state-mutating cleanup is performed. Order/invoice state created by
        // this test remains as an auditable record, consistent with real
        // invoicing behavior.
    }
}
