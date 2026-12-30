<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests\Integration;

use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\SchemaMigrations;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\Server;
use Rasuvaeff\ClickHouseToolkit\ClickHouseMigrationException;
use SimPod\ClickHouseClient\Client\ClickHouseClient;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Test;

/**
 * Two sets of tables in one database. What is applied is remembered with the names of the
 * tables in it, so each set needs a migrations table of its own.
 */
#[Test]
#[CoversNothing]
final class SchemaMigrationsIntegrationTest
{
    private const array SHOP = ['shop_exposures', 'shop_conversions', 'shop_refunds', '_shop_migrations'];

    public function aSecondSchemaHasItsOwnMigrationsTable(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $client = Server::fresh();
        $shop = new AnalyticsSchema('shop_exposures', 'shop_conversions', 'shop_refunds');
        $this->drop($client);

        try {
            $migrations = new SchemaMigrations($client, $shop, migrationsTable: '_shop_migrations');

            Assert::same(\count($migrations->apply()), 3);
            Assert::same($migrations->apply(), []);
            Assert::same(
                array_column(Server::rows($client, "SELECT name FROM system.tables WHERE database = currentDatabase() AND name LIKE '%shop_%' ORDER BY name"), 'name'),
                ['_shop_migrations', 'shop_conversions', 'shop_exposures', 'shop_refunds'],
            );
            // the first set is where it was
            Assert::same((new SchemaMigrations($client))->apply(), []);
        } finally {
            $this->drop($client);
        }
    }

    public function oneMigrationsTableForTwoSchemasStopsTheDeploy(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $client = Server::fresh();
        $this->drop($client);
        $refused = false;

        try {
            (new SchemaMigrations($client, new AnalyticsSchema('shop_exposures', 'shop_conversions', 'shop_refunds')))->apply();
        } catch (ClickHouseMigrationException) {
            $refused = true;
        } finally {
            $this->drop($client);
        }

        Assert::true($refused);
    }

    private function drop(ClickHouseClient $client): void
    {
        foreach (self::SHOP as $table) {
            $client->executeQuery('DROP TABLE IF EXISTS ' . $table);
        }
    }
}
