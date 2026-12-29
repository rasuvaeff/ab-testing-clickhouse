<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests\Integration;

use DateTimeImmutable;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\AbTesting\ClickHouse\SchemaMigrations;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\Server;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\DimensionAllowList;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Outbox\OutboxTracker;
use Rasuvaeff\AbTesting\SystemClock;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\Yii3OutboxClickHouse\ClickHouseOutboxExporter;
use Rasuvaeff\Yii3OutboxClickHouse\DefaultClickHouseWriterFactory;
use Rasuvaeff\Yii3OutboxClickHouse\MapClickHouseMessageRouter;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The whole way: the facade, the queue, the exporter, the tables, the report.
 */
#[Test]
#[CoversNothing]
final class DeliveryIntegrationTest
{
    #[DataProvider('schemaProvider')]
    public function theEventsReachTheReport(AnalyticsSchema $schema): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $client = Server::fresh($schema);
        $storage = new InMemoryStorage();
        $abTesting = new AbTesting(
            experiments: new ConfigExperimentProvider([
                'checkout' => ['variants' => ['control' => 0, 'green' => 3], 'fallbackVariant' => 'control'],
            ]),
            tracker: new OutboxTracker(new Outbox($storage, new SystemClock())),
            dimensions: new DimensionAllowList('path'),
        );
        $exporter = new ClickHouseOutboxExporter(
            storage: $storage,
            router: new MapClickHouseMessageRouter($schema->routes()),
            retryPolicy: new RetryPolicy(),
            clock: new SystemClock(),
            writerFactory: new DefaultClickHouseWriterFactory(Server::factory()),
        );
        $value = new ConversionValue(1999, 'EUR');
        $assignment = $abTesting->assign('checkout', 'Пётр/7', new AssignmentContext('web', ['path' => '/корзина "1"']));
        $exposure = $abTesting->expose($assignment);
        Assert::notNull($exposure);
        $conversion = $abTesting->convert($exposure, 'purchase', key: 'order-1', value: $value);
        $signup = $abTesting->convert($exposure->receipt(), 'signup');
        $refund = $abTesting->refund('order-1', 'refund-1', new ConversionValue(500, 'EUR'));
        Assert::same($exporter->exportOrFail()->published, 4);

        Assert::same(
            Server::rows($client, 'SELECT * EXCEPT ingested_at FROM ' . $schema->exposures),
            [[
                'v' => 1,
                'event_id' => $exposure->eventId,
                'occurred_at' => $exposure->occurredAt->format('Y-m-d H:i:s.v'),
                'experiment' => 'checkout',
                'variant' => 'green',
                'subject_id' => 'Пётр/7',
                'decision_reason' => 'assigned',
                'assignment_source' => 'computed',
                'allocation_id' => $assignment->allocationId,
                'variant_weight' => 3,
                'total_weight' => 3,
                'environment' => 'web',
                'dimensions' => '{"path":"/корзина \"1\""}',
            ]],
        );
        Assert::same(
            Server::rows($client, 'SELECT event_id, goal, conversion_key, exposure_event_id, isNull(value_minor) AS free, currency FROM ' . $schema->conversions . ' ORDER BY goal'),
            [
                ['event_id' => $conversion?->eventId, 'goal' => 'purchase', 'conversion_key' => 'order-1', 'exposure_event_id' => $exposure->eventId, 'free' => 0, 'currency' => 'EUR'],
                ['event_id' => $signup?->eventId, 'goal' => 'signup', 'conversion_key' => '', 'exposure_event_id' => $exposure->eventId, 'free' => 1, 'currency' => ''],
            ],
        );
        Assert::same(
            Server::rows($client, 'SELECT event_id, conversion_key, toInt32(value_minor) AS amount, currency FROM ' . $schema->refunds),
            [['event_id' => $refund->eventId, 'conversion_key' => 'order-1', 'amount' => 500, 'currency' => 'EUR']],
        );

        $reader = new ResultsReader($client, $schema);
        $experiment = $abTesting->experiments()->get('checkout');
        $asOf = new DateTimeImmutable('+1 day');

        Assert::same($reader->conversions($experiment, 'signup', Duration::hours(1), $asOf)->variants['green']->converted, 1);
        Assert::same(
            $reader->revenue($experiment, 'purchase', 'EUR', Duration::hours(1), Duration::hours(1), asOf: $asOf)->variants['green']->net,
            1499,
        );
    }

    public static function schemaProvider(): iterable
    {
        yield 'default names' => [new AnalyticsSchema()];
        yield 'other names' => [new AnalyticsSchema('shop_exposures', 'shop_conversions', 'shop_refunds')];
    }

    public function theTablesAreCreatedOnce(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $client = Server::fresh();

        Assert::same((new SchemaMigrations($client))->apply(), []);
    }

    /**
     * The templates are valid for every table, both ways.
     */
    public function theRetentionTemplatesWork(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $client = Server::fresh();
        $schema = new AnalyticsSchema();

        foreach ([$schema->exposures, $schema->conversions, $schema->refunds] as $table) {
            $ddl = static fn(): string => Server::rows($client, "SELECT create_table_query AS ddl FROM system.tables WHERE database = currentDatabase() AND name = '{$table}'")[0]['ddl'];

            foreach (['keep_for' => true, 'keep_forever' => false] as $template => $deletes) {
                $sql = (string) file_get_contents(__DIR__ . '/../../retention/' . $template . '.sql');
                $client->executeQuery(strtr($sql, ['{{table}}' => $table, '{{days}}' => '400']));

                Assert::same(str_contains($ddl(), 'toIntervalDay(400)'), $deletes);
            }
        }
    }
}
