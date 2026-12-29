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
use Rasuvaeff\AbTesting\ClickHouse\VariantConversions;
use Rasuvaeff\AbTesting\ClickHouse\VariantRevenue;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Outbox\OutboxTracker;
use Rasuvaeff\AbTesting\Stats\ConversionData;
use Rasuvaeff\AbTesting\Stats\DataProblem;
use Rasuvaeff\AbTesting\Stats\Report;
use Rasuvaeff\AbTesting\Stats\RevenueData;
use Rasuvaeff\AbTesting\Stats\TestAnalysis;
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

// 1. The site: events go to a queue, the worker sends them to ClickHouse.
$storage = new InMemoryStorage();
$abTesting = new AbTesting(
    experiments: new ConfigExperimentProvider([
        'checkout' => ['variants' => ['control' => 50, 'green' => 50], 'fallbackVariant' => 'control'],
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

// 2. The numbers, as they will be when all the windows have closed.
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

// 3. The verdict. The plan is made before the start and stored with the test.
$plan = new TestPlan(
    control: 'control',
    weights: $experiment->variants,
    plannedParticipants: 300,
    decidingMetrics: ['purchase', 'net_revenue'],
);
$byConversion = (new TestAnalysis(
    plan: $plan,
    assigned: array_map(static fn(VariantConversions $row): int => $row->assigned, $conversions->variants),
))->conversion('purchase', array_values(array_map(
    static fn(VariantConversions $row): ConversionData => new ConversionData(
        variant: $row->variant,
        participants: $row->participants,
        converted: $row->converted,
    ),
    $conversions->variants,
)));
$byRevenue = (new TestAnalysis(
    plan: $plan,
    assigned: array_map(static fn(VariantRevenue $row): int => $row->assigned, $revenue->variants),
))->revenue('net_revenue', array_values(array_map(
    static fn(VariantRevenue $row): RevenueData => new RevenueData(
        variant: $row->variant,
        participants: $row->participants,
        gross: $row->gross,
        refunds: $row->refunds,
        net: $row->net,
        netSquares: $row->netSquares,
        orders: $row->orders,
        orderSquares: $row->orderSquares,
        netOrderProducts: $row->netOrderProducts,
    ),
    $revenue->variants,
)), array_values(array_filter([
    $revenue->otherCurrencies > 0 ? DataProblem::MixedCurrencies : null,
    $revenue->withoutAmount > 0 ? DataProblem::MissingAmounts : null,
    $revenue->refundsAboveOrders > 0 ? DataProblem::RefundsAboveOrders : null,
])));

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
    printf("%s: green is %s\n", $metric, $report->comparisons['green']->outcome->value);
};
$say('Conversion', $byConversion);
$say('Net revenue', $byRevenue);

$drop();
