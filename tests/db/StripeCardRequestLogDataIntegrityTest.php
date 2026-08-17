<?php
/**
 * rec_id: REC-0002
 * intent_id: TI-0002
 * decision: behavior_regressed
 * Cited OBS: OBS-0015, OBS-0002
 *
 * Regression target: Venture7/Stripe/Helper/Card.php reads ->last4 on a null
 * card object, and Venture7/Stripe/view/frontend/templates/customer/payment_methods.phtml
 * reads an undefined 'exp_month' array key, both indicating that card detail
 * data (last4/exp_month/exp_year) is sometimes missing/malformed when the
 * card details step renders during onboarding.
 *
 * This test asserts directly against the real, schema-declared
 * venture7_stripe_request_log table (app/code/Venture7/Stripe/etc/db_schema.xml)
 * that successful Stripe card-related request/response log rows for the test
 * customer actually contain populated, well-formed last4/exp_month/exp_year
 * values -- the concrete data condition the reconciled behavior requires and
 * that the cited warnings show is being violated in production.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

class StripeCardRequestLogDataIntegrityTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $table = '';
    private string $customerEmail = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $email = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required DB env vars (TEST_DB_HOST, TEST_DB_NAME, TEST_DB_USER, TEST_DB_PASS) are not set.');
        }
        if (!$email) {
            $this->markTestSkipped('TEST_PRIMARY_USER_EMAIL is not set; cannot locate the test customer\'s Stripe request log rows.');
        }

        $this->customerEmail = $email;
        $this->table = $prefix . 'venture7_stripe_request_log';

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Recursively search a decoded JSON array for a key, returning whether it
     * was found and its value (value may legitimately be found=true, value=null
     * if explicitly set to null -- which is itself the bug condition).
     */
    private function locateKey(array $data, string $key): array
    {
        if (array_key_exists($key, $data)) {
            return ['found' => true, 'value' => $data[$key]];
        }
        foreach ($data as $value) {
            if (is_array($value)) {
                $result = $this->locateKey($value, $key);
                if ($result['found']) {
                    return $result;
                }
            }
        }
        return ['found' => false, 'value' => null];
    }

    /**
     * Confirms the schema-declared columns this test depends on actually exist
     * on venture7_stripe_request_log (grounded in Venture7/Stripe/etc/db_schema.xml).
     */
    public function testRequestLogTableHasExpectedCardDataColumns(): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = ? AND table_name = ?'
        );
        $dbName = $_ENV['TEST_DB_NAME'];
        $stmt->execute([$dbName, $this->table]);
        $columns = $stmt->fetchAll(PDO::FETCH_COLUMN, 0);

        $this->assertNotEmpty(
            $columns,
            "Table {$this->table} was not found in information_schema for database {$dbName}."
        );

        foreach (['activity_type', 'response_body', 'response_code', 'customer_email', 'error_message', 'request_payload'] as $expectedColumn) {
            $this->assertContains(
                $expectedColumn,
                $columns,
                "Expected column '{$expectedColumn}' declared in Venture7/Stripe/etc/db_schema.xml to exist on {$this->table}."
            );
        }
    }

    /**
     * Asserts that successful Stripe card-related log rows for the test
     * customer contain fully populated, well-formed last4/exp_month/exp_year
     * card detail fields and no stored error message -- the positive data
     * condition the reconciled behavior requires, which fails when the
     * regression (null card object / missing exp_month key) is present.
     */
    public function testCardDetailFieldsArePopulatedInSuccessfulLogRows(): void
    {
        $sql = "SELECT log_id, activity_type, response_body, response_code, error_message
                FROM {$this->table}
                WHERE customer_email = :email
                  AND response_code = 200
                  AND activity_type IN ('add_card', 'pay_now', 'checkout', 'onboarding', 'wallet_update')
                ORDER BY created_at DESC
                LIMIT 10";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':email', $this->customerEmail);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertGreaterThan(
            0,
            count($rows),
            "Expected at least one successful (response_code=200) card-related row in {$this->table} for customer {$this->customerEmail}; none found, indicating card details were never successfully logged/loaded for this test account."
        );

        foreach ($rows as $row) {
            $logId = $row['log_id'];

            $this->assertTrue(
                empty($row['error_message']),
                "Row log_id={$logId}: error_message must be empty for a response_code=200 Stripe request, got: " . var_export($row['error_message'], true)
            );

            $this->assertNotEmpty(
                $row['response_body'],
                "Row log_id={$logId}: response_body must not be empty for a successful Stripe card request."
            );

            $decoded = json_decode((string) $row['response_body'], true);
            $this->assertSame(
                JSON_ERROR_NONE,
                json_last_error(),
                "Row log_id={$logId}: response_body must be valid JSON, got json_last_error(): " . json_last_error_msg()
            );
            $this->assertIsArray($decoded, "Row log_id={$logId}: decoded response_body must be an array/object.");

            $last4 = $this->locateKey($decoded, 'last4');
            $this->assertTrue(
                $last4['found'],
                "Row log_id={$logId}: response_body JSON must contain a 'last4' key (regression: Card.php reads ->last4 on null, OBS-0015)."
            );
            $this->assertNotNull(
                $last4['value'],
                "Row log_id={$logId}: 'last4' must not be null (regression: Attempt to read property 'last4' on null, OBS-0015)."
            );
            $this->assertMatchesRegularExpression(
                '/^\d{4}$/',
                (string) $last4['value'],
                "Row log_id={$logId}: 'last4' must be a 4-digit string, got: " . var_export($last4['value'], true)
            );

            $expMonth = $this->locateKey($decoded, 'exp_month');
            $this->assertTrue(
                $expMonth['found'],
                "Row log_id={$logId}: response_body JSON must contain an 'exp_month' key (regression: Undefined array key 'exp_month' in payment_methods.phtml, OBS-0002)."
            );
            $this->assertNotNull(
                $expMonth['value'],
                "Row log_id={$logId}: 'exp_month' must not be null."
            );
            $this->assertTrue(
                is_numeric($expMonth['value']) && (int) $expMonth['value'] >= 1 && (int) $expMonth['value'] <= 12,
                "Row log_id={$logId}: 'exp_month' must be numeric and between 1 and 12, got: " . var_export($expMonth['value'], true)
            );

            $expYear = $this->locateKey($decoded, 'exp_year');
            $this->assertTrue(
                $expYear['found'],
                "Row log_id={$logId}: response_body JSON must contain an 'exp_year' key."
            );
            $this->assertNotNull(
                $expYear['value'],
                "Row log_id={$logId}: 'exp_year' must not be null."
            );
            $this->assertMatchesRegularExpression(
                '/^(19|20)\d{2}$/',
                (string) $expYear['value'],
                "Row log_id={$logId}: 'exp_year' must be a plausible 4-digit year, got: " . var_export($expYear['value'], true)
            );
        }
    }
}
