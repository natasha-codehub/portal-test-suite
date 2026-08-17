<?php

namespace Sentinel\Tests\Api;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client;

/**
 * rec_id: REC-0045
 * intent_id: TI-0045
 * decision: behavior_regressed
 * Cited observations: OBS-0015 (Warning: Attempt to read property "last4" on null in
 *   Venture7/Stripe/Helper/Card.php:494), OBS-0038 ("The chosen PaymentMethod cannot be
 *   processed"), OBS-0055 ("diffrent card" INFO marker, wallet feature area).
 *
 * Flow under test: Primary user logs in, adds a product to cart, and places an order
 * using a Sub-user's saved Stripe wallet card. This test asserts the reconciled
 * (correct) behavior: the Sub-user's stored card resolves with real card details
 * (no null last4) and the order completes without the null-property warning or the
 * "PaymentMethod cannot be processed" error surfacing in the response.
 */
class SubUserWalletCheckoutTest extends TestCase
{
    private Client $client;
    private string $baseUrl;
    private ?string $customerToken = null;
    private ?string $createdCartId = null;

    protected function setUp(): void
    {
        $required = [
            'MAGENTO_BASE_URL',
            'TEST_PRIMARY_USER_EMAIL',
            'TEST_PRIMARY_USER_PASSWORD',
            'TEST_SUBUSER_STRIPE_TOKEN',
            'TEST_PRODUCT_SKU',
        ];
        foreach ($required as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->baseUrl = rtrim($_ENV['MAGENTO_BASE_URL'], '/');
        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 30,
        ]);
    }

    protected function tearDown(): void
    {
        // Best-effort cart cleanup; placed orders are left intact for audit/reconciliation.
        if ($this->createdCartId && $this->customerToken) {
            $this->client->request('DELETE', '/rest/V1/carts/mine/items/0', [
                'headers' => ['Authorization' => 'Bearer ' . $this->customerToken],
            ]);
        }
    }

    private function authAsPrimary(): string
    {
        $response = $this->client->request('POST', '/rest/V1/integration/customer/token', [
            'json' => [
                'username' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                'password' => $_ENV['TEST_PRIMARY_USER_PASSWORD'],
            ],
        ]);

        $this->assertSame(200, $response->getStatusCode(), 'Primary user login must succeed to run this checkout flow.');
        $token = json_decode((string)$response->getBody(), true);
        $this->assertIsString($token, 'Customer token endpoint must return a token string.');

        return $token;
    }

    public function testPrimaryUserWalletCardFromSubUserRendersAndOrderCompletesCleanly(): void
    {
        $this->customerToken = $this->authAsPrimary();
        $authHeader = ['Authorization' => 'Bearer ' . $this->customerToken];

        // --- Step 1: Sub-user's stored Stripe wallet card must resolve with real details ---
        // (Regression target: Venture7/Stripe/Helper/Card.php:494 "Attempt to read property
        // 'last4' on null" when the Primary resolves a Sub-user-owned card.)
        $tokensResponse = $this->client->request('GET', '/rest/V1/vault/payment-tokens', [
            'headers' => $authHeader,
        ]);
        $this->assertContains(
            $tokensResponse->getStatusCode(),
            [200],
            'Vault payment-tokens endpoint must return 200 for the Primary user.'
        );

        $tokensBody = (string)$tokensResponse->getBody();
        $tokens = json_decode($tokensBody, true);
        $this->assertIsArray($tokens, 'Payment tokens response must decode to an array.');

        $subUserToken = null;
        foreach ($tokens as $token) {
            if (isset($token['public_hash']) && $token['public_hash'] === $_ENV['TEST_SUBUSER_STRIPE_TOKEN']) {
                $subUserToken = $token;
                break;
            }
        }

        $this->assertNotNull(
            $subUserToken,
            'The Sub-user\'s saved Stripe wallet card (TEST_SUBUSER_STRIPE_TOKEN) must be visible/accessible to the Primary user.'
        );

        $this->assertArrayHasKey('details', $subUserToken, 'Wallet token entry must carry a details payload.');
        $details = json_decode((string)$subUserToken['details'], true);
        $this->assertIsArray($details, 'Card details JSON must decode successfully (not null).');

        $last4Candidate = $details['maskedCC'] ?? $details['last4'] ?? null;
        $this->assertNotNull(
            $last4Candidate,
            'Card last4/maskedCC must not be null — regression OBS-0015 shows Card.php:494 reading last4 off a null card.'
        );
        $this->assertNotSame('', trim((string)$last4Candidate), 'Card last4/maskedCC must not be blank.');

        // --- Step 2: build a cart as the Primary user ---
        $cartResponse = $this->client->request('POST', '/rest/V1/carts/mine', [
            'headers' => $authHeader,
        ]);
        $this->assertSame(200, $cartResponse->getStatusCode(), 'Cart creation must succeed for the Primary user.');
        $this->createdCartId = trim((string)$cartResponse->getBody(), "\"\n ");

        $addItemResponse = $this->client->request('POST', '/rest/V1/carts/mine/items', [
            'headers' => $authHeader,
            'json' => [
                'cartItem' => [
                    'sku' => $_ENV['TEST_PRODUCT_SKU'],
                    'qty' => 1,
                    'quote_id' => $this->createdCartId,
                ],
            ],
        ]);
        $this->assertSame(200, $addItemResponse->getStatusCode(), 'Adding the test product to the Primary user\'s cart must succeed.');

        // --- Step 3: place the order using the Sub-user's wallet card ---
        $paymentResponse = $this->client->request('POST', '/rest/V1/carts/mine/payment-information', [
            'headers' => $authHeader,
            'json' => [
                'billingAddress' => [
                    'region' => 'CA',
                    'region_id' => 12,
                    'country_id' => 'US',
                    'street' => ['1 Wallet Test Street'],
                    'company' => 'EspriGas Test Co',
                    'telephone' => '5555555555',
                    'postcode' => '90001',
                    'city' => 'Los Angeles',
                    'firstname' => 'Primary',
                    'lastname' => 'Tester',
                    'email' => $_ENV['TEST_PRIMARY_USER_EMAIL'],
                ],
                'paymentMethod' => [
                    'method' => 'stripe_payments',
                    'additional_data' => [
                        'payment_method_token' => $_ENV['TEST_SUBUSER_STRIPE_TOKEN'],
                    ],
                ],
            ],
        ]);

        $paymentBody = (string)$paymentResponse->getBody();

        // Regression guards (OBS-0038, OBS-0015, OBS-0055): none of these strings may
        // appear anywhere in the checkout/payment response.
        $this->assertStringNotContainsString(
            'cannot be processed',
            $paymentBody,
            'Order placement must not fail with "The chosen PaymentMethod cannot be processed" (OBS-0038).'
        );
        $this->assertStringNotContainsString(
            'Attempt to read property',
            $paymentBody,
            'Order placement must not surface the null "last4" property warning from Card.php (OBS-0015).'
        );

        $this->assertSame(
            200,
            $paymentResponse->getStatusCode(),
            'Placing the order with the Sub-user\'s saved Stripe wallet card must succeed for the Primary user. Body: ' . $paymentBody
        );

        $orderId = json_decode($paymentBody, true);
        $this->assertNotNull($orderId, 'Successful checkout must return an order increment id, not null.');
        $this->assertMatchesRegularExpression(
            '/^[A-Za-z0-9\-]+$/',
            (string)$orderId,
            'Order id returned from payment-information must be a well-formed order increment id.'
        );
    }
}
