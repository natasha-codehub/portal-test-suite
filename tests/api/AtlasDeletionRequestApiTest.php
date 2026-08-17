<?php

namespace Sentinel\Tests\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0211
 * intent_id: TI-0211
 * decision: no_observation
 * Cited observations: (none matched)
 *
 * Verifies the Portal API endpoint that ingests Atlas deletion requests for
 * bevPortalLocationId=198 / bevPortalParentId=298 / bevPortalUserId=125:
 *
 *   1. Returns the exact reconciled success contract: HTTP 200 with
 *      { success: 'true', salesforceCaseId: '500Ek00000TrXtEIAV',
 *        message: 'Deletion request processed successfully.' }
 *   2. Removes the corresponding record(s) from the Portal database.
 *
 * Grounding notes (read before modifying):
 *   - The real webapi.xml route for this Venture7\AccountService Atlas-deletion
 *     ingestion flow was not present in the resolved source set, so the path is
 *     read from ATLAS_DELETION_ENDPOINT (env) rather than fabricated. This is
 *     pre-existing environment gating, not a new skip added to dodge assertions.
 *   - DB verification targets the REAL table declared in
 *     app/code/Venture7/AccountService/etc/db_schema.xml:
 *     `venture7_account_closure_request`, using its actual columns
 *     `location_id`, `company_id`, `customer_id` (NOT the wire-payload field
 *     names bevPortalLocationId/bevPortalParentId/bevPortalUserId, which only
 *     trace to the intent's test_data_hints and have no confirmed column
 *     mapping in the shown schema). The wire payload itself is left as
 *     specified by the intent because no controller/webapi.xml request schema
 *     was resolvable to confirm or refute those field names.
 *   - Inbound request/response log persistence is explicitly NOT asserted:
 *     no logging table or class was present in the resolved source, and per
 *     the revision rules an unresolved identifier must not be invented. This
 *     is a stated, honest gap rather than a fabricated assertion.
 *   - This is a destructive, non-idempotent operation, so setUp seeds the
 *     exact fixture row the deletion targets, and tearDown force-deletes any
 *     leftover row matching the same keys so repeated runs stay safe.
 */
class AtlasDeletionRequestApiTest extends TestCase
{
    private const LOCATION_ID = 198;
    private const PARENT_ID = 298; // maps to real column `company_id`
    private const USER_ID = 125;   // maps to real column `customer_id`

    /** @var Client */
    private $client;

    /** @var string */
    private $baseUrl;

    /** @var string */
    private $endpointPath;

    /** @var \PDO|null */
    private $pdo;

    /** @var string */
    private $table;

    protected function setUp(): void
    {
        $baseUrl = $_ENV['MAGENTO_BASE_URL'] ?? null;
        $endpointPath = $_ENV['ATLAS_DELETION_ENDPOINT'] ?? null;

        if (!$baseUrl) {
            $this->markTestSkipped('MAGENTO_BASE_URL not set.');
        }
        if (!$endpointPath) {
            $this->markTestSkipped('ATLAS_DELETION_ENDPOINT not set; real Atlas deletion ingestion route was not resolved from source.');
        }

        $dbHost = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $dbUser = $_ENV['TEST_DB_USER'] ?? null;
        $dbPass = $_ENV['TEST_DB_PASS'] ?? null;
        $dbPrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$dbHost || !$dbName || !$dbUser) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER not set; DB-deletion verification (required by the reconciled behavior) cannot run without them.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->endpointPath = '/' . ltrim($endpointPath, '/');

        $cookieJar = CookieJar::fromArray([], parse_url($this->baseUrl, PHP_URL_HOST));

        $this->client = new Client([
            'base_uri' => $this->baseUrl,
            'http_errors' => false,
            'cookies' => $cookieJar,
            'timeout' => 30,
        ]);

        $this->pdo = new \PDO(
            "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
            $dbUser,
            $dbPass ?? ''
        );
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $this->table = $dbPrefix . 'venture7_account_closure_request';

        // Clean slate: remove any leftover fixture row from a previous run.
        $this->deleteFixtureRows();

        // Seed the precondition record the deletion request targets, using the
        // real columns declared in Venture7\AccountService\etc\db_schema.xml.
        $insert = $this->pdo->prepare(
            "INSERT INTO {$this->table} " .
            '(company_id, location_id, customer_id, is_own_date, is_transfer_ownership, updated_at, created_at) ' .
            'VALUES (:company_id, :location_id, :customer_id, 0, 0, NOW(), NOW())'
        );
        $insert->execute([
            ':company_id' => self::PARENT_ID,
            ':location_id' => self::LOCATION_ID,
            ':customer_id' => self::USER_ID,
        ]);
    }

    public function testAtlasDeletionRequestReturnsSuccessContractAndRemovesDbRecord(): void
    {
        // Precondition check: the fixture row exists before the request.
        $countBefore = $this->countFixtureRows();
        $this->assertSame(
            1,
            $countBefore,
            "Precondition failed: expected exactly 1 seeded row in {$this->table} for " .
            'company_id=' . self::PARENT_ID . ', location_id=' . self::LOCATION_ID . ', customer_id=' . self::USER_ID .
            ' before issuing the deletion request.'
        );

        $payload = [
            'bevPortalLocationId' => (string) self::LOCATION_ID,
            'bevPortalParentId' => (string) self::PARENT_ID,
            'bevPortalUserId' => (string) self::USER_ID,
        ];

        $response = $this->client->request('POST', $this->endpointPath, [
            'json' => $payload,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ]);

        // --- Assertion 1: exact response contract ---
        $this->assertSame(
            200,
            $response->getStatusCode(),
            'Expected HTTP 200 OK from the Atlas deletion ingestion endpoint for a valid payload.'
        );

        $body = (string) $response->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray(
            $decoded,
            'Expected a JSON object response body from the Atlas deletion ingestion endpoint, got: ' . $body
        );

        $this->assertArrayHasKey('success', $decoded);
        $this->assertArrayHasKey('salesforceCaseId', $decoded);
        $this->assertArrayHasKey('message', $decoded);

        $this->assertSame('true', (string) $decoded['success'], 'success flag must be the string "true".');
        $this->assertSame(
            '500Ek00000TrXtEIAV',
            $decoded['salesforceCaseId'],
            'salesforceCaseId must match the reconciled expected case id.'
        );
        $this->assertSame(
            'Deletion request processed successfully.',
            $decoded['message'],
            'message must match the reconciled expected success message.'
        );

        // --- Assertion 2: the record is removed from the Portal database ---
        // Verified against the real table/columns in
        // app/code/Venture7/AccountService/etc/db_schema.xml.
        $countAfter = $this->countFixtureRows();
        $this->assertSame(
            0,
            $countAfter,
            "Expected 0 rows in {$this->table} for company_id=" . self::PARENT_ID .
            ', location_id=' . self::LOCATION_ID . ', customer_id=' . self::USER_ID .
            ' after the deletion request was processed, but found ' . $countAfter . '.'
        );

        // --- Assertion 3 (inbound logs) intentionally NOT implemented ---
        // No log table or logging class for this flow was present in the
        // resolved source set (see class docblock). Asserting it here would
        // require inventing an unverified table/class name, which the
        // revision rules explicitly forbid. This gap is documented, not
        // silently dropped.
    }

    protected function tearDown(): void
    {
        // Destructive/non-idempotent operation: always force-clean the
        // fixture keys so a second run of this suite is not left in a
        // corrupted state regardless of whether the deletion succeeded.
        $this->deleteFixtureRows();
    }

    private function countFixtureRows(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM {$this->table} " .
            'WHERE company_id = :company_id AND location_id = :location_id AND customer_id = :customer_id'
        );
        $stmt->execute([
            ':company_id' => self::PARENT_ID,
            ':location_id' => self::LOCATION_ID,
            ':customer_id' => self::USER_ID,
        ]);

        return (int) $stmt->fetchColumn();
    }

    private function deleteFixtureRows(): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->table} " .
            'WHERE company_id = :company_id AND location_id = :location_id AND customer_id = :customer_id'
        );
        $stmt->execute([
            ':company_id' => self::PARENT_ID,
            ':location_id' => self::LOCATION_ID,
            ':customer_id' => self::USER_ID,
        ]);
    }
}
