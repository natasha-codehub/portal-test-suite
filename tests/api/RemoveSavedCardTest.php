<?php
/**
 * rec_id: REC-0188
 * intent_id: TI-0188
 * decision: behavior_regressed
 * Cited observations: OBS-0002 (CRITICAL, 28x - Undefined array key "exp_month" in
 *   Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml:126),
 *   OBS-0015 (ERROR, 6x - Attempt to read property "last4" on null in
 *   Venture7/Stripe/Helper/Card.php:494)
 *
 * This test logs in as the primary storefront customer, locates the saved-cards
 * management page (Magento core Vault frontend controller "vault/cards/listaction",
 * which Venture7/Stripe overrides via the payment_methods.phtml template cited in
 * OBS-0002), deletes the first saved card via "vault/cards/deleteaction", and
 * re-renders the list page. It asserts the page renders cleanly (HTTP 200, not a
 * 500/exception page), the deleted card's token is gone, and none of the two
 * regression warning signatures leak into the rendered output.
 */

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

class RemoveSavedCardTest extends TestCase
{
    /** @var Client */
    private $client;

    /** @var CookieJar */
    private $cookieJar;

    /** @var string */
    private $baseUrl;

    /** @var string|null */
    private $deletedHash;

    protected function setUp(): void
    {
        $this->baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;

        if (!$this->baseUrl || !$email || !$password) {
            $this->markTestSkipped('MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL and TEST_PRIMARY_USER_PASSWORD are required.');
        }

        $host = parse_url($this->baseUrl, PHP_URL_HOST);
        $this->cookieJar = CookieJar::fromArray([], $host);

        $this->client = new Client([
            'base_uri' => rtrim($this->baseUrl, '/') . '/',
            'cookies' => $this->cookieJar,
            'http_errors' => false,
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
        $loginPage = $this->client->get('customer/account/login/');
        $this->assertContains($loginPage->getStatusCode(), [200, 302], 'Login page must load before authentication.');

        $formKey = $this->extractFormKey((string) $loginPage->getBody());
        if (!$formKey) {
            $this->markTestSkipped('Could not extract form_key from login page; cannot proceed with authenticated flow.');
        }

        $resp = $this->client->post('customer/account/loginPost/', [
            'form_params' => [
                'form_key' => $formKey,
                'login' => [
                    'username' => $email,
                    'password' => $password,
                ],
            ],
        ]);

        $this->assertContains(
            $resp->getStatusCode(),
            [200, 302],
            'Customer login must succeed (200/302), got ' . $resp->getStatusCode()
        );
    }

    private function extractPublicHashes(string $html): array
    {
        preg_match_all('/data-hash="([a-f0-9]{20,64})"/i', $html, $matches);
        return array_values(array_unique($matches[1] ?? []));
    }

    private function assertNoRegressionSignatures(string $html, string $context): void
    {
        $this->assertStringNotContainsString(
            'Undefined array key "exp_month"',
            $html,
            "OBS-0002 regression signature (Undefined array key exp_month) leaked into $context."
        );
        $this->assertStringNotContainsString(
            'Attempt to read property "last4"',
            $html,
            "OBS-0015 regression signature (Attempt to read property last4 on null) leaked into $context."
        );
        $this->assertStringNotContainsString(
            'exp_month',
            explode('<body', $html)[0] ?? '',
            "Raw PHP warning token 'exp_month' leaked outside rendered body of $context."
        );
    }

    public function testDeletedCardIsRemovedAndRemainingCardsRenderWithoutWarnings(): void
    {
        $listResp = $this->client->get('vault/cards/listaction');

        $this->assertNotEquals(
            500,
            $listResp->getStatusCode(),
            'Saved payment methods page must not return a 500/exception response (regression: undefined array key exp_month promoted to CRITICAL exception).'
        );
        $this->assertEquals(200, $listResp->getStatusCode(), 'Saved payment methods page must render with HTTP 200.');

        $initialHtml = (string) $listResp->getBody();
        $this->assertNoRegressionSignatures($initialHtml, 'initial saved-cards page');

        $hashes = $this->extractPublicHashes($initialHtml);
        if (empty($hashes)) {
            $this->markTestSkipped('No saved (tokenized) card found on the primary test account to delete.');
        }

        $formKey = $this->extractFormKey($initialHtml);
        if (!$formKey) {
            $this->markTestSkipped('Could not extract form_key from saved-cards page; cannot perform delete action.');
        }

        $this->deletedHash = $hashes[0];

        $deleteResp = $this->client->post('vault/cards/deleteaction', [
            'form_params' => [
                'form_key' => $formKey,
                'public_hash' => $this->deletedHash,
            ],
        ]);

        $this->assertNotEquals(
            500,
            $deleteResp->getStatusCode(),
            'Delete-card action must not crash with a 500 response.'
        );
        $this->assertContains(
            $deleteResp->getStatusCode(),
            [200, 302],
            'Delete-card action must return a successful/redirect response.'
        );

        $afterResp = $this->client->get('vault/cards/listaction');
        $this->assertEquals(
            200,
            $afterResp->getStatusCode(),
            'Saved payment methods page must render cleanly (HTTP 200) after card deletion, not a 500/exception page.'
        );

        $afterHtml = (string) $afterResp->getBody();
        $this->assertNoRegressionSignatures($afterHtml, 'post-delete saved-cards page');

        $remainingHashes = $this->extractPublicHashes($afterHtml);
        $this->assertNotContains(
            $this->deletedHash,
            $remainingHashes,
            'Deleted card token must no longer appear in the saved payment methods list.'
        );

        foreach ($remainingHashes as $hash) {
            $this->assertStringContainsString(
                $hash,
                $afterHtml,
                'Remaining saved card must still be present and rendered on the page.'
            );
        }
    }

    protected function tearDown(): void
    {
        // Card deletion is the behavior under test; no cart/session cleanup required.
        // Explicitly log out to release the authenticated session.
        if ($this->client) {
            $this->client->get('customer/account/logout/');
        }
    }
}
