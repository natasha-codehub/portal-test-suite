<?php

namespace Sentinel\Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * rec_id: REC-0227
 * intent_id: TI-0227
 * decision: no_observation
 * cited OBS ids: (none)
 *
 * TI-0227 requires that all portal log modules (NAV Order Entry Log,
 * Invoice Import Log, Customer Activity Log, Inbound/Outbound Logs,
 * NAV Delivery Date Log, Customer Log & Insights, SMS Log) render
 * timestamps in Eastern Standard Time. Since no production observation
 * matched this intent and no controller/log source was resolvable,
 * this test asserts the single upstream mechanism that determines
 * timestamp rendering across the whole portal: the Magento
 * general/locale/timezone store configuration value must be set to
 * America/New_York (EST/EDT) at default scope in core_config_data,
 * and must not be left at a non-EST value (UTC/CST/etc).
 */
class PortalTimezoneEstConfigTest extends TestCase
{
    private const CONFIG_PATH = 'general/locale/timezone';
    private const EXPECTED_TIMEZONE = 'America/New_York';

    private ?\PDO $pdo = null;
    private string $tablePrefix = '';

    protected function setUp(): void
    {
        $host = $_ENV['TEST_DB_HOST'] ?? null;
        $dbName = $_ENV['TEST_DB_NAME'] ?? null;
        $user = $_ENV['TEST_DB_USER'] ?? null;
        $pass = $_ENV['TEST_DB_PASS'] ?? null;

        if (!$host || !$dbName || !$user || $pass === null) {
            $this->markTestSkipped('Required TEST_DB_* environment variables are not set.');
        }

        $this->tablePrefix = $_ENV['TEST_DB_PREFIX'] ?? '';

        try {
            $this->pdo = new \PDO(
                "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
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

    public function testDefaultScopeTimezoneConfiguredAsEasternStandardTime(): void
    {
        $table = $this->tablePrefix . 'core_config_data';

        $stmt = $this->pdo->prepare(
            "SELECT config_id, scope, scope_id, path, value " .
            "FROM {$table} " .
            "WHERE path = :path AND scope = 'default' AND scope_id = 0"
        );
        $stmt->bindValue(':path', self::CONFIG_PATH);
        $stmt->execute();
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        $this->assertNotFalse(
            $row,
            sprintf(
                "Expected a default-scope core_config_data row for path '%s' but none was found. " .
                "Without this row, Magento falls back to the server/system default timezone, " .
                "causing portal logs to render in the wrong timezone instead of EST.",
                self::CONFIG_PATH
            )
        );

        $this->assertSame(
            self::EXPECTED_TIMEZONE,
            $row['value'],
            sprintf(
                "Expected default-scope config path '%s' to equal '%s' so all portal timestamps " .
                "(NAV Order Entry Log, Invoice Import Log, Customer Activity Log, Inbound/Outbound Logs, " .
                "NAV Delivery Date Log, Customer Log & Insights, SMS Log) render in EST, but found '%s'.",
                self::CONFIG_PATH,
                self::EXPECTED_TIMEZONE,
                (string) $row['value']
            )
        );
    }

    public function testNoConflictingNonEasternTimezoneOverrideAtDefaultScope(): void
    {
        $table = $this->tablePrefix . 'core_config_data';

        $disallowedTimezones = ['UTC', 'America/Chicago', 'America/Los_Angeles', 'America/Denver'];
        $placeholders = implode(',', array_fill(0, count($disallowedTimezones), '?'));

        $stmt = $this->pdo->prepare(
            "SELECT scope, scope_id, path, value " .
            "FROM {$table} " .
            "WHERE path = ? AND value IN ({$placeholders})"
        );
        $stmt->execute(array_merge([self::CONFIG_PATH], $disallowedTimezones));
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        $this->assertCount(
            0,
            $rows,
            sprintf(
                "Found %d config_data row(s) for path '%s' set to a non-EST timezone value. " .
                "These overrides would cause some portal scopes/logs to display timestamps in the wrong timezone: %s",
                count($rows),
                self::CONFIG_PATH,
                json_encode($rows)
            )
        );
    }
}
