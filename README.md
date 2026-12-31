# rasuvaeff/ab-testing-clickhouse

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/ab-testing-clickhouse/v)](https://packagist.org/packages/rasuvaeff/ab-testing-clickhouse)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/ab-testing-clickhouse/downloads)](https://packagist.org/packages/rasuvaeff/ab-testing-clickhouse)
[![Build](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/ab-testing-clickhouse/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/ab-testing-clickhouse/php)](https://packagist.org/packages/rasuvaeff/ab-testing-clickhouse)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[Русская версия](README.ru.md)

ClickHouse side of [`rasuvaeff/ab-testing`](https://github.com/rasuvaeff/ab-testing):
the tables for exposures, conversions and refunds, the routes for delivery, and the
numbers of a test: participants, conversions and net revenue per variant. The verdict
on them is made by
[`rasuvaeff/ab-testing-stats`](https://github.com/rasuvaeff/ab-testing-stats).

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model.
> Projects with the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get the package's agent skill in `.agents/skills/` on install.

## Requirements

- PHP 8.3 – 8.6, 64-bit
- ClickHouse 24.8 or newer; tested on 24.8 and 25.6
- `rasuvaeff/ab-testing` ^0.2, `rasuvaeff/ab-testing-stats` ^0.2
- `rasuvaeff/clickhouse-toolkit` ^1.14 and a PSR-18 HTTP client, such as `guzzlehttp/guzzle`

## Installation

```bash
composer require rasuvaeff/ab-testing-clickhouse
```

## Usage

### Tables

```php
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\SchemaMigrations;

$schema = new AnalyticsSchema(); // ab_exposures, ab_conversions, ab_refunds
(new SchemaMigrations($client, $schema))->apply();
```

`$client` is a `SimPod\ClickHouseClient\Client\ClickHouseClient`, for example from
`ClickHouseClientFactory` of the toolkit. What has been applied is remembered in the
table `_ab_testing_migrations`, and a second call does nothing. The constructor takes
other names: `new AnalyticsSchema('shop.exposures', 'shop.conversions', 'shop.refunds')`.
Any name of a table will do, `orders` or `refunds` as well: a report does not take it for
a part of its own query.

A second set of tables needs a migrations table of its own:
`new SchemaMigrations($client, $schema, migrationsTable: '_shop_migrations')`. What is
applied is remembered together with the names of the tables, so with one migrations table
for two sets the second `apply()` stops with "was changed after it was applied".

The columns are the fields of the
[contract](https://github.com/rasuvaeff/ab-testing/blob/master/docs/contract-v1.md)
plus `ingested_at`, the time of delivery.

### Delivery

| Way | What to do |
|---|---|
| Queue: `rasuvaeff/ab-testing-outbox` | Give the routes to the exporter of `rasuvaeff/yii3-outbox-clickhouse` |
| Log: `LoggerTracker` of the core | Load the lines with [`vector.toml`](https://github.com/rasuvaeff/ab-testing/blob/master/examples/vector.toml) |

```php
use Rasuvaeff\Yii3OutboxClickHouse\MapClickHouseMessageRouter;

$router = new MapClickHouseMessageRouter([...$schema->routes(), ...$otherRoutes]);
```

An event may be delivered twice. The report counts it once, whether or not the server
has merged the rows. Reported again with another time, as `convert()` called once more
for the same order without `occurredAt` does, it counts at the earliest of its times, in
both reports and in whatever order the rows arrived.

### Conversions

```php
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\Duration\Duration;

$results = (new ResultsReader($client, $schema))->conversions(
    experiment: $abTesting->experiments()->get('checkout'),
    goal: 'purchase',
    attributionWindow: Duration::days(7),
);

$results->variants['green']->participants; // 5120
$results->variants['green']->converted;    // 402
```

| Field of a variant | Meaning |
|---|---|
| `assigned` | Who was drawn into the variant and saw it. For the check of the split |
| `participants` | Those of them whose window has closed |
| `converted` | Participants who reached the goal in their window |

`$results->mixed` is how many subjects saw two variants. They are not counted in any.
A goal is any text: a backslash, a tab or a quote in it is found as it was recorded.

`asOf` gives the report as it was at a moment. When events are delivered with a delay,
pass a moment before it: a window that has just closed may still lack its last
conversions.

### Revenue

```php
$results = (new ResultsReader($client, $schema))->revenue(
    experiment: $abTesting->experiments()->get('checkout'),
    goal: 'purchase',
    currency: 'EUR',
    attributionWindow: Duration::days(7),
    refundWindow: Duration::days(14),
    capPerParticipant: 100_000, // 1000.00 EUR
);

$results->variants['green']->net; // 1849300
$results->isSound();              // true
```

| Field of a variant | Meaning |
|---|---|
| `assigned`, `participants` | As above; here both windows of a participant have closed |
| `converted` | Participants who reached the goal, also when the order was refunded. A row of a table with people and money comes from this one report |
| `gross`, `refunds` | Orders and what was returned of them, minor units |
| `net` | `gross - refunds` of every participant, each cut down to the cap |
| `orders` | Orders that were not refunded in full |
| `capped` | How many participants were cut down |
| `netSquares`, `orderSquares`, `netOrderProducts` | Sums over participants that the verdict needs |

| Field of the report | Meaning |
|---|---|
| `otherCurrencies`, `withoutAmount` | Orders left out: another currency, or no amount |
| `refundsAboveOrders` | Orders with more returned than paid, or returned in another currency |
| `lateRefunds`, `lateRefundAmount` | Refunds after the window. They are not taken off: not every order has had the time for them |
| `preliminary` | The sum was read without a refund window, see below |

`isSound()` is false when one of the first three is not zero. Find the cause before
you look at the winner.

A participant is counted when both windows have closed. `refundWindow: Duration::zero()`
waits for no refunds and takes none off: good for watching a test, not for the decision.
Such results have `preliminary === true`, and their `verdict()` gives no decision: a
variant that sells more and gets more of it back would be called better.

**The cap.** One wholesale order outweighs a thousand usual ones, and without a cap a
comparison of revenue is wrong more often than declared. Choose it before the start,
for example as the amount that 1 customer of 100 exceeds, and do not change it during
the test.

### Who is counted

| Case | Counted |
|---|---|
| Drawn in this allocation and saw the variant | Yes, from the first exposure |
| Variant kept from an earlier allocation, `carried_over` | No: it was drawn with other weights |
| Forced variant | No |
| Fallback variant: targeting, experiment switched off | No: it shows the site as it was before the test |
| Window still open | Only in `assigned` |
| Conversion before the first exposure or after the window | No |
| The same order or refund reported again with another time | Once, at the earliest of the times that were delivered |

Repeat an event with the same time and the same content. With another time a verdict that
was already shown may change: an earlier time takes an order out of the window or brings
one into it, and a later repeat does not correct the amount. Of two different rows with
the same time either may count.

**One allocation, one report.** A change of weights, salt or targeting starts a new
allocation, and the numbers start from zero. For the earlier one pass the earlier
definition of the experiment. Without a store of assignments a visitor may get another
variant after the change, and is then a participant of both reports.

### The verdict

```php
use Rasuvaeff\AbTesting\Stats\TestPlan;

// stored when the test started; the weights are those it started with
$plan = new TestPlan(
    control: 'control',
    weights: ['control' => 1, 'green' => 1],
    plannedParticipants: 20_000,
    decidingMetrics: ['purchase', 'net_revenue'],
);

$conversions->verdict($plan, 'purchase')->comparisons['green']->outcome;
$revenue->verdict($plan, 'net_revenue')->comparisons['green']->outcome;
// BetterThanControl, WorseThanControl, NoDecisionYet or SampleRatioMismatch;
// for a goal where fewer is better, such as an error, name it in lowerIsBetter of the plan
```

`$conversions` and `$revenue` are the two reports above. The plan is made before the start,
stored with the test and does not change; how to size it and how to read the answer is
described in `rasuvaeff/ab-testing-stats`. Its weights are those of the allocation the
reports are read for, without the variants of weight 0: `array_filter($experiment->variants)`
at the start. Do not build the plan from the current definition at every look: a change
of weights starts a new allocation, and that is a new test with a new plan.

Amounts that are not sound give `NoDecisionYet` with the reason `DataProblem`, and so does
a preliminary sum; `$report->problems` says which: `MixedCurrencies`, `MissingAmounts`,
`RefundsAboveOrders` or `PreliminaryAmounts`. The whole way from an event to a verdict:
[examples/verdict.php](examples/verdict.php).

### Retention

Nothing is deleted by default. [retention/](retention) has two templates:
`keep_for.sql` deletes rows older than a number of days, `keep_forever.sql` takes that
back. Apply them yourself, to each table. Keep refunds at least as long as conversions,
and everything longer than your longest test with both windows.

### Size

A report over 10 million exposures of 2 million participants took 1.6 s and 2.5 GiB of
memory of the server, on 22 cores. The memory grows with the number of participants and
of events of the goal: a goal reached many times by everybody costs more than orders do.

Sums are 64-bit integers: up to 9.2e18 minor units per variant. Leave
`aggregate_functions_null_for_empty` of the server off, which is the default: the revenue
report does not work with it.

## Security

- Values go to the server as bound parameters, text escaped the way the server reads
  it. Names of tables are checked in `AnalyticsSchema`.
- `ResultsReader` only reads: give reports a user with `readonly = 1`.
- `SchemaMigrations` creates tables: run it on deploy, not from a page.
- `subject_id` is stored as it is. Use internal ids. To erase one person's events:
  `ALTER TABLE ab_exposures DELETE WHERE subject_id = …`, and the same for
  `ab_conversions`; a refund has no subject.

## Examples

See [examples/](examples/README.md).

## Development

```bash
make install
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

The integration tests need a server and drop the tables they use:

```bash
CLICKHOUSE_HOST=127.0.0.1 CLICKHOUSE_PASSWORD=secret composer test:integration
```

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
