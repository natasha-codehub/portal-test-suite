<?php
/**
 * rec_id: REC-0105
 * intent_id: TI-0105
 * decision: no_observation
 * cited OBS ids: (none matched — OBS-0001, OBS-0016 considered and excluded per reconciliation)
 *
 * Behavior under test: Upon submission of the onboarding form with 'Apply for Credit' selected,
 * a notification email is automatically dispatched to relevant client-side personnel. This is
 * gated by the Venture7_BusinessAccount module's system.xml config fields:
 *   - v7businessaccount/general/is_send_email (Yes/No toggle)
 *   - v7businessaccount/general/email (semicolon-separated recipient list)
 * This test asserts the persisted configuration in core_config_data enables and targets this
 * email dispatch, which is a precondition for the described behavior to occur at all.
 */

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;
use PDO;

class ApplyForCreditEmailConfigTest extends TestCase
{
    /** @var PDO */
    private $pdo;

    /** @var string */
    private $prefix;

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;
        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        if (!$host || !$dbName || !$user) {
            $this->markTestSkipped('Database environment variables are not fully configured.');
            return;
        }

        try {
            $this->pdo = new PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
                $user,
                $pass,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Unable to connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    public function testApplyForCreditEmailDispatchIsEnabledAndConfigured(): void
    {
        $table = $this->prefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT config_id, scope, scope_id, value FROM {$table} WHERE path = :path ORDER BY scope_id ASC"
        );

        // Assert the send-email toggle is enabled (value '1') for the general/default scope,
        // or for a website scope covering the relevant affiliate storefront.
        $stmt->execute(['path' => 'v7businessaccount/general/is_send_email']);
        $toggleRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $toggleRows,
            "Expected a core_config_data row for path 'v7businessaccount/general/is_send_email' " .
            "declared in Venture7_BusinessAccount system.xml, but none was found."
        );

        $enabledRowFound = false;
        foreach ($toggleRows as $row) {
            if ((string)$row['value'] === '1') {
                $enabledRowFound = true;
                break;
            }
        }

        $this->assertTrue(
            $enabledRowFound,
            "Expected at least one scope for 'v7businessaccount/general/is_send_email' to be set to '1' " .
            "(enabled), so that the Apply for Credit onboarding notification email can be dispatched."
        );

        // Assert the recipient email list config is present and non-empty.
        $stmt->execute(['path' => 'v7businessaccount/general/email']);
        $emailRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $this->assertNotEmpty(
            $emailRows,
            "Expected a core_config_data row for path 'v7businessaccount/general/email' " .
            "declared in Venture7_BusinessAccount system.xml, but none was found."
        );

        $nonEmptyRecipientFound = false;
        foreach ($emailRows as $row) {
            $value = trim((string)$row['value']);
            if ($value !== '') {
                $nonEmptyRecipientFound = true;

                // Sanity-check shape: semicolon-separated list of at least one syntactically valid email.
                $addresses = array_filter(array_map('trim', explode(';', $value)));
                $this->assertNotEmpty(
                    $addresses,
                    "Expected 'v7businessaccount/general/email' to contain at least one semicolon-separated " .
                    "recipient address for the Apply for Credit notification."
                );

                foreach ($addresses as $address) {
                    $this->assertNotFalse(
                        filter_var($address, FILTER_VALIDATE_EMAIL),
                        "Configured recipient '{$address}' in 'v7businessaccount/general/email' is not a valid email address."
                    );
                }

                break;
            }
        }

        $this->assertTrue(
            $nonEmptyRecipientFound,
            "Expected at least one scope for 'v7businessaccount/general/email' to hold a non-empty " .
            "recipient list, so client-side personnel receive the Apply for Credit notification."
        );
    }
}
