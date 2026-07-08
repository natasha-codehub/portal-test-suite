<?php
/**
 * @rec_id REC-0131
 * @intent_id TI-0131
 * @decision no_observation
 * @cited_observations none
 *
 * Reconciled behavior: Only one Primary user is permitted per Location and per
 * Parent account. When a second Primary is assigned, the previous Primary must
 * be demoted to Sub-user on the Portal, keeping Portal state in sync with
 * Salesforce without manual intervention. This test asserts that invariant
 * directly against the persisted Portal database state.
 */

namespace Sentinel\Tests\Db;

use PHPUnit\Framework\TestCase;

class UserRoleSalesforceSyncPrimaryUniquenessTest extends TestCase
{
    /** @var \PDO|null */
    private $pdo = null;

    /** @var string */
    private $prefix = '';

    protected function setUp(): void
    {
        foreach (['TEST_DB_HOST', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASS'] as $var) {
            if (!isset($_ENV[$var]) || $_ENV[$var] === '') {
                $this->markTestSkipped("Missing required env var: {$var}");
                return;
            }
        }

        $this->prefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new \PDO(
                sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $_ENV['TEST_DB_HOST'], $_ENV['TEST_DB_NAME']),
                $_ENV['TEST_DB_USER'],
                $_ENV['TEST_DB_PASS']
            );
            $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        } catch (\PDOException $e) {
            $this->markTestSkipped('Could not connect to test database: ' . $e->getMessage());
        }
    }

    protected function tearDown(): void
    {
        $this->pdo = null;
    }

    private function findAttributeId(string $entityTypeCode, string $attributeCode): ?int
    {
        $sql = "SELECT ea.attribute_id
                FROM {$this->prefix}eav_attribute ea
                INNER JOIN {$this->prefix}eav_entity_type et ON et.entity_type_id = ea.entity_type_id
                WHERE et.entity_type_code = :entity_type_code AND ea.attribute_code = :attribute_code
                LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':entity_type_code' => $entityTypeCode,
            ':attribute_code' => $attributeCode,
        ]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row ? (int) $row['attribute_id'] : null;
    }

    public function testOnlyOnePrimaryUserPerLocation(): void
    {
        $primaryAttrId = $this->findAttributeId('customer', 'is_primary_user');
        $locationAttrId = $this->findAttributeId('customer', 'location_id');

        if ($primaryAttrId === null || $locationAttrId === null) {
            $this->markTestSkipped('customer EAV attributes is_primary_user / location_id are not configured on this Portal instance.');
            return;
        }

        $sql = "SELECT loc.value AS location_id, COUNT(*) AS primary_count
                FROM {$this->prefix}customer_entity_int primary_attr
                INNER JOIN {$this->prefix}customer_entity_varchar loc
                    ON loc.entity_id = primary_attr.entity_id
                    AND loc.attribute_id = :location_attr_id
                WHERE primary_attr.attribute_id = :primary_attr_id
                    AND primary_attr.value = 1
                GROUP BY loc.value
                HAVING COUNT(*) > 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':location_attr_id' => $locationAttrId,
            ':primary_attr_id' => $primaryAttrId,
        ]);
        $violations = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame(
            [],
            $violations,
            'Expected at most one Primary user per Location in the Portal database; a Location with more than one Primary means the previous Primary was not demoted to Sub-user after Salesforce sync.'
        );
    }

    public function testOnlyOnePrimaryUserPerParentAccount(): void
    {
        $primaryAttrId = $this->findAttributeId('customer', 'is_primary_user');
        $parentAttrId = $this->findAttributeId('customer', 'parent_account_id');

        if ($primaryAttrId === null || $parentAttrId === null) {
            $this->markTestSkipped('customer EAV attributes is_primary_user / parent_account_id are not configured on this Portal instance.');
            return;
        }

        $sql = "SELECT parent.value AS parent_account_id, COUNT(*) AS primary_count
                FROM {$this->prefix}customer_entity_int primary_attr
                INNER JOIN {$this->prefix}customer_entity_varchar parent
                    ON parent.entity_id = primary_attr.entity_id
                    AND parent.attribute_id = :parent_attr_id
                WHERE primary_attr.attribute_id = :primary_attr_id
                    AND primary_attr.value = 1
                GROUP BY parent.value
                HAVING COUNT(*) > 1";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':parent_attr_id' => $parentAttrId,
            ':primary_attr_id' => $primaryAttrId,
        ]);
        $violations = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertSame(
            [],
            $violations,
            'Expected at most one Primary user per Parent account in the Portal database; a Parent account with more than one Primary means the previous Primary was not demoted to Sub-user after Salesforce sync.'
        );
    }
}
