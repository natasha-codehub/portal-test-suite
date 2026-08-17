<?php
/**
 * rec_id: REC-0159
 * intent_id: TI-0159
 * decision: behavior_regressed
 * Cited observations: OBS-0010, OBS-0037
 *
 * Venture7\CorporateAccount\Model\LocationManagement.php throws
 * Magento\Framework\Exception\NoSuchEntityException("No such entity with addressId = ")
 * when a location's address id is empty/unresolvable. This test drives the real
 * 'My Location' click-through flow (list -> location detail) as the Primary user
 * and asserts the detail response is clean (200, no exception leakage) and shows
 * both the 'Location Address' and 'Location Contacts' sections for EVERY listed
 * location, per the reconciled spec in TI-0159 / REC-0159.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class MyLocationDetailAddressLookupTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var CookieJar */
    private $cookieJar;

    /** @var string */
    private $baseUrl;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$baseUrl || !$email || !$password) {
            $this->markTestSkipped('Required env vars (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, TEST_PRIMARY_USER_PASSWORD) are not set.');
        }

        $this->baseUrl = rtrim($baseUrl, '/') . '/';
        $host = parse_url($this->baseUrl, PHP_URL_HOST);

        $this->cookieJar = CookieJar::fromArray([], $host);
        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'cookies' => $this->cookieJar,
            'http_errors' => false,
            'allow_redirects' => false,
            'timeout' => 30,
        ]);

        $this->loginAsPrimaryUser($email, $password);
    }

    protected function tearDown(): void
    {
        // No state mutated by this read-only flow (listing + detail view of locations).
        // Explicit logout to release the session cleanly.
        if ($this->client) {
            $this->client->get('customer/account/logout', ['allow_redirects' => false]);
        }
    }

    private function loginAsPrimaryUser(string $email, string $password): void
    {
        // Warm up to obtain form_key cookie
        $loginPage = $this->client->get('customer/account/login');
        $this->assertContains($loginPage->getStatusCode(), [200], 'Could not load login page.');

        $formKey = $this->extractFormKey((string) $loginPage->getBody());

        $response = $this->client->post('customer/account/loginPost', [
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
            'Login request for Primary user did not redirect/succeed as expected.'
        );
    }

    private function extractFormKey(string $html): string
    {
        if (preg_match('/name="form_key"\s+type="hidden"\s+value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        if (preg_match('/name="form_key" value="([^"]+)"/', $html, $m)) {
            return $m[1];
        }
        return '';
    }

    public function testMyLocationListingAndDetailAddressSectionsRenderWithoutError(): void
    {
        // 1. Load the My Location listing page for the logged-in Primary user.
        $listResponse = $this->client->get('corporateaccount/location/index');

        if ($listResponse->getStatusCode() === 404) {
            $this->markTestSkipped("My Location listing route 'corporateaccount/location/index' returned 404 in this environment; cannot verify location click-through.");
        }

        $this->assertSame(
            200,
            $listResponse->getStatusCode(),
            'My Location listing page did not return HTTP 200 for the Primary user.'
        );

        $listBody = (string) $listResponse->getBody();

        $this->assertStringNotContainsStringIgnoringCase(
            'no such entity with addressid',
            $listBody,
            'My Location listing page leaked a "No such entity with addressId" exception from LocationManagement.php.'
        );

        // 2. Extract location detail links/ids rendered on the listing page.
        preg_match_all('#location/view/id/(\d+)#i', $listBody, $matches);
        $locationIds = array_values(array_unique($matches[1] ?? []));

        if (empty($locationIds)) {
            $this->markTestSkipped('No location detail links were found on the My Location listing page; the test account may not have multiple locations configured as required by TI-0159 preconditions.');
        }

        $this->assertGreaterThanOrEqual(
            2,
            count($locationIds),
            'Expected at least two distinct locations for the Primary user per TI-0159 preconditions.'
        );

        // 3. Click through to each location detail and assert a clean response
        //    with populated Location Address and Location Contacts sections.
        foreach ($locationIds as $locationId) {
            $detailResponse = $this->client->get('corporateaccount/location/view/id/' . $locationId);

            $this->assertSame(
                200,
                $detailResponse->getStatusCode(),
                sprintf('Location detail view for location id %s did not return HTTP 200 (possible NoSuchEntityException crash).', $locationId)
            );

            $detailBody = (string) $detailResponse->getBody();

            $this->assertStringNotContainsStringIgnoringCase(
                'no such entity with addressid',
                $detailBody,
                sprintf('Location detail view for location id %s surfaced the "No such entity with addressId" regression from LocationManagement.php.', $locationId)
            );

            $this->assertStringNotContainsStringIgnoringCase(
                'NoSuchEntityException',
                $detailBody,
                sprintf('Location detail view for location id %s surfaced a NoSuchEntityException.', $locationId)
            );

            $this->assertStringContainsString(
                'Location Address',
                $detailBody,
                sprintf('Location detail view for location id %s is missing the "Location Address" section.', $locationId)
            );

            $this->assertStringContainsString(
                'Location Contacts',
                $detailBody,
                sprintf('Location detail view for location id %s is missing the "Location Contacts" section.', $locationId)
            );
        }
    }
}
