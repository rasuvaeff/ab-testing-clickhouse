<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests\Support;

use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\SchemaMigrations;
use Rasuvaeff\ClickHouseToolkit\ClickHouseClientFactory;
use Rasuvaeff\ClickHouseToolkit\ClickHouseConfig;
use SimPod\ClickHouseClient\Client\ClickHouseClient;
use SimPod\ClickHouseClient\Format\JsonEachRow;

/**
 * The live server of the integration tests: `CLICKHOUSE_HOST` and the rest of the
 * usual variables. Its tables are dropped, so never point it at a database in use.
 */
final class Server
{
    public static function isConfigured(): bool
    {
        return (string) getenv('CLICKHOUSE_HOST') !== '';
    }

    public static function factory(): ClickHouseClientFactory
    {
        return new ClickHouseClientFactory(new ClickHouseConfig(
            host: (string) getenv('CLICKHOUSE_HOST'),
            port: (int) (getenv('CLICKHOUSE_PORT') ?: 8123),
            database: getenv('CLICKHOUSE_DB') ?: 'default',
            username: getenv('CLICKHOUSE_USER') ?: 'default',
            password: (string) getenv('CLICKHOUSE_PASSWORD'),
        ));
    }

    public static function fresh(AnalyticsSchema $schema = new AnalyticsSchema()): ClickHouseClient
    {
        $client = self::factory()->create();

        foreach ([$schema->exposures, $schema->conversions, $schema->refunds, '_ab_testing_migrations'] as $table) {
            $client->executeQuery('DROP TABLE IF EXISTS ' . $table);
        }

        (new SchemaMigrations($client, $schema))->apply();

        // a duplicate must be handled by the query, not by a merge that happened in time
        foreach ([$schema->exposures, $schema->conversions, $schema->refunds] as $table) {
            $client->executeQuery('SYSTEM STOP MERGES ' . $table);
        }

        return $client;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function rows(ClickHouseClient $client, string $sql): array
    {
        return $client->select($sql, new JsonEachRow())->data;
    }
}
