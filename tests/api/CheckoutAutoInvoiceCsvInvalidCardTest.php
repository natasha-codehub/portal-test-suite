<?php
/**
 * rec_id: REC-0060
 * intent_id: TI-0060
 * decision: behavior_regressed
 * Cited observations: OBS-0005, OBS-0012
 *
 * Behavior under test: Uploading a Rental Invoice CSV against an existing order with an
 * invalid payment card must be rejected with a clean validation error (no Rental Invoice
 * created/posted, order unchanged). Production logs show this currently crashes with an
 * unhandled TypeError in Venture7\AutoInvoice\Model\InvoiceManagement (Invoice\Item::setOrderItem()
 * given null Order\Item) and a secondary TypeError in
 * Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog() while trying to
 * log the failure. This test asserts the graceful (correct) behavior and will fail while the
 * regression is present.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class CheckoutAutoInvoiceCsvInvalidCardTest extends TestCase
{
    private ?Client $client = null;
    private ?CookieJar $cookieJar = null;
    private ?\PDO $pdo = null;
    private string $baseUrl = '';
    private string $bpOrderNumber = '';
    private int $orderIdInternal = 0;
    private int $invoiceCountBefore = 0;
    private int $importLogCountBefore = 0;
    private string $tablePrefix = '';

    protected function setUp(): void
    {
        $required = [
            'MAGENTO_BASE_URL',
            'TEST_PRIMARY_USER_EMAIL',
            'TEST_PRIMARY_USER_PASSWORD',
            'TEST_DB_HOST',
            'TEST_DB_NAME',
            'TEST_DB_USER',
            'TEST_DB_PASS',
        ];
        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/');
        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';

        $this->cookieJar = CookieJar::fromArray([], $host);
        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);

        try {
            $this->pdo = new \PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['TEST_DB_HOST'], $_ENV['TEST_DB_NAME']),
                $_ENV['TEST_DB_USER'],
                $_ENV['TEST_DB_PASS']
            );
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Cannot connect to test database: ' . $e->getMessage());
        }

        // Find an existing order belonging to the primary test user to attach the CSV import to.
        $stmt = $this->pdo->prepare(
            "SELECT o.entity_id, o.increment_id FROM {$this->tablePrefix}sales_order o " .
            "WHERE o.customer_email = :email ORDER BY o.entity_id DESC LIMIT 1"
        );
        $stmt->execute(['email' => $_ENV['TEST_PRIMARY_USER_EMAIL']]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            $this->markTestSkipped('No existing order found for TEST_PRIMARY_USER_EMAIL to run the CSV import test against.');
        }

        $this->orderIdInternal = (int) $row['entity_id'];
        $this->bpOrderNumber = (string) $row['increment_id'];

        // Snapshot state before the (expected-to-fail) import attempt.
        $invStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}sales_invoice WHERE order_id = :order_id"
        );
        $invStmt->execute(['order_id' => $this->orderIdInternal]);
        $this->invoiceCountBefore = (int) $invStmt->fetchColumn();

        $logStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}venture7_invoice_log WHERE bp_order_number = :bp_order_number"
        );
        $logStmt->execute(['bp_order_number' => $this->bpOrderNumber]);
        $this->importLogCountBefore = (int) $logStmt->fetchColumn();

        $this->loginAsCustomer();
    }

    private function loginAsCustomer(): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login/', [
            'cookies' => $this->cookieJar,
        ]);
        $this->assertNotEquals(500, $loginPage->getStatusCode(), 'Login page itself returned a server error.');

        $body = (string) $loginPage->getBody();
        $formKey = '';
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        } elseif (preg_match('/name="form_key"[^>]*value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        }

        $this->client->request('POST', 'customer/account/loginPost/', [
            'cookies' => $this->cookieJar,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                    'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
                ],
            ],
        ]);
    }

    protected function tearDown(): void
    {
        // No state is intentionally created by this test; the assertion is precisely that
        // nothing gets persisted for the invalid-card CSV import. Nothing to clean up.
        $this->pdo = null;
        $this->client = null;
        $this->cookieJar = null;
    }

    public function testCsvImportWithInvalidCardIsRejectedCleanlyAndOrderUnchanged(): void
    {
        // CSV formatted for Rental Invoice import against the existing order, using a card
        // number that fails a basic Luhn check and is not a recognized test card.
        $invalidCardNumber = '1234567890123456';
        $csv = "order_number,invoice_type,card_number,card_exp_month,card_exp_year,card_cvv\n" .
            sprintf("%s,rental,%s,01,2020,000\n", $this->bpOrderNumber, $invalidCardNumber);

        $response = $this->client->request('POST', 'autoinvoice/import/index/', [
            'cookies' => $this->cookieJar,
            'multipart' => [
                [
                    'name' => 'import_file',
                    'contents' => $csv,
                    'filename' => 'rental_invoice_import.csv',
                    'headers' => ['Content-Type' => 'text/csv'],
                ],
                [
                    'name' => 'order_number',
                    'contents' => $this->bpOrderNumber,
                ],
            ],
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        // Core regression assertion: the CSV import path must not surface as an unhandled
        // server crash (the TypeErrors reported in OBS-0005 / OBS-0012), it must degrade to a
        // clean validation response.
        $this->assertNotEquals(500, $status, 'Invalid-card CSV import returned HTTP 500 instead of a clean validation response.');
        $this->assertContains($status, [200, 302, 400, 401, 422], 'Unexpected status code for an invalid-card CSV import attempt: ' . $status);
        $this->assertStringNotContainsStringIgnoringCase('TypeError', $body, 'Response body leaked an unhandled TypeError.');
        $this->assertStringNotContainsStringIgnoringCase('Fatal error', $body, 'Response body leaked a PHP fatal error.');

        // The order and its invoices must remain untouched: no Rental Invoice was created or
        // posted against the order, and no invoice import log row was written for it.
        $invStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}sales_invoice WHERE order_id = :order_id"
        );
        $invStmt->execute(['order_id' => $this->orderIdInternal]);
        $invoiceCountAfter = (int) $invStmt->fetchColumn();

        $logStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->tablePrefix}venture7_invoice_log WHERE bp_order_number = :bp_order_number"
        );
        $logStmt->execute(['bp_order_number' => $this->bpOrderNumber]);
        $importLogCountAfter = (int) $logStmt->fetchColumn();

        $this->assertSame(
            $this->invoiceCountBefore,
            $invoiceCountAfter,
            'A Rental Invoice was created/posted against the order despite the invalid card in the CSV.'
        );
        $this->assertSame(
            $this->importLogCountBefore,
            $importLogCountAfter,
            'An unexpected venture7_invoice_log row was written for the rejected invalid-card CSV import.'
        );
    }
}
