<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests;

use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\SchemaMigrations;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\FakeClient;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(SchemaMigrations::class)]
final class SchemaMigrationsTest
{
    public function createsTheTablesUnderTheirNames(): void
    {
        $client = FakeClient::answering([]);
        $applied = (new SchemaMigrations($client, new AnalyticsSchema('e', 'c', 'r')))->apply();
        $sql = implode("\n", $client->executed);

        Assert::same($applied, ['0001_create_ab_exposures.sql', '0002_create_ab_conversions.sql', '0003_create_ab_refunds.sql']);

        foreach (['e', 'c', 'r', '_ab_testing_migrations'] as $table) {
            Assert::true(preg_match('/CREATE TABLE IF NOT EXISTS `?' . $table . '\b/', $sql) === 1, $table);
        }

        Assert::same(array_unique($client->inserted), ['_ab_testing_migrations']);
    }

    public function remembersWhatIsAppliedWhereItIsTold(): void
    {
        $client = FakeClient::answering([]);
        (new SchemaMigrations($client, migrationsTable: 'shop_migrations'))->apply();

        Assert::same(array_unique($client->inserted), ['shop_migrations']);
    }

    /**
     * Deleting events must never come with an upgrade.
     */
    public function neverTouchesRetention(): void
    {
        $client = FakeClient::answering([]);
        (new SchemaMigrations($client))->apply();

        Assert::false(str_contains(implode("\n", $client->executed), 'TTL'));
    }
}
