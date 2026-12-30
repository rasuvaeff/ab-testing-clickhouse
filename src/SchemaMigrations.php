<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

use Psr\Log\LoggerInterface;
use Rasuvaeff\ClickHouseToolkit\ClickHouseMigrationRunner;
use SimPod\ClickHouseClient\Client\ClickHouseClient;

/**
 * Creates the tables. What is applied is remembered in a table of its own, so
 * the migrations of the application are not touched. It is remembered with the
 * names of the tables in it: a second {@see AnalyticsSchema} needs a migrations
 * table of its own, or its `apply()` stops as if a file had been changed.
 *
 * Call it from one deploy step. Templates in `retention/` are never applied here:
 * deleting events is your decision.
 *
 * @api
 */
final readonly class SchemaMigrations
{
    /**
     * @param non-empty-string $migrationsTable
     */
    public function __construct(
        private ClickHouseClient $client,
        private AnalyticsSchema $schema = new AnalyticsSchema(),
        private string $migrationsTable = '_ab_testing_migrations',
        private ?LoggerInterface $logger = null,
    ) {}

    /**
     * @return list<string> names of the migrations applied by this call
     */
    public function apply(): array
    {
        return (new ClickHouseMigrationRunner(
            client: $this->client,
            migrationsPath: __DIR__ . '/../migrations',
            logger: $this->logger,
            placeholders: [
                'exposures' => $this->schema->exposures,
                'conversions' => $this->schema->conversions,
                'refunds' => $this->schema->refunds,
            ],
            migrationsTable: $this->migrationsTable,
        ))->run();
    }
}
