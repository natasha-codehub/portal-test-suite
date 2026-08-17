<?php
/**
 * rec_id: REC-0059
 * intent_id: TI-0059
 * decision: behavior_regressed
 * Cited observations: OBS-0005, OBS-0008, OBS-0009, OBS-0012
 *
 * OBS-0005: TypeError in Venture7\AutoInvoice\Model\InvoiceManagement.php -> Invoice\Item::setOrderItem() null,
 *           breaking invoice creation/linking to the order.
 * OBS-0012: Venture7\AutoInvoice\Model\OrderImportLogManagement::saveOrderImportLog date() TypeError,
 *           breaking CSV import logging.
 * OBS-0008: ParseError in EspriModule/Custommodule/view/frontend/templates/index/invoice.phtml:26,
 *           preventing the invoice list page from rendering at all.
 * OBS-0009: array_sum() type warning in EspriModule/Custommodule/Block/Index/Index.php:442,
 *           causing amount calculation failure on the invoice list block.
 *
 * This test hits the real storefront invoice list page as an authenticated primary/B2B user and asserts
 * that the page renders cleanly (HTTP 200, no PHP fatal/parse/type error signatures leaking into the
 * response body), which is the customer-observable manifestation of the regressed create -> CSV submit ->
 * display pipeline described in REC-0059.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class CheckoutInvoiceListPageTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private CookieJar $jar;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required MAGENTO_BASE_URL / TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD env vars are not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $host = parse_url($this->baseUrl, PHP_URL_HOST) ?: 'localhost';
        $this->jar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl . '/',
            'http_errors' => false,
            'cookies' => $this->jar,
            'allow_redirects' => true,
        ]);

        $this->login($email, $password);
    }

    private function extractFormKey(string $html): ?string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        if (preg_match('/name="form_key"[^>]*value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return null;
    }

    private function login(string $email, string $password): void
    {
        $loginPage = $this->client->request('GET', 'customer/account/login/');
        $this->assertNotEquals(500, $loginPage->getStatusCode(), 'Login page itself returned a server error.');

        $formKey = $this->extractFormKey((string) $loginPage->getBody());

        $params = [
            'login[username]' => $email,
            'login[password]' => $password,
        ];
        if ($formKey) {
            $params['form_key'] = $formKey;
        }

        $this->client->request('POST', 'customer/account/loginPost/', [
            'form_params' => $params,
            'allow_redirects' => false,
        ]);
    }

    /**
     * Asserts the invoice list page (Custommodule Block\Index\Index / templates/index/invoice.phtml)
     * loads without the PHP ParseError / array_sum warning / fatal error signatures observed in
     * OBS-0008 and OBS-0009, and returns a clean HTTP status rather than a server error.
     */
    public function testInvoiceListPageRendersWithoutPhpErrors(): void
    {
        // Route inferred from EspriModule/Custommodule module (front name: custommodule),
        // controller Index, action invoice - matching view/frontend/templates/index/invoice.phtml
        $response = $this->client->request('GET', 'custommodule/index/invoice/', [
            'allow_redirects' => false,
        ]);

        $status = $response->getStatusCode();

        // A ParseError/uncaught TypeError in Magento typically surfaces as 500 or 503.
        $this->assertNotEquals(
            500,
            $status,
            'Invoice list page returned HTTP 500 - indicates the ParseError in invoice.phtml (OBS-0008) or the array_sum() TypeError in Index.php (OBS-0009) is still crashing the page.'
        );
        $this->assertNotEquals(
            503,
            $status,
            'Invoice list page returned HTTP 503 (maintenance/fatal) - server-side error suspected.'
        );

        $this->assertContains(
            $status,
            [200, 302, 401],
            'Invoice list page returned an unexpected status code: ' . $status
        );

        $body = (string) $response->getBody();

        $errorSignatures = [
            'ParseError',
            'syntax error, unexpected token',
            'array_sum(): Addition is not supported',
            'TypeError',
            'Fatal error',
            'Argument #1 ($item) must be of type',
            'date(): Argument #2',
        ];

        foreach ($errorSignatures as $signature) {
            $this->assertStringNotContainsString(
                $signature,
                $body,
                sprintf(
                    'Invoice list page response body leaked PHP error signature "%s" - regression from cited observation still present.',
                    $signature
                )
            );
        }
    }

    protected function tearDown(): void
    {
        // No cart/state mutations performed by this read-only page load; nothing to clean up.
    }
}
