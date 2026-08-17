<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0161 | intent_id: TI-0161 | decision: no_observation
 * Cited observations: none
 *
 * Grounded in Venture7\AtlasMyOrders\Controller\Order\Index::execute(), which
 * redirects unauthenticated visitors to customer/account/login and otherwise
 * renders the My Orders page (session->isLoggedIn() gate). No source for the
 * order-scoping business logic (Sub-user location vs Primary company level)
 * was provided, so that claim is asserted at the observable-outcome level:
 * the set of order IDs a Sub-user can see must be a subset of the set the
 * Primary (company-level) user can see. Order IDs are scraped from rendered
 * HTML using Magento's standard sales/order/view/order_id/{id} link pattern,
 * since no My-Orders .phtml/template was supplied to confirm a custom one.
 */
final class MyOrdersAccessScopeTest extends TestCase
{
    private const MY_ORDERS_PATH = 'sales/order/history/';
    private const LOGIN_PATH = 'customer/account/login/';
    private const LOGIN_POST_PATH = 'customer/account/loginPost/';
    private const EMPTY_STATE_MESSAGE = "You haven't placed any orders yet";

    private string $baseUrl;

    protected function setUp(): void
    {
        if (empty($_ENV['MAGENTO_BASE_URL'])) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }
        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/') . '/';
    }

    private function newClient(): Client
    {
        return new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
        ]);
    }

    /**
     * Logs a customer in via the storefront login form using an explicit
     * CookieJar (never a plain array), returning nothing -- state lives in $jar.
     */
    private function login(Client $client, CookieJar $jar, string $email, string $password): void
    {
        $loginPage = $client->request('GET', self::LOGIN_PATH, ['cookies' => $jar]);
        $body = (string)$loginPage->getBody();

        $matches = [];
        preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $body, $matches);
        if (empty($matches[1])) {
            preg_match('/name="form_key"\s+value="([^"]+)"/', $body, $matches);
        }
        $formKey = $matches[1] ?? '';

        $response = $client->request('POST', self::LOGIN_POST_PATH, [
            'cookies' => $jar,
            'allow_redirects' => false,
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
            ],
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [302, 200],
            'Login POST did not return an expected status (302 redirect on success).'
        );
    }

    /**
     * Extracts the set of order IDs visible on a rendered My Orders page.
     */
    private function extractOrderIds(string $html): array
    {
        preg_match_all('#sales/order/view/order_id/(\d+)#', $html, $matches);
        return array_values(array_unique($matches[1] ?? []));
    }

    public function testUnauthenticatedAccessRedirectsToLogin(): void
    {
        $client = $this->newClient();
        $jar = new CookieJar();

        $response = $client->request('GET', self::MY_ORDERS_PATH, [
            'cookies' => $jar,
            'allow_redirects' => false,
        ]);

        $this->assertContains(
            $response->getStatusCode(),
            [302, 401],
            'Unauthenticated request to the My Orders page must not return a 200/500; ' .
            'Venture7\\AtlasMyOrders\\Controller\\Order\\Index::execute() redirects when ' .
            '$this->session->isLoggedIn() is false.'
        );

        if ($response->getStatusCode() === 302) {
            $location = $response->getHeaderLine('Location');
            $this->assertStringContainsString(
                'customer/account/login',
                $location,
                'Unauthenticated redirect must target customer/account/login per the controller source ' .
                '($resultRedirect->setPath(\'customer/account/login\')).'
            );
        }
    }

    public function testPrimaryUserOrdersPageLoadsWithoutErrors(): void
    {
        if (empty($_ENV['TEST_PRIMARY_USER_EMAIL']) || empty($_ENV['TEST_PRIMARY_USER_PASSWORD'])) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL / TEST_PRIMARY_USER_PASSWORD not set.');
        }

        $client = $this->newClient();
        $jar = new CookieJar();
        $this->login($client, $jar, $_ENV['TEST_PRIMARY_USER_EMAIL'], $_ENV['TEST_PRIMARY_USER_PASSWORD']);

        $response = $client->request('GET', self::MY_ORDERS_PATH, ['cookies' => $jar]);
        $body = (string)$response->getBody();

        $this->assertSame(200, $response->getStatusCode(), 'My Orders page must load with HTTP 200 for a logged-in Primary user.');
        $this->assertStringNotContainsStringIgnoringCase('exception occurred', $body, 'My Orders page must not render an unhandled exception.');
        $this->assertStringNotContainsStringIgnoringCase('fatal error', $body, 'My Orders page must not render a fatal error.');

        $orderIds = $this->extractOrderIds($body);
        if (empty($orderIds)) {
            $this->assertStringContainsString(
                self::EMPTY_STATE_MESSAGE,
                $body,
                'When the Primary user has no company-level orders, the exact empty-state message must be shown.'
            );
        } else {
            $this->assertNotEmpty($orderIds, 'Primary user with order history must see at least one order row.');
        }
    }

    public function testSubUserOrderSetIsScopedSubsetOfPrimaryCompanyLevelOrders(): void
    {
        if (empty($_ENV['TEST_PRIMARY_USER_EMAIL']) || empty($_ENV['TEST_PRIMARY_USER_PASSWORD'])
            || empty($_ENV['TEST_SUBUSER_EMAIL']) || empty($_ENV['TEST_SUBUSER_PASSWORD'])) {
            $this->markTestSkipped(
                'TEST_PRIMARY_USER_EMAIL/PASSWORD and TEST_SUBUSER_EMAIL/PASSWORD must all be set to compare access scope.'
            );
        }

        $primaryClient = $this->newClient();
        $primaryJar = new CookieJar();
        $this->login($primaryClient, $primaryJar, $_ENV['TEST_PRIMARY_USER_EMAIL'], $_ENV['TEST_PRIMARY_USER_PASSWORD']);
        $primaryBody = (string)$primaryClient->request('GET', self::MY_ORDERS_PATH, ['cookies' => $primaryJar])->getBody();
        $primaryOrderIds = $this->extractOrderIds($primaryBody);

        $subClient = $this->newClient();
        $subJar = new CookieJar();
        $this->login($subClient, $subJar, $_ENV['TEST_SUBUSER_EMAIL'], $_ENV['TEST_SUBUSER_PASSWORD']);
        $subResponse = $subClient->request('GET', self::MY_ORDERS_PATH, ['cookies' => $subJar]);
        $subBody = (string)$subResponse->getBody();

        $this->assertSame(200, $subResponse->getStatusCode(), 'My Orders page must load with HTTP 200 for a logged-in Sub-user.');

        $subOrderIds = $this->extractOrderIds($subBody);

        if (empty($subOrderIds)) {
            $this->assertStringContainsString(
                self::EMPTY_STATE_MESSAGE,
                $subBody,
                'When the Sub-user has no orders in their assigned location, the exact empty-state message must be shown.'
            );
        }

        $ordersNotVisibleToPrimary = array_values(array_diff($subOrderIds, $primaryOrderIds));
        $this->assertSame(
            [],
            $ordersNotVisibleToPrimary,
            'Every order visible to a location-scoped Sub-user must also be visible to the Primary user at the ' .
            'parent/company level -- the Sub-user order-ID set must be a subset of the Primary (company-level) set.'
        );
    }

    public function testSubUserWithNoOrderHistorySeesExactEmptyStateMessage(): void
    {
        if (empty($_ENV['TEST_EMPTY_SUBUSER_EMAIL']) || empty($_ENV['TEST_EMPTY_SUBUSER_PASSWORD'])) {
            $this->markTestSkipped('TEST_EMPTY_SUBUSER_EMAIL / TEST_EMPTY_SUBUSER_PASSWORD not set.');
        }

        $client = $this->newClient();
        $jar = new CookieJar();
        $this->login($client, $jar, $_ENV['TEST_EMPTY_SUBUSER_EMAIL'], $_ENV['TEST_EMPTY_SUBUSER_PASSWORD']);

        $response = $client->request('GET', self::MY_ORDERS_PATH, ['cookies' => $jar]);
        $body = (string)$response->getBody();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertEmpty($this->extractOrderIds($body), 'This account is expected to have no order history for this assertion to be meaningful.');
        $this->assertStringContainsString(
            self::EMPTY_STATE_MESSAGE,
            $body,
            "The exact empty-state string \"You haven't placed any orders yet\" must be rendered when the Sub-user's scoped order set is empty."
        );
    }
}
