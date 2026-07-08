<?php
/**
 * rec_id: REC-0164
 * intent_id: TI-0164
 * decision: behavior_regressed
 * Cited observations: OBS-0005, OBS-0008, OBS-0012
 *
 * This test exercises the Portal-side leg of the full Content/Rental order
 * lifecycle (order -> NAV push -> invoice creation -> Portal invoice render
 * -> payment -> credit memo). It targets the most directly HTTP-observable
 * regression among the cited bugs: OBS-0008, a ParseError in
 * EspriModule/Custommodule/view/frontend/templates/index/invoice.phtml that
 * fatals the Portal invoice controller (custommodule/index/invoice) instead
 * of rendering the invoice under the customer account, as required by the
 * reconciled spec. It also guards against the class of server errors caused
 * by OBS-0005 (TypeError from null order item during invoice creation) and
 * OBS-0012 (date() TypeError corrupting the NAV->Portal import log), both of
 * which would surface as non-200/fatal responses on this same customer-
 * facing flow if triggered upstream of the render.
 */

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;

class PortalInvoiceRenderTest extends TestCase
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
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, or TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'cookies' => $this->cookieJar,
            'http_errors' => false,
            'allow_redirects' => true,
            'timeout' => 30,
        ]);

        $this->loginAsCustomer($email, $password);
    }

    private function loginAsCustomer(string $email, string $password): void
    {
        // Load the login page to pick up the form_key cookie/hidden field.
        $loginPage = $this->client->request('GET', 'customer/account/login/', [
            'cookies' => $this->cookieJar,
        ]);

        $body = (string) $loginPage->getBody();
        $formKey = null;
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        } elseif (preg_match('/name="form_key" value="([^"]+)"/', $body, $m)) {
            $formKey = $m[1];
        }

        if ($formKey === null) {
            $this->markTestSkipped('Unable to extract form_key from login page; cannot establish authenticated session.');
        }

        $loginResponse = $this->client->request('POST', 'customer/account/loginPost/', [
            'cookies' => $this->cookieJar,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
            ],
            'allow_redirects' => false,
        ]);

        $status = $loginResponse->getStatusCode();
        if (!in_array($status, [302, 200], true)) {
            $this->markTestSkipped(sprintf('Customer login did not succeed as expected (status %d); cannot exercise invoice page as authenticated customer.', $status));
        }
    }

    protected function tearDown(): void
    {
        // No cart/order state is mutated by this read-only invoice render check.
    }

    /**
     * Asserts the Portal invoice view controller renders cleanly for the
     * authenticated customer instead of fataling with the cited ParseError
     * (OBS-0008) or bubbling up a server error caused by upstream invoice
     * creation / import-log failures (OBS-0005, OBS-0012).
     */
    public function testPortalInvoicePageRendersWithoutFatalError(): void
    {
        $response = $this->client->request('GET', 'custommodule/index/invoice/', [
            'cookies' => $this->cookieJar,
            'allow_redirects' => true,
        ]);

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        $this->assertNotEquals(
            500,
            $status,
            'Portal invoice controller (custommodule/index/invoice) returned a 500 error, indicating the cited ParseError in invoice.phtml (OBS-0008) or an upstream invoice creation TypeError (OBS-0005) is still present.'
        );

        $this->assertContains(
            $status,
            [200, 302],
            sprintf('Expected the Portal invoice page to respond with 200 (rendered) or 302 (auth/redirect flow), got %d.', $status)
        );

        $lowerBody = strtolower($body);
        foreach (['parse error', 'fatal error', 'syntax error', 'typeerror'] as $fatalMarker) {
            $this->assertStringNotContainsString(
                $fatalMarker,
                $lowerBody,
                sprintf('Response body contains "%s", indicating the invoice page fataled instead of rendering the invoice under the customer account as required by the reconciled spec.', $fatalMarker)
            );
        }
    }
}
