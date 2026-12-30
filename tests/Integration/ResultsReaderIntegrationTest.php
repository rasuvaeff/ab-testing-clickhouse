<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests\Integration;

use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\ConversionResults;
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\AbTesting\ClickHouse\RevenueResults;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\FakeClient;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\History;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\Server;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\Duration\Duration;
use SimPod\ClickHouseClient\Client\ClickHouseClient;
use SimPod\ClickHouseClient\Format\Format;
use SimPod\ClickHouseClient\Output\Output;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * Every rule of the report on a live server. The windows are 7 days for the
 * attribution and 14 for refunds; the report is of day 30 unless said otherwise.
 */
#[Test]
#[CoversNothing]
final class ResultsReaderIntegrationTest
{
    private ClickHouseClient $client;

    private Experiment $experiment;

    private History $history;

    private AnalyticsSchema $schema;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->experiment = new Experiment('checkout', ['control' => 1, 'green' => 1], 'control');
        $this->schema = new AnalyticsSchema();

        if (Server::isConfigured()) {
            $this->client = Server::fresh();
            $this->history = new History($this->client, $this->experiment);
        }
    }

    public function countsParticipantsAndThoseWhoConverted(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('a', 'control')->bought('a')
            ->saw('b', 'control')
            ->saw('c', 'green')->bought('c')->bought('c', '+2 hours')
            ->saw('d', 'green')->saw('d', 'green', '+1 day')->bought('d', '+1 day 1 hour')
            ->bought('stranger');

        $this->assertConversions(['control' => [2, 2, 1], 'green' => [2, 2, 2]]);
    }

    public function aConversionCountsFromTheExposureUntilTheEndOfTheWindow(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('before', 'green', '+1 hour')->bought('before', '+59 minutes')
            ->saw('at once', 'green', '+1 hour')->bought('at once', '+1 hour')
            ->saw('last moment', 'green')->bought('last moment', '+7 days -1 msec')
            ->saw('too late', 'green')->bought('too late', '+7 days')
            // from the first exposure, not from the last one
            ->saw('came again', 'green')->saw('came again', 'green', '+6 days')->bought('came again', '+8 days');

        $this->assertConversions(['control' => [0, 0, 0], 'green' => [5, 5, 2]]);
    }

    public function anOpenWindowIsOnlyAssigned(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('closed', 'green', '+23 days')->bought('closed', '+24 days')
            ->saw('open', 'green', '+23 days 1 second')->bought('open', '+24 days')
            // after the moment of the report
            ->saw('not yet', 'green', '+30 days');

        $this->assertConversions(['control' => [0, 0, 0], 'green' => [2, 1, 1]]);
    }

    public function onlySubjectsDrawnInThisAllocationTakePart(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('drawn', 'green')
            ->saw('drawn earlier, seen now', 'green', source: 'store')
            ->saw('carried over', 'green', source: 'carried_over')
            ->saw('carried over', 'green', '+1 day')
            ->saw('forced', 'green', reason: 'forced')
            ->saw('other weights', 'green', allocation: 'another')
            // the site as it was before the test
            ->saw('was out, then in', 'control', reason: 'fallback_targeting_mismatch')
            ->saw('was out, then in', 'green', '+1 day')
            ->saw('in, then out', 'green')
            ->saw('in, then out', 'control', '+1 day', reason: 'fallback_targeting_mismatch')
            ->saw('always out', 'control', reason: 'fallback_disabled');

        $results = $this->assertConversions(['control' => [0, 0, 0], 'green' => [4, 4, 0]]);
        Assert::same($results->mixed, 0);
    }

    public function whoSawTwoVariantsIsTakenOut(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('a', 'green')->bought('a', order: 'order-1', amount: 1000)
            ->saw('b', 'green')->saw('b', 'control', '+1 day')->bought('b', order: 'order-2', amount: 1000)
            ->saw('tester', 'control')->saw('tester', 'green', '+1 day', reason: 'forced');

        Assert::same($this->assertConversions(['control' => [0, 0, 0], 'green' => [1, 1, 1]])->mixed, 2);
        $revenue = $this->revenue();
        Assert::same([$revenue->mixed, $revenue->variants['green']->gross], [2, 1000]);
        Assert::same([$revenue->variants['green']->assigned, $revenue->variants['control']->assigned], [1, 0]);
    }

    public function anotherGoalAndAnotherExperimentAreNotMixedIn(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('a', 'green')
            ->bought('a', goal: 'signup')
            ->bought('a', order: 'order-1', amount: 1000, experiment: 'pricing')
            // the goal is reached, but too late
            ->bought('a', '+8 days', order: 'order-2', amount: 1000);

        $this->assertConversions(['control' => [0, 0, 0], 'green' => [1, 1, 0]]);
        Assert::same($this->revenue()->variants['green']->gross, 0);
    }

    /**
     * T8. Merges are stopped, and one event has its rows in two partitions, which
     * the table never merges.
     */
    public function anEventDeliveredTwiceCountsOnce(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        foreach ([1, 2] as $_) {
            $this->history
                ->saw('a', 'green', '+29 days', eventId: 'exposure')
                ->bought('a', '+29 days 1 hour', order: 'order-1', amount: 1000)
                ->returned('order-1', 300, '+30 days');
        }

        $this->history
            ->bought('a', '+31 days 1 hour', order: 'order-1', amount: 1000)
            ->returned('order-1', 300, '+31 days 2 hours');

        Assert::same(
            Server::rows($this->client, 'SELECT toUInt8(count()) AS n, toUInt8(uniqExact(_partition_id)) AS p FROM ab_conversions'),
            [['n' => 3, 'p' => 2]],
        );

        $green = $this->revenue('+60 days')->variants['green'];

        Assert::same([$green->participants, $green->gross, $green->refunds, $green->net, $green->orders], [1, 1000, 300, 700, 1]);
        Assert::same($this->conversions('+60 days')->variants['green']->converted, 1);
    }

    /**
     * The same event with another time: `convert()` called again for an order takes the time of the
     * call. The earliest time is the event, in both reports, in whatever order the rows came and
     * whether or not the server has merged them.
     */
    public function anEventReportedAgainCountsAtItsFirstTime(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            // in the window first, after it again: the later row is delivered first
            ->saw('kept', 'green')
            ->bought('kept', '+8 days', order: 'order-1', amount: 5000)
            ->bought('kept', '+6 days', order: 'order-1', amount: 1000)
            // before the exposure first, in the window again
            ->saw('too early', 'green', '+1 day')
            ->bought('too early', '+12 hours', order: 'order-2', amount: 300)
            ->bought('too early', '+2 days', order: 'order-2', amount: 300)
            // a refund in its window first, after it again
            ->saw('returned', 'green')
            ->bought('returned', order: 'order-3', amount: 700)
            ->returned('order-3', 200, '+20 days')
            ->returned('order-3', 200, '+2 days');

        $read = fn(): array => [
            $this->conversions('+60 days')->variants['green']->converted,
            $this->revenue('+60 days')->variants['green']->gross,
            $this->revenue('+60 days')->variants['green']->refunds,
            $this->revenue('+60 days')->lateRefunds,
        ];

        Assert::same($read(), [2, 1700, 200, 0]);

        foreach ([$this->schema->conversions, $this->schema->refunds] as $table) {
            $this->client->executeQuery('SYSTEM START MERGES ' . $table);
            $this->client->executeQuery('OPTIMIZE TABLE ' . $table . ' FINAL');
        }

        // every row has another time, and the server keeps them all
        Assert::same(
            Server::rows($this->client, 'SELECT toUInt8(count()) AS n, toUInt8(uniqExact(_partition_id)) AS p FROM ab_conversions'),
            [['n' => 5, 'p' => 1]],
        );
        Assert::same($read(), [2, 1700, 200, 0]);
    }

    /**
     * A goal is any text. The server reads a text parameter as escaped: a backslash would start
     * an escape sequence, a tab or a line feed would end the value.
     */
    public function aGoalMayHaveAnyCharacters(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $goals = [
            'paid\\trial',
            'C:\\new\\table',
            "tab\there",
            "two\nlines",
            "carriage\rreturn",
            "it's \"quoted\" `twice`",
            'ends with a backslash\\',
            '\\N',
            'покупка 🛒',
            implode('', array_map(chr(...), range(0, 255))),
        ];
        $this->history->saw('a', 'green');

        foreach ($goals as $number => $goal) {
            $this->history->bought('a', order: 'order-' . $number, amount: 100 + $number, goal: $goal);
        }

        foreach ($goals as $number => $goal) {
            Assert::same($this->conversions(goal: $goal)->variants['green']->converted, 1, bin2hex($goal));
            Assert::same($this->revenue(goal: $goal)->variants['green']->gross, 100 + $number, bin2hex($goal));
        }

        // and nothing else matches: one goal written out as an escape sequence of another
        Assert::same($this->conversions(goal: 'tab\there')->variants['green']->converted, 0);
    }

    /**
     * The query names its parts so that no table can have their names.
     */
    public function tablesMayBeNamedLikeThePartsOfTheQuery(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        foreach ([['entrants', 'conversions', 'refunds'], ['active', 'orders', 'buyers'], ['reached', 'converted', 'settled'], ['e', 'c', 'r'], ['b', 'o', 'c']] as $names) {
            $this->schema = new AnalyticsSchema(...$names);
            $this->client = Server::fresh($this->schema);

            try {
                (new History($this->client, $this->experiment, $this->schema))
                    ->saw('a', 'green')->bought('a', order: 'order-1', amount: 1000)->returned('order-1', 300)
                    ->saw('b', 'control');

                $this->assertConversions(['control' => [1, 1, 0], 'green' => [1, 1, 1]]);
                Assert::same($this->revenue()->variants['green']->net, 700);
            } finally {
                foreach ($names as $table) {
                    $this->client->executeQuery('DROP TABLE IF EXISTS ' . $table);
                }
            }
        }
    }

    public function addsUpWhatParticipantsBrought(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('a', 'control')->bought('a', order: 'order-1', amount: 1000)
            ->saw('b', 'control')
            ->saw('c', 'green')
            ->bought('c', order: 'order-2', amount: 2000)
            ->bought('c', '+1 day', order: 'order-3', amount: 500)
            ->saw('d', 'green')->bought('d', order: 'order-4', amount: 300);

        $results = $this->revenue();
        ['control' => $control, 'green' => $green] = $results->variants;

        Assert::same([$control->assigned, $control->participants, $control->converted], [2, 2, 1]);
        Assert::same($green->converted, 2);
        Assert::same([$control->gross, $control->refunds, $control->net, $control->orders], [1000, 0, 1000, 1]);
        Assert::same([$control->netSquares, $control->orderSquares, $control->netOrderProducts], [1_000_000.0, 1.0, 1000.0]);
        Assert::same([$green->gross, $green->refunds, $green->net, $green->orders], [2800, 0, 2800, 3]);
        // per participant: 2500 in two orders and 300 in one
        Assert::same([$green->netSquares, $green->orderSquares, $green->netOrderProducts], [6_340_000.0, 5.0, 5300.0]);
        Assert::true($results->isSound());
    }

    public function onlyOrdersOfTheWindowBringRevenue(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('a', 'green', '+1 hour')
            ->bought('a', '+59 minutes', order: 'before', amount: 1)
            ->bought('a', '+1 hour', order: 'at once', amount: 10)
            ->bought('a', '+7 days 1 hour -1 msec', order: 'last moment', amount: 100)
            ->bought('a', '+7 days 1 hour', order: 'too late', amount: 1000);

        Assert::same($this->revenue()->variants['green']->gross, 110);
    }

    public function takesRefundsOff(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('in parts', 'green')
            ->bought('in parts', order: 'order-1', amount: 1000)
            ->returned('order-1', 300, refund: 'first')
            ->returned('order-1', 200, refund: 'second')
            ->saw('in full', 'green')
            ->bought('in full', order: 'order-2', amount: 700)
            ->returned('order-2', 700)
            // delivered before the order it belongs to
            ->returned('order-3', 100)
            ->saw('out of order', 'green')->bought('out of order', order: 'order-3', amount: 400)
            ->returned('nobody knows this order', 5000);

        $results = $this->revenue();
        $green = $results->variants['green'];

        Assert::same([$green->gross, $green->refunds, $green->net], [2100, 1300, 800]);
        // the order refunded in full is not an order, and its buyer has bought all the same
        Assert::same($green->converted, 3);
        Assert::same([$green->orders, $green->orderSquares], [2, 2.0]);
        Assert::same([$green->netSquares, $green->netOrderProducts], [340_000.0, 800.0]);
        Assert::true($results->isSound());
    }

    public function aRefundAfterItsWindowIsReportedApart(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('a', 'green')->bought('a', '+1 day', order: 'order-1', amount: 1000)
            ->returned('order-1', 100, '+15 days -1 msec', refund: 'in time')
            ->returned('order-1', 200, '+15 days', refund: 'late')
            // after the moment of the report
            ->returned('order-1', 400, '+30 days', refund: 'not yet');

        $results = $this->revenue();
        $green = $results->variants['green'];

        Assert::same([$green->refunds, $green->net], [100, 900]);
        Assert::same([$results->lateRefunds, $results->lateRefundAmount], [1, 200]);
        Assert::true($results->isSound());
    }

    public function revenueWaitsForTheRefundWindow(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('ripe', 'green', '+9 days')->bought('ripe', '+10 days', order: 'order-1', amount: 1000)
            ->saw('unripe', 'green', '+9 days 1 second')->bought('unripe', '+10 days', order: 'order-2', amount: 5000);

        $green = $this->revenue()->variants['green'];

        Assert::same([$green->assigned, $green->participants, $green->gross], [2, 1, 1000]);
        Assert::false($this->revenue()->preliminary);
        // a preliminary sum: no refunds, no waiting for them
        $this->history->returned('order-1', 100, '+11 days')->returned('order-1', 30, '+10 days -1 msec', refund: 'clock that is behind');
        $preliminary = $this->reader()->revenue(
            experiment: $this->experiment,
            goal: 'purchase',
            currency: 'EUR',
            attributionWindow: Duration::days(7),
            refundWindow: Duration::zero(),
            asOf: History::at('+30 days'),
        );
        $green = $preliminary->variants['green'];

        Assert::same([$green->participants, $green->gross, $green->refunds], [2, 6000, 0]);
        Assert::same([$preliminary->lateRefunds, $preliminary->lateRefundAmount], [2, 130]);
        Assert::true($preliminary->preliminary);
    }

    public function anOrderInTwoExperimentsIsRefundedInBoth(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $pricing = new Experiment('pricing', ['old' => 1, 'new' => 1], 'old');
        $this->history->saw('a', 'green')->bought('a', order: 'order-1', amount: 1000)->returned('order-1', 400);
        (new History($this->client, $pricing))->saw('a', 'new', eventId: 'exposure of pricing')->bought('a', order: 'order-1', amount: 1000, experiment: 'pricing');

        Assert::same($this->revenue()->variants['green']->net, 600);
        Assert::same($this->revenue(experiment: $pricing)->variants['new']->net, 600);
    }

    public function namesMistakesInTheData(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('a', 'green')
            ->bought('a', order: 'dollars', amount: 700, currency: 'USD')
            ->returned('dollars', 100, currency: 'USD')
            ->returned('dollars', 100, '+20 days', currency: 'USD', refund: 'late')
            ->bought('a', order: 'no amount')
            ->bought('a')
            ->bought('a', order: 'too much', amount: 100)
            ->returned('too much', 101)
            ->bought('a', order: 'too much, one part late', amount: 100)
            ->returned('too much, one part late', 60)
            ->returned('too much, one part late', 60, '+20 days', refund: 'late')
            ->bought('a', order: 'refund in dollars', amount: 100)
            ->returned('refund in dollars', 10, currency: 'USD')
            ->bought('a', order: 'free of charge', amount: 0);

        $results = $this->revenue();

        Assert::same([$results->otherCurrencies, $results->withoutAmount, $results->refundsAboveOrders], [1, 2, 3]);
        Assert::same([$results->lateRefunds, $results->lateRefundAmount], [1, 60]);
        Assert::same($results->variants['green']->gross, 300);
        Assert::same($results->variants['green']->refunds, 171);
        Assert::same($results->variants['green']->orders, 3);
        Assert::false($results->isSound());
    }

    public function cutsOneParticipantDownToTheCap(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history
            ->saw('wholesale', 'green')
            ->bought('wholesale', order: 'order-1', amount: 900_000)
            ->bought('wholesale', order: 'order-2', amount: 100_000)
            // the cap comes after the refund
            ->saw('returned', 'green')->bought('returned', order: 'order-3', amount: 60_000)->returned('order-3', 20_000)
            ->saw('exactly', 'green')->bought('exactly', order: 'order-4', amount: 50_000);

        $green = $this->revenue(cap: 50_000)->variants['green'];

        Assert::same([$green->gross, $green->refunds, $green->net, $green->capped], [1_110_000, 20_000, 140_000, 1]);
        Assert::same([$green->netSquares, $green->netOrderProducts], [6.6e9, 190_000.0]);
    }

    /**
     * Squares of large sums do not fit into 64-bit integers.
     */
    public function survivesLargeAmounts(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->history->saw('a', 'green')->bought('a', order: 'order-1', amount: 9_000_000_000_000);

        Assert::same($this->revenue()->variants['green']->netSquares, 8.1e25);
    }

    public function anEmptyTableGivesZeros(): void
    {
        if (!Server::isConfigured()) {
            return;
        }

        $this->assertConversions(['control' => [0, 0, 0], 'green' => [0, 0, 0]]);
        Assert::same($this->revenue()->variants['control']->net, 0);
        Assert::true($this->revenue()->isSound());
    }

    private function reader(): ResultsReader
    {
        return new ResultsReader($this->client, $this->schema);
    }

    /**
     * @param array<string, array{int, int, int}> $expected variant => assigned, participants, converted
     */
    private function assertConversions(array $expected): ConversionResults
    {
        $results = $this->conversions();
        $counts = [];

        foreach ($results->variants as $variant => $numbers) {
            $counts[$variant] = [$numbers->assigned, $numbers->participants, $numbers->converted];
        }

        Assert::same($counts, $expected);

        return $results;
    }

    private function conversions(string $asOf = '+30 days', string $goal = 'purchase'): ConversionResults
    {
        return $this->onBothServers(fn(ResultsReader $reader): ConversionResults => $reader->conversions(
            experiment: $this->experiment,
            goal: $goal,
            attributionWindow: Duration::days(7),
            asOf: History::at($asOf),
        ));
    }

    private function revenue(
        string $asOf = '+30 days',
        ?int $cap = null,
        ?Experiment $experiment = null,
        string $goal = 'purchase',
    ): RevenueResults {
        return $this->onBothServers(fn(ResultsReader $reader): RevenueResults => $reader->revenue(
            experiment: $experiment ?? $this->experiment,
            goal: $goal,
            currency: 'EUR',
            attributionWindow: Duration::days(7),
            refundWindow: Duration::days(14),
            capPerParticipant: $cap,
            asOf: History::at($asOf),
        ));
    }

    /**
     * Every report is read twice: as we are, and as a user who may only read, on a
     * server where a join gives NULL instead of an empty value.
     *
     * @template T of object
     * @param callable(ResultsReader): T $read
     * @return T
     */
    private function onBothServers(callable $read): object
    {
        $results = $read($this->reader());
        $reportingUser = new FakeClient(fn(string $sql, array $params, Format $format): Output
            => $this->client->selectWithParams($sql, $params, $format, ['join_use_nulls' => 1, 'readonly' => 1]));

        Assert::equals($read(new ResultsReader($reportingUser, $this->schema)), $results);

        return $results;
    }
}
