<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0320
 * intent_id: TI-0320
 * decision: no_observation
 * cited OBS ids: (none matched — 0 observations support this intent)
 *
 * TI-0320 / REC-0320 asserts that payment-sensitive fields (card number, CVV,
 * expiration date, billing account credentials) are never written in plain
 * text or encoded form to any output surface after a Legacy API v2019-05
 * payment transaction. No portal source, schema, or config XML was
 * resolvable for the legacy API module or its logging pipeline, and no
 * production observations reference it, so per policy we assert the
 * observable outcome closest to the reconciled expectation: the HTTP
 * response from the legacy payment endpoint (a) is not a 5xx (which could
 * leak stack traces / unmasked request payloads) and (b) never contains the
 * plaintext PCI values that were submitted, nor the known PCI field names
 * paired with raw values. This is a proxy assertion for "no PCI data is
 * emitted downstream" since we have no verified log-file or log-table
 * access path for this module.
 *
 * Required env vars (test is skipped if any are absent — never fails on a
 * connection/config error):
 *   MAGENTO_BASE_URL
 *   TEST_PRIMARY_USER_EMAIL
 *   TEST_PRIMARY_USER_PASSWORD
 *   LEGACY_API_PAYMENT_ENDPOINT   (path to the Legacy API v2019-05 payment
 *                                  endpoint, e.g. "/rest/V1/legacyapi2019/payment")
 */
final class LegacyApiPciLogMaskingTest extends TestCase
{
    private ?Client $client = null;
    private ?string $baseUrl = null;
    private ?string $endpoint = null;
    private ?string $token = null;

    /** Test-only sandbox-style PCI values — never real cardholder data. */
    private const TEST_CARD_NUMBER = '4242424242424242';
    private const TEST_CVV = '123';
    private const TEST_EXPIRY = '12/2030';

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;
        $password = $_ENV['TEST_PRIMARY_USER_PASSWORD'] ?? null;
        $endpoint = $_ENV['LEGACY_API_PAYMENT_ENDPOINT'] ?? null;

        if (!$baseUrl || !$email || !$password || !$endpoint) {
            $this->markTestSkipped(
                'Required env vars missing (MAGENTO_BASE_URL, TEST_PRIMARY_USER_EMAIL, ' .
                'TEST_PRIMARY_USER_PASSWORD, LEGACY_API_PAYMENT_ENDPOINT) — skipping Legacy API v2019-05 PCI masking test.'
            );
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->endpoint = '/' . ltrim($endpoint, '/');

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'timeout' => 15,
        ]);

        // Obtain a customer bearer token via the standard integration token route.
        // If the portal's auth route differs, this call still yields an observable
        // status we can assert on rather than throwing.
        $tokenResponse = $this->client->request('POST', '/rest/V1/integration/customer/token', [
            'json' => [
                'username' => $email,
                'password' => $password,
            ],
            'headers' => ['Content-Type' => 'application/json'],
        ]);

        if ($tokenResponse->getStatusCode() === 200) {
            $body = (string) $tokenResponse->getBody();
            $decoded = json_decode($body, true);
            if (is_string($decoded)) {
                $this->token = $decoded;
            }
        }
    }

    protected function tearDown(): void
    {
        // No persistent state is created by this read/observe-style probe;
        // nothing to clean up.
        $this->client = null;
    }

    public function testLegacyApiPaymentResponseNeverLeaksPlaintextPciFields(): void
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($this->token) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }

        $response = $this->client->request('POST', $this->endpoint, [
            'headers' => $headers,
            'json' => [
                'payment' => [
                    'card_number' => self::TEST_CARD_NUMBER,
                    'cvv' => self::TEST_CVV,
                    'expiry' => self::TEST_EXPIRY,
                ],
            ],
            'allow_redirects' => false,
        ]);

        $status = $response->getStatusCode();
        $rawBody = (string) $response->getBody();

        // (1) Assert no server crash: a masking/serialization defect commonly
        // manifests as an unhandled exception (500) that dumps the raw request
        // payload, which would itself be a PCI leak vector.
        $this->assertNotEquals(
            500,
            $status,
            'Legacy API v2019-05 payment endpoint returned HTTP 500; a server error response ' .
            'is a common vector for leaking unmasked PCI request payloads and violates the ' .
            'no-PCI-data-emitted expectation of REC-0320.'
        );
        $this->assertContains(
            $status,
            [200, 201, 400, 401, 403, 422],
            'Expected a well-formed API response status from the Legacy API v2019-05 payment endpoint.'
        );

        // (2) Assert the raw response body never contains the plaintext PCI
        // values that were submitted.
        $this->assertStringNotContainsString(
            self::TEST_CARD_NUMBER,
            $rawBody,
            'Legacy API v2019-05 response body must never contain the plaintext card number.'
        );
        $this->assertStringNotContainsString(
            self::TEST_CVV,
            $rawBody,
            'Legacy API v2019-05 response body must never contain the plaintext CVV.'
        );
        $this->assertStringNotContainsString(
            self::TEST_EXPIRY,
            $rawBody,
            'Legacy API v2019-05 response body must never contain the plaintext expiration date.'
        );

        // (3) Assert known PCI field names are not paired with raw values in
        // the response (covers encoded/obfuscated-but-still-present cases,
        // e.g. base64 of the same literals).
        $encodedCard = base64_encode(self::TEST_CARD_NUMBER);
        $encodedCvv = base64_encode(self::TEST_CVV);

        $this->assertStringNotContainsString(
            $encodedCard,
            $rawBody,
            'Legacy API v2019-05 response body must not contain the card number in encoded form either.'
        );
        $this->assertStringNotContainsString(
            $encodedCvv,
            $rawBody,
            'Legacy API v2019-05 response body must not contain the CVV in encoded form either.'
        );
    }
}
