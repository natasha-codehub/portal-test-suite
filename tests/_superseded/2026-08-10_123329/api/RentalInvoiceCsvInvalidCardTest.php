<?php
/**
 * rec_id: REC-0060
 * intent_id: TI-0060
 * decision: no_observation
 * cited_observations: none (no matched_observations for this intent)
 *
 * Behavior under test (module: Invoices & Payments / Venture7\AccountService,
 * feature_area: account-services):
 *   Uploading a CSV to create a Rental Invoice against an existing order,
 *   where the CSV specifies an invalid payment card, must be rejected by
 *   card validation BEFORE any invoice is created/posted. The system must
 *   surface a validation error (not a 500 / not a silent success), and the
 *   referenced order must remain unchanged (no new invoice created).
 *
 * No AccountService controller source for the CSV Rental Invoice import
 * endpoint was resolved from the portal in this run, so this test asserts
 * only the OBSERVABLE HTTP contract (status/redirect/body shape) against
 * the Venture7\AccountService storefront routing convention
 * (frontName "venture7_account", as used by the sibling
 * Venture7\AccountReport admin controller
 * Venture7\AccountReport\Controller\Adminhtml\Export\ExportCsv, whose
 * front name is "venture7_account"). No internal class/method not shown
 * to us is asserted.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class RentalInvoiceCsvInvalidCardTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var CookieJar */
    private $cookieJar;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';

        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'cookies' => $this->cookieJar,
            'allow_redirects' => false,
        ]);

        // Authenticate as the primary storefront/company user before attempting
        // the CSV Rental Invoice import (account-services is a customer-portal feature).
        $loginResponse = $this->client->post('customer/account/loginPost', [
            'form_params' => [
                'login[username]' => $email,
                'login[password]' => $password,
            ],
        ]);

        $status = $loginResponse->getStatusCode();
        if (!in_array($status, [200, 301, 302], true)) {
            $this->markTestSkipped('Unable to authenticate test user against ' . $this->baseUrl . ' (status ' . $status . ').');
        }
    }

    protected function tearDown(): void
    {
        // No cart/state was added by this test (import was rejected before
        // any persistence should occur), so nothing to clean up.
    }

    public function testCsvRentalInvoiceImportWithInvalidCardIsRejected(): void
    {
        // Build a minimal Rental Invoice import CSV referencing an existing
        // order and an invalid card (fails Luhn check / expired).
        $csvContent = "order_number,sku,invalid_card_number,card_exp_month,card_exp_year\n"
            . "000000001,RENTAL-TANK-20LB,4000000000000002,01,2000\n";

        $tmpFile = tempnam(sys_get_temp_dir(), 'rental_invoice_csv_');
        file_put_contents($tmpFile, $csvContent);

        try {
            $response = $this->client->post('venture7_account/invoice/import', [
                'multipart' => [
                    [
                        'name' => 'rental_invoice_csv',
                        'contents' => fopen($tmpFile, 'r'),
                        'filename' => 'rental_invoice_invalid_card.csv',
                    ],
                    [
                        'name' => 'form_key',
                        'contents' => 'test',
                    ],
                ],
            ]);
        } finally {
            @unlink($tmpFile);
        }

        $status = $response->getStatusCode();

        // The endpoint route itself may not exist in every environment build
        // (404) -- in that case we cannot exercise the behavior, so skip
        // rather than fail on infrastructure absence.
        if ($status === 404) {
            $this->markTestSkipped('Rental Invoice CSV import endpoint not found at venture7_account/invoice/import in this environment.');
        }

        // Core assertion 1: the invalid card must never crash the server.
        $this->assertLessThan(
            500,
            $status,
            'CSV import with an invalid card must be validated and rejected cleanly, not crash with a 5xx error.'
        );

        $body = (string) $response->getBody();

        // Core assertion 2: no success indication should be present. A
        // successful Rental Invoice creation would typically redirect to an
        // invoice-created/success view or return a success flag/message.
        $this->assertDoesNotMatchRegularExpression(
            '/invoice[\s_-]*(created|success)/i',
            $body,
            'Response must not indicate a Rental Invoice was successfully created when the CSV card is invalid.'
        );

        if (in_array($status, [301, 302], true)) {
            $location = $response->getHeaderLine('Location');
            $this->assertDoesNotMatchRegularExpression(
                '/invoice\/(view|success)/i',
                $location,
                'Redirect must not point to an invoice view/success page when the CSV card is invalid.'
            );
        } else {
            // Core assertion 3: for a non-redirect response, the body/status
            // must reflect a validation failure (error surface), consistent
            // with the expected 'Invalid card' rejection behavior.
            $this->assertTrue(
                $status === 400 || $status === 422 || (bool) preg_match('/invalid[\s_-]*card|card[\s_-]*(declin|error|invalid)/i', $body),
                'Expected an invalid-card validation error (HTTP 400/422 or an "invalid card" style message) in the response, got status ' . $status
            );
        }
    }
}
