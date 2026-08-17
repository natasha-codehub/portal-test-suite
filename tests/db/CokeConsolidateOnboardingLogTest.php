<?php

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;
use PDO;

/**
 * rec_id: REC-0090
 * intent_id: TI-0090
 * decision: no_observation
 * Cited observations: none (matched_observations empty)
 *
 * Grounded in app/code/Venture7/BusinessAccount/etc/db_schema.xml,
 * table venture7_onboarding_log (columns: log_id, customer_id, company_id,
 * location_id, customer_email, nav_id, affiliate_type, lookup_coke_id,
 * lookup_zipcode, steps, signup_source, postfields, sftoken, created_at).
 *
 * This test asserts the DB-persisted, schema-grounded facts that make up
 * the most specific/testable parts of REC-0090's final_expected_behavior:
 * "all 5 onboarding steps are registered in onboarding logs" and, as the
 * closest verifiable proxy available, company/location creation and a
 * consistently linked location across the flow's log rows, plus the
 * "repeatable via vanity URL https://order.esprigas.com/consolidate"
 * requirement via the real signup_source column.
 *
 * NOTE ON SCOPE: BP Admin contact report / email log / customer log /
 * customer activity grids, an explicit company status=new / location
 * status=inactive field, and an explicit "linked as Primary" flag are
 * NOT asserted here because no source (controller, grid, or
 * db_schema.xml) for those was supplied. Per grounding rules we do not
 * fabricate table/column names for them.
 */
final class CokeConsolidateOnboardingLogTest extends TestCase
{
    private ?PDO $pdo = null;
    private string $table;
    private string $customerEmail;

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (empty($_ENV[$var])) {
                $this->markTestSkipped("Required env var {$var} is not set.");
            }
        }

        $host = $_ENV['TEST_DB_HOST'];
        $dbName = $_ENV['TEST_DB_NAME'];
        $user = $_ENV['TEST_DB_USER'];
        $pass = $_ENV['TEST_DB_PASS'];
        $prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        $this->table = $prefix . 'venture7_onboarding_log';
        // constripe28@yopmail.com is the reconciled, observed-pass test fixture
        // named in TI-0090's test_data_hints; allow override via env for CI.
        $this->customerEmail = $_ENV['TEST_PRIMARY_USER_EMAIL'] ?? 'constripe28@yopmail.com';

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
     * Fetch all onboarding_log rows for the reconciled test customer,
     * ordered by steps ascending. Read-only: this test verifies data
     * produced by a precondition onboarding run, so no cleanup is needed.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchOnboardingLogRows(): array
    {
        $sql = "SELECT log_id, customer_id, company_id, location_id, customer_email,
                       affiliate_type, steps, signup_source, created_at
                FROM {$this->table}
                WHERE customer_email = :email
                ORDER BY steps ASC, log_id ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['email' => $this->customerEmail]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testOnboardingLogContainsAllFiveStepsForCokeConsolidateCustomer(): void
    {
        $rows = $this->fetchOnboardingLogRows();

        if (count($rows) === 0) {
            $this->fail(sprintf(
                'No rows found in %s for customer_email = %s. The Coke Consolidate onboarding flow must write a venture7_onboarding_log row per step (log_id, customer_id, company_id, location_id, customer_email, affiliate_type, steps, signup_source, created_at per Venture7\\BusinessAccount\\etc\\db_schema.xml).',
                $this->table,
                $this->customerEmail
            ));
        }

        $distinctSteps = [];
        foreach ($rows as $row) {
            $this->assertSame(
                $this->customerEmail,
                $row['customer_email'],
                'Every onboarding_log row fetched for this customer must carry the matching customer_email.'
            );
            $this->assertNotNull($row['affiliate_type'], 'affiliate_type column must be populated on each onboarding_log row.');
            $this->assertStringContainsStringIgnoringCase(
                'consolidate',
                (string) $row['affiliate_type'],
                'affiliate_type must reflect the Coke Consolidated Affiliate selection made at registration.'
            );
            $distinctSteps[(int) $row['steps']] = true;
        }

        ksort($distinctSteps);
        $this->assertSame(
            [1, 2, 3, 4, 5],
            array_keys($distinctSteps),
            "final_expected_behavior requires 'all 5 onboarding steps are registered in onboarding logs' -- expected steps 1 through 5 to each have at least one {$this->table} row for {$this->customerEmail}."
        );
    }

    public function testFinalStepLogRecordsCompanyAndLocationCreation(): void
    {
        $rows = $this->fetchOnboardingLogRows();
        $finalStepRows = array_values(array_filter($rows, static fn ($row) => (int) $row['steps'] === 5));

        if (count($finalStepRows) === 0) {
            $this->fail("No steps=5 (Submit & Activate) row found in {$this->table} for {$this->customerEmail}; cannot verify company/location linkage on activation.");
        }

        $finalRow = $finalStepRows[0];

        $this->assertNotNull(
            $finalRow['customer_id'],
            'customer_id must be populated on the final (steps=5) onboarding_log row once the contact/customer record is created.'
        );
        $this->assertGreaterThan(0, (int) $finalRow['customer_id'], 'customer_id on the final onboarding_log row must reference a real customer entity id.');

        $this->assertNotNull(
            $finalRow['company_id'],
            'company_id must be populated on the final onboarding_log row, evidencing the company record created during Tab 1 (reconciled behavior: BP manage-parent report shows company status=new).'
        );
        $this->assertGreaterThan(0, (int) $finalRow['company_id'], 'company_id on the final onboarding_log row must reference a real company entity id.');

        $this->assertNotNull(
            $finalRow['location_id'],
            'location_id must be populated on the final onboarding_log row, evidencing the location record created (reconciled behavior: BP location report shows location created).'
        );
        $this->assertGreaterThan(0, (int) $finalRow['location_id'], 'location_id on the final onboarding_log row must reference a real location entity id.');

        $this->assertNotNull($finalRow['created_at'], 'created_at must be populated on the final onboarding_log row.');
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string) $finalRow['created_at'],
            'created_at must be a valid MySQL datetime, not a volatile/malformed value.'
        );
    }

    public function testLocationIdConsistentAcrossOnboardingStepsIndicatingSingleLinkedLocation(): void
    {
        $rows = $this->fetchOnboardingLogRows();
        $nonNullRows = array_filter($rows, static fn ($row) => $row['location_id'] !== null);
        $locationIds = array_values(array_unique(array_map(
            static fn ($row) => (int) $row['location_id'],
            $nonNullRows
        )));

        if (count($locationIds) === 0) {
            $this->fail("No onboarding_log rows with a non-null location_id found for {$this->customerEmail}; cannot verify a single location was consistently linked across the onboarding flow.");
        }

        $this->assertCount(
            1,
            $locationIds,
            "All onboarding_log rows for {$this->customerEmail} that have a location_id set must reference the SAME location_id, evidencing one location record consistently linked to the customer as it moves through onboarding (closest DB-verifiable proxy for the reconciled 'user-location relationship is created and user is linked as primary' requirement, since no db_schema.xml for a dedicated user-location relationship table was supplied)."
        );
    }

    public function testSignupSourceReflectsConsolidateVanityUrlEntryPoint(): void
    {
        $rows = $this->fetchOnboardingLogRows();

        if (count($rows) === 0) {
            $this->fail("No onboarding_log rows found for {$this->customerEmail} to verify signup_source.");
        }

        foreach ($rows as $row) {
            $this->assertNotNull($row['signup_source'], 'signup_source column must be populated on every onboarding_log row.');
            $this->assertNotSame('', trim((string) $row['signup_source']), 'signup_source must not be blank.');
            $this->assertStringContainsStringIgnoringCase(
                'consolidate',
                (string) $row['signup_source'],
                "signup_source must reflect entry via the Coke Consolidate vanity URL path (https://order.esprigas.com/consolidate), so the flow's repeatability via that URL is traceable in {$this->table}."
            );
        }
    }
}
