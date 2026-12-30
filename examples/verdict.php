<?php

declare(strict_types=1);

/*
 * From events to a verdict: the tables, three hundred visitors of a finished test,
 * the numbers, and what rasuvaeff/ab-testing-stats says about them.
 *
 * Creates its own tables with the prefix `ab_example_` and drops them at the end.
 *
 *     CLICKHOUSE_HOST=127.0.0.1 CLICKHOUSE_PASSWORD=secret php examples/verdict.php
 */

use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\AbTesting\ClickHouse\SchemaMigrations;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Outbox\OutboxTracker;
use Rasuvaeff\AbTesting\Stats\Report;
use Rasuvaeff\AbTesting\Stats\TestPlan;
use Rasuvaeff\AbTesting\SystemClock;
use Rasuvaeff\ClickHouseToolkit\ClickHouseClientFactory;
use Rasuvaeff\ClickHouseToolkit\ClickHouseConfig;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\Outbox\InMemoryStorage;
use Rasuvaeff\Outbox\Outbox;
use Rasuvaeff\Outbox\RetryPolicy;
use Rasuvaeff\Yii3OutboxClickHouse\ClickHouseOutboxExporter;
use Rasuvaeff\Yii3OutboxClickHouse\DefaultClickHouseWriterFactory;
use Rasuvaeff\Yii3OutboxClickHouse\MapClickHouseMessageRouter;

require __DIR__ . '/../vendor/autoload.php';

if ((string) getenv('CLICKHOUSE_HOST') === '') {
    echo "Set CLICKHOUSE_HOST to run this example.\n";
    exit(0);
}

$clients = new ClickHouseClientFactory(new ClickHouseConfig(
    host: (string) getenv('CLICKHOUSE_HOST'),
    port: (int) (getenv('CLICKHOUSE_PORT') ?: 8123),
    database: getenv('CLICKHOUSE_DB') ?: 'default',
    username: getenv('CLICKHOUSE_USER') ?: 'default',
    password: (string) getenv('CLICKHOUSE_PASSWORD'),
));
$client = $clients->create();
$schema = new AnalyticsSchema('ab_example_exposures', 'ab_example_conversions', 'ab_example_refunds');
$tables = [$schema->exposures, $schema->conversions, $schema->refunds, '_ab_example_migrations'];
$drop = static function () use ($client, $tables): void {
    foreach ($tables as $table) {
        $client->executeQuery('DROP TABLE IF EXISTS ' . $table);
    }
};

$drop();
(new SchemaMigrations($client, $schema, migrationsTable: '_ab_example_migrations'))->apply();

// 1. Before the start: the plan, stored with the test. Its weights are the ones the test
// starts with; at a later look it comes from the storage, not from the current definition.
$weights = ['control' => 50, 'green' => 50];
$plan = new TestPlan(
    control: 'control',
    weights: $weights,
    plannedParticipants: 300,
    decidingMetrics: ['purchase', 'net_revenue'],
);

// 2. The site: events go to a queue, the worker sends them to ClickHouse.
$storage = new InMemoryStorage();
$abTesting = new AbTesting(
    experiments: new ConfigExperimentProvider([
        'checkout' => ['variants' => $weights, 'fallbackVariant' => 'control'],
    ]),
    tracker: new OutboxTracker(new Outbox($storage, new SystemClock())),
);

for ($visitor = 0; $visitor < 300; ++$visitor) {
    $assignment = $abTesting->assign('checkout', 'visitor-' . $visitor);
    $exposure = $abTesting->expose($assignment);

    // every tenth visitor of the control buys, and every second one of the green variant
    if ($exposure === null || $visitor % ($assignment->variant === 'green' ? 2 : 10) !== 0) {
        continue;
    }

    $abTesting->convert($exposure, 'purchase', key: 'order-' . $visitor, value: new ConversionValue(2000 + 10 * $visitor, 'EUR'));

    if ($visitor % 30 === 0) {
        $abTesting->refund('order-' . $visitor, 'refund-' . $visitor, new ConversionValue(1000, 'EUR'));
    }
}

$exporter = new ClickHouseOutboxExporter(
    storage: $storage,
    router: new MapClickHouseMessageRouter($schema->routes()),
    retryPolicy: new RetryPolicy(),
    clock: new SystemClock(),
    writerFactory: new DefaultClickHouseWriterFactory($clients),
);
printf("%d events delivered\n", $exporter->exportOrFail()->published);

// 3. The numbers, as they will be when all the windows have closed.
$experiment = $abTesting->experiments()->get('checkout');
$reader = new ResultsReader($client, $schema);
$week = Duration::days(7);
$asOf = new DateTimeImmutable('+30 days');
$conversions = $reader->conversions($experiment, 'purchase', $week, $asOf);
$revenue = $reader->revenue(
    experiment: $experiment,
    goal: 'purchase',
    currency: 'EUR',
    attributionWindow: $week,
    refundWindow: Duration::days(14),
    capPerParticipant: 50_000,
    asOf: $asOf,
);

// 4. The verdict.
$byConversion = $conversions->verdict($plan, 'purchase');
$byRevenue = $revenue->verdict($plan, 'net_revenue');

foreach ($conversions->variants as $variant => $row) {
    printf(
        "%-8s %d participants, %d bought, net %.2f EUR\n",
        $variant,
        $row->participants,
        $row->converted,
        $revenue->variants[$variant]->net / 100,
    );
}

$say = static function (string $metric, Report $report): void {
    $green = $report->comparisons['green'];
    $why = [$green->reason?->value, ...array_column($report->problems, 'value')];
    printf("%s: green is %s%s\n", $metric, $green->outcome->value, $green->reason === null ? '' : ' (' . implode(', ', $why) . ')');
};
$say('Conversion', $byConversion);
$say('Net revenue', $byRevenue);

// 5. A sum for watching: without a refund window nothing is taken off, and nothing is decided.
$preliminary = $reader->revenue($experiment, 'purchase', 'EUR', $week, Duration::zero(), 50_000, $asOf);
printf("Before refunds: green has net %.2f EUR\n", $preliminary->variants['green']->net / 100);
$say('Net revenue before refunds', $preliminary->verdict($plan, 'net_revenue'));

$drop();
