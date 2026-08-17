<?php
/**
 * rec_id: REC-0149
 * intent_id: TI-0149
 * decision: no_observation
 * Cited observations: none (matched_observations = [])
 *
 * Grounds the reconciled behavior of REC-0149 (product listing catalog/pricing
 * precedence driven by BP location Price Profile mapping and price visibility)
 * directly against real, portal-provided schema:
 *   - Venture7_ProductPriceProfileMapping: venture7_product_priceprofile_mapping
 *     (entity_id, product_id, group_id) -- determines scenario 2 (PP with mapped
 *     products -> PP pricing shown) vs scenario 3 (PP with no mapped products ->
 *     'Not Logged In' view, no pricing).
 *   - Venture7_HidePrice: espri_location.is_price_show (boolean) -- determines
 *     whether pricing is shown at all (scenarios 2/4/5 = 1) or hidden as the
 *     'Not Logged In' view (scenarios 1/3 = 0).
 *
 * NOTE: No C# catalog table/column was resolvable from the provided portal
 * source for this intent. Per grounding rules, the C#-catalog-precedence half
 * of scenarios 4 and 5 (final_expected_behavior points 4 and 5) is therefore
 * NOT asserted here rather than fabricated against an invented schema. This
 * test strictly covers the two dimensions that ARE evidenced in the provided
 * db_schema.xml files.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class LocationPriceProfileMappingPrecedenceTest extends TestCase
{
    private ?\PDO $pdo = null;
    private string $prefix = '';
    private string $dbName = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $name = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$name || !$user || $pass === null) {
            $this->markTestSkipped('TEST_DB_HOST/TEST_DB_NAME/TEST_DB_USER/TEST_DB_PASS env vars are required.');
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';
        $this->dbName = $name;

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$name};charset=utf8mb4",
                $user,
                $pass,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    private function table(string $name): string
    {
        return $this->prefix . $name;
    }

    /**
     * Schema assertion: venture7_product_priceprofile_mapping must exist with
     * the exact columns declared in Venture7_ProductPriceProfileMapping's
     * db_schema.xml (entity_id, product_id, group_id).
     */
    public function testProductPriceProfileMappingTableSchemaExists(): void
    {
        $table = $this->table('venture7_product_priceprofile_mapping');

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME FROM information_schema.columns
             WHERE table_schema = :schema AND table_name = :table'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $table]);
        $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertNotEmpty(
            $columns,
            "Expected table '{$table}' (Venture7_ProductPriceProfileMapping) to exist in schema '{$this->dbName}'."
        );
        $this->assertContains('entity_id', $columns, "Column 'entity_id' missing from {$table}.");
        $this->assertContains('product_id', $columns, "Column 'product_id' missing from {$table}.");
        $this->assertContains('group_id', $columns, "Column 'group_id' missing from {$table}.");
    }

    /**
     * Schema assertion: espri_location.is_price_show must exist as declared
     * in Venture7_HidePrice's db_schema.xml (boolean, not nullable).
     */
    public function testEspriLocationIsPriceShowColumnSchemaExists(): void
    {
        $table = $this->table('espri_location');

        $stmt = $this->pdo->prepare(
            'SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.columns
             WHERE table_schema = :schema AND table_name = :table AND COLUMN_NAME = :column'
        );
        $stmt->execute([':schema' => $this->dbName, ':table' => $table, ':column' => 'is_price_show']);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected column 'is_price_show' on table '{$table}' (Venture7_HidePrice) to exist in schema '{$this->dbName}'."
        );
        $this->assertSame('NO', $row['IS_NULLABLE'], "'is_price_show' is declared nullable=false in db_schema.xml but is nullable in the live schema.");
    }

    /**
     * Data assertion (reconciled behavior scenario 2 vs 3 precondition):
     * at least one price-profile group_id must have one or more mapped
     * products persisted in venture7_product_priceprofile_mapping. Without
     * such a row, a location assigned to that group_id can only ever render
     * the 'Not Logged In' / no-pricing view (scenario 3), never PP pricing
     * (scenario 2) -- so real data supporting the PP-with-mapped-products
     * branch must exist for that branch to be exercisable at all.
     */
    public function testAtLeastOnePriceProfileGroupHasMappedProducts(): void
    {
        $table = $this->table('venture7_product_priceprofile_mapping');

        $stmt = $this->pdo->prepare(
            "SELECT group_id, COUNT(product_id) AS mapped_count
             FROM {$table}
             GROUP BY group_id
             HAVING mapped_count > 0
             LIMIT 1"
        );
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            "Expected at least one group_id in {$table} with one or more mapped product_id rows ".
            "(reconciled scenario 2: 'Location has a Price Profile with mapped products'). ".
            "Found none, so the PP-with-mapped-products branch has no supporting data."
        );
        $this->assertGreaterThan(
            0,
            (int) $row['mapped_count'],
            "Matched group_id '{$row['group_id']}' unexpectedly has zero mapped products."
        );
    }

    /**
     * Data assertion (reconciled behavior scenarios 1/3 precondition):
     * at least one espri_location row must have is_price_show = 0, which is
     * the persisted state that forces the 'Not Logged In' / no-pricing view
     * regardless of catalog contents.
     */
    public function testAtLeastOneLocationHasPriceHidden(): void
    {
        $table = $this->table('espri_location');

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE is_price_show = 0");
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();

        $this->assertGreaterThan(
            0,
            $count,
            "Expected at least one row in {$table} with is_price_show = 0 ".
            "(reconciled scenarios 1/3: 'Not Logged In' catalog view with no pricing). Found none."
        );
    }

    /**
     * Data assertion (reconciled behavior scenarios 2/4/5 precondition):
     * at least one espri_location row must have is_price_show = 1, which is
     * the persisted state required before ANY pricing (PP-based or
     * list-price) can be rendered at all.
     */
    public function testAtLeastOneLocationHasPriceShown(): void
    {
        $table = $this->table('espri_location');

        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE is_price_show = 1");
        $stmt->execute();
        $count = (int) $stmt->fetchColumn();

        $this->assertGreaterThan(
            0,
            $count,
            "Expected at least one row in {$table} with is_price_show = 1 ".
            "(reconciled scenarios 2/4/5: catalog + pricing displayed). Found none."
        );
    }
}
