<?php
/**
 * rec_id: REC-0110
 * intent_id: TI-0110
 * decision: no_observation
 * Cited observations: (none)
 *
 * Reconciled behavior under test: After the Primary user submits a
 * location closure request under Account Services, a confirmation email
 * is dispatched to the user containing a prompt asking for a valid reason
 * for closing the location, rendered from the designated closure-request
 * email template.
 *
 * GROUNDING NOTE: no email-transport class, email log table, or
 * closure-request .html template file was present in the resolved source
 * for this behavior, so this test does not (and cannot, without
 * fabricating an unshown internal) inspect the rendered email body copy.
 * Instead it grounds its assertions in the two real artifacts that ARE
 * shown to govern the closure-request confirmation-email flow:
 *   - app/code/Venture7/AccountService/etc/adminhtml/system.xml
 *     section "v7accountservice", group "closure_request", fields
 *     "email" ("Send Emails To") and "future_days"
 *     (validate-digits validate-not-negative-number) -- these must be
 *     configured for the closure-request email flow to be "configured
 *     and active in the system" per the intent's precondition.
 *   - app/code/Venture7/AccountService/etc/db_schema.xml table
 *     venture7_account_closure_request -- the persisted record the
 *     submission flow writes, which the confirmation-email dispatch
 *     depends on (recipient captured in owner_email).
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;

class AccountServiceClosureRequestEmailConfigTest extends TestCase
{
    private ?\PDO $pdo = null;
    private string $prefix = '';

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (!isset($_ENV[$var]) || $_ENV[$var] === '') {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['TEST_DB_HOST'], $_ENV['TEST_DB_NAME']);
        $this->pdo = new \PDO($dsn, $_ENV['TEST_DB_USER'], $_ENV['TEST_DB_PASS'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    /**
     * Config path 'v7accountservice/closure_request/email' (system.xml
     * group "closure_request", field "email", label "Send Emails To") must
     * hold a non-empty recipient value for the closure-request
     * confirmation-email flow to be considered "configured and active in
     * the system" per the intent's precondition.
     */
    public function testClosureRequestEmailRecipientConfigIsPresentAndNonEmpty(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT value FROM core_config_data WHERE path = :path AND scope = 'default' ORDER BY config_id DESC LIMIT 1"
        );
        $stmt->execute(['path' => 'v7accountservice/closure_request/email']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected a core_config_data row for path 'v7accountservice/closure_request/email' " .
            "(declared in Venture7_AccountService adminhtml/system.xml, group closure_request, field email); " .
            "none found, so the closure-request confirmation-email flow is not configured."
        );
        $this->assertNotSame(
            '',
            trim((string) $row['value']),
            "core_config_data path 'v7accountservice/closure_request/email' exists but is empty; " .
            "the closure-request confirmation email cannot be considered active with no recipient configured."
        );
    }

    /**
     * Config path 'v7accountservice/closure_request/future_days' (system.xml
     * field validated with 'validate-digits validate-not-negative-number')
     * must hold a non-negative integer, confirming the closure_request
     * config group is actively configured rather than left unset.
     */
    public function testClosureRequestFutureDaysConfigIsPresentAndNumeric(): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT value FROM core_config_data WHERE path = :path AND scope = 'default' ORDER BY config_id DESC LIMIT 1"
        );
        $stmt->execute(['path' => 'v7accountservice/closure_request/future_days']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertIsArray(
            $row,
            "Expected a core_config_data row for path 'v7accountservice/closure_request/future_days' " .
            "(declared in Venture7_AccountService adminhtml/system.xml, group closure_request, field future_days)."
        );
        $this->assertMatchesRegularExpression(
            '/^\\d+$/',
            trim((string) $row['value']),
            "Path 'v7accountservice/closure_request/future_days' must be a non-negative integer per its " .
            "'validate-digits validate-not-negative-number' validation rule; got '{$row['value']}'."
        );
    }

    /**
     * The persistence target for a submitted closure request,
     * venture7_account_closure_request, must exist with the columns shown
     * in db_schema.xml. This is the record the confirmation-email flow is
     * built on top of.
     */
    public function testAccountClosureRequestTableHasExpectedColumns(): void
    {
        $table = $this->prefix . 'venture7_account_closure_request';
        $expectedColumns = [
            'entity_id',
            'company_id',
            'location_id',
            'customer_id',
            'contact_firstname',
            'contact_lastname',
            'contact_telephone',
            'tank_quantity',
            'pickup_date',
            'is_own_date',
            'tank_pickup_detail',
            'tank_empty_detail',
            'is_transfer_ownership',
            'owner_email',
            'owner_telephone',
        ];

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute(['schema' => $_ENV['TEST_DB_NAME'], 'table' => $table]);
        $actualColumns = array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'COLUMN_NAME');

        $this->assertNotEmpty(
            $actualColumns,
            "Table '{$table}' was not found in information_schema for database '{$_ENV['TEST_DB_NAME']}'."
        );

        foreach ($expectedColumns as $column) {
            $this->assertContains(
                $column,
                $actualColumns,
                "Column '{$column}' declared in Venture7/AccountService/etc/db_schema.xml for table " .
                "'venture7_account_closure_request' was not found in the live schema."
            );
        }
    }

    /**
     * A previously-submitted closure request must carry a non-empty
     * owner_email -- the grounded column the confirmation-email dispatch
     * flow depends on to know who to send the reason-prompt confirmation
     * to. This does not (and, per the source shown, cannot) inspect the
     * rendered email body itself.
     */
    public function testMostRecentClosureRequestHasRecipientEmailCaptured(): void
    {
        $table = $this->prefix . 'venture7_account_closure_request';

        $stmt = $this->pdo->prepare("SELECT owner_email, contact_firstname FROM {$table} ORDER BY entity_id DESC LIMIT 1");
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "No rows exist in '{$table}'. Per the intent's precondition (an account with at least one active " .
            "location eligible for closure), a closure request submitted by the onboarded Primary user is " .
            "expected to be persisted here before the confirmation email can be dispatched."
        );

        $this->assertNotSame(
            '',
            trim((string) $row['owner_email']),
            "Most recent row in '{$table}' has an empty owner_email; the confirmation-email flow has no " .
            "address to dispatch the closure-request reason prompt to."
        );
    }
}
