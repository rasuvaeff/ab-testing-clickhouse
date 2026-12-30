<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ClickHouse\ConversionResults;
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\AbTesting\ClickHouse\RevenueResults;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\FakeClient;
use Rasuvaeff\AbTesting\ClickHouse\VariantConversions;
use Rasuvaeff\AbTesting\ClickHouse\VariantRevenue;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * What goes to the server and what is made of the answer. Whether the SQL counts
 * right is checked on a live server, tests/Integration.
 */
#[Test]
#[Covers(ResultsReader::class)]
#[Covers(ConversionResults::class)]
#[Covers(RevenueResults::class)]
#[Covers(VariantConversions::class)]
#[Covers(VariantRevenue::class)]
final class ResultsReaderTest
{
    public function asksForConversionsWithBoundValues(): void
    {
        $client = FakeClient::answering([]);
        $experiment = $this->experiment();
        (new ResultsReader($client, new AnalyticsSchema('e', 'c', 'r')))->conversions(
            experiment: $experiment,
            goal: "it's bound",
            attributionWindow: Duration::days(14),
            asOf: new DateTimeImmutable('2026-03-01 03:00:00.123456 +03:00'),
        );

        Assert::same($client->params, [
            'experiment' => 'checkout',
            'allocation' => $experiment->allocationId,
            'goal' => "it's bound",
            'attribution' => 1_209_600,
            'as_of' => '2026-03-01 00:00:00.123',
        ]);
        Assert::string($client->sql)
            ->contains('`ab-entrants` AS (')
            ->contains('`ab-active` AS (')
            ->contains("FROM e\n")
            ->contains('SELECT subject_id FROM c WHERE')
            ->contains("`ab-reached` AS (")
            ->contains("FROM c\n");
        Assert::false(str_contains($client->sql, 'bound'));
    }

    /**
     * The server reads a String parameter as escaped text: a backslash sent as it is starts an
     * escape sequence, a tab or a line feed ends the value. What stays as it is needs no escape.
     */
    #[DataProvider('textProvider')]
    public function escapesWhatTheServerWouldUnescape(string $value, string $sent): void
    {
        $client = FakeClient::answering([]);
        (new ResultsReader($client))->revenue(
            experiment: $this->experiment(),
            goal: $value,
            currency: $value,
            attributionWindow: Duration::days(7),
            refundWindow: Duration::days(14),
        );

        Assert::same($client->params['goal'], $sent);
        Assert::same($client->params['currency'], $sent);
    }

    public static function textProvider(): iterable
    {
        yield 'backslash' => ['paid\\trial', 'paid\\\\trial'];
        yield 'tab' => ["a\tb", 'a\tb'];
        yield 'line feed' => ["a\nb", 'a\nb'];
        yield 'carriage return' => ["a\rb", 'a\rb'];
        yield 'zero byte' => ["a\0b", 'a\0b'];
        yield 'an escape sequence written out is two characters, not one' => ['a\\nb', 'a\\\\nb'];
        yield 'everything at once' => ["\\\t\n\r\0", '\\\\\t\n\r\0'];
        yield 'quotes and other alphabets stay' => ["it's \"пок уп\" `x`", "it's \"пок уп\" `x`"];
    }

    /**
     * A name of the experiment and an allocation id have nothing to escape, and are escaped all the same.
     */
    public function sendsEveryTextThroughTheSameEscape(): void
    {
        $client = FakeClient::answering([]);
        $experiment = $this->experiment();
        (new ResultsReader($client))->conversions($experiment, "a\\b\tc", Duration::days(1));

        Assert::same(
            array_diff_key($client->params, ['as_of' => true, 'attribution' => true]),
            ['experiment' => 'checkout', 'allocation' => $experiment->allocationId, 'goal' => 'a\\\\b\tc'],
        );
    }

    /**
     * A table may be called `orders` or `refunds`. Every name the query gives to its own parts has a
     * character that a name of a table may not have.
     *
     * @param Closure(ResultsReader, Experiment): mixed $read
     */
    #[DataProvider('queryProvider')]
    public function namesItsPartsAsNoTableCanBeNamed(Closure $read, int $parts): void
    {
        $client = FakeClient::answering([]);
        $read(new ResultsReader($client, new AnalyticsSchema('entrants', 'conversions', 'refunds')), $this->experiment());

        Assert::same(preg_match_all('/(\S+) AS \($/m', $client->sql, $found), $parts);
        $refused = 0;

        foreach ($found[1] as $name) {
            Assert::string($name)->contains('`ab-');

            try {
                new AnalyticsSchema(trim($name, '`'));
            } catch (InvalidArgumentException) {
                ++$refused;
            }
        }

        Assert::same($refused, $parts);
    }

    public static function queryProvider(): iterable
    {
        yield 'conversions' => [
            static fn(ResultsReader $reader, Experiment $experiment): mixed
                => $reader->conversions($experiment, 'purchase', Duration::days(7)),
            4,
        ];
        yield 'revenue' => [
            static fn(ResultsReader $reader, Experiment $experiment): mixed
                => $reader->revenue($experiment, 'purchase', 'EUR', Duration::days(7), Duration::days(14)),
            7,
        ];
    }

    public function asksForRevenueWithBoundValues(): void
    {
        $client = FakeClient::answering([]);
        (new ResultsReader($client, new AnalyticsSchema('e', 'c', 'r')))->revenue(
            experiment: $this->experiment(),
            goal: 'purchase',
            currency: 'EUR',
            attributionWindow: Duration::days(7),
            refundWindow: Duration::seconds(1.9),
            capPerParticipant: 1,
        );

        Assert::same(
            array_diff_key($client->params, ['as_of' => true, 'allocation' => true]),
            [
                'experiment' => 'checkout',
                'goal' => 'purchase',
                'attribution' => 604_800,
                'currency' => 'EUR',
                'refund' => 1,
                'maturity' => 604_801,
                'cap' => 1,
            ],
        );
        Assert::string($client->sql)
            ->contains("FROM e\n")
            ->contains("`ab-reached` AS (")
            ->contains("FROM c\n")
            ->contains('SELECT conversion_key FROM c WHERE')
            ->contains("FROM r\n");
    }

    public function withoutACapNothingIsCutDown(): void
    {
        $client = FakeClient::answering([]);
        $this->revenue($client, refundWindow: Duration::zero());

        Assert::same($client->params['cap'], PHP_INT_MAX);
        Assert::same($client->params['refund'], 0);
    }

    /**
     * Without a refund window the sum is preliminary, and the results remember it.
     */
    #[DataProvider('refundWindowProvider')]
    public function saysWhenTheSumIsPreliminary(Duration $refundWindow, bool $preliminary): void
    {
        Assert::same($this->revenue(FakeClient::answering([]), refundWindow: $refundWindow)->preliminary, $preliminary);
    }

    public static function refundWindowProvider(): iterable
    {
        yield 'no window' => [Duration::zero(), true];
        yield 'less than a second is no window' => [Duration::millis(999), true];
        yield 'a second' => [Duration::seconds(1), false];
        yield 'two weeks' => [Duration::days(14), false];
    }

    public function theReportIsOfNowByDefault(): void
    {
        $client = FakeClient::answering([]);
        $before = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');
        (new ResultsReader($client))->conversions($this->experiment(), 'purchase', Duration::days(1));
        $after = (new DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.v');

        Assert::true($before <= $client->params['as_of'] && $client->params['as_of'] <= $after);
        Assert::string($client->sql)->contains('FROM ab_exposures')->contains('FROM ab_conversions');
    }

    /**
     * Servers before 25.8 quote 64-bit integers.
     */
    public function readsConversions(): void
    {
        $results = (new ResultsReader(FakeClient::answering([
            ['variant_name' => 'green', 'assigned' => '12', 'participants' => '10', 'converted_count' => '3', 'mixed_count' => '2'],
            ['variant_name' => 'control', 'assigned' => 9, 'participants' => 8, 'converted_count' => 1, 'mixed_count' => 1],
        ])))->conversions($this->experiment(), 'purchase', Duration::seconds(1));

        Assert::equals($results, new ConversionResults(
            variants: [
                'blue' => new VariantConversions(variant: 'blue', assigned: 0, participants: 0, converted: 0),
                'control' => new VariantConversions(variant: 'control', assigned: 9, participants: 8, converted: 1),
                'green' => new VariantConversions(variant: 'green', assigned: 12, participants: 10, converted: 3),
            ],
            mixed: 3,
        ));
    }

    public function readsRevenue(): void
    {
        $results = $this->revenue(FakeClient::answering([
            [
                'variant_name' => 'green', 'assigned' => '12', 'participants' => '10', 'mixed_count' => '2', 'converted_count' => '5',
                'gross' => '9000', 'refunded' => '1000', 'net' => '7000', 'net_squares' => 1.5e7,
                'kept_orders' => '4', 'order_squares' => 6, 'net_order_products' => 12000.5, 'capped' => '1',
                'other_currencies' => '1', 'without_amount' => '2', 'refunds_above_orders' => '3',
                'late_refunds' => '4', 'late_refund_amount' => 500.0,
            ],
            [
                'variant_name' => 'control', 'assigned' => 1, 'participants' => 1, 'mixed_count' => 1,
                'gross' => null, 'refunded' => null, 'net' => null, 'net_squares' => null,
                'kept_orders' => null, 'order_squares' => null, 'net_order_products' => null, 'capped' => null,
                'other_currencies' => null, 'without_amount' => 1, 'refunds_above_orders' => null,
                'late_refunds' => 1, 'late_refund_amount' => 50,
            ],
        ]));
        $empty = static fn(string $variant, int $people): VariantRevenue => new VariantRevenue(
            variant: $variant,
            assigned: $people,
            participants: $people,
            converted: 0,
            gross: 0,
            refunds: 0,
            net: 0,
            netSquares: 0.0,
            orders: 0,
            orderSquares: 0.0,
            netOrderProducts: 0.0,
            capped: 0,
        );

        Assert::equals($results, new RevenueResults(
            variants: [
                'blue' => $empty('blue', 0),
                'control' => $empty('control', 1),
                'green' => new VariantRevenue(
                    variant: 'green',
                    assigned: 12,
                    participants: 10,
                    converted: 5,
                    gross: 9000,
                    refunds: 1000,
                    net: 7000,
                    netSquares: 1.5e7,
                    orders: 4,
                    orderSquares: 6.0,
                    netOrderProducts: 12000.5,
                    capped: 1,
                ),
            ],
            mixed: 3,
            otherCurrencies: 1,
            withoutAmount: 3,
            refundsAboveOrders: 3,
            lateRefunds: 5,
            lateRefundAmount: 550,
            preliminary: false,
        ));
    }

    #[DataProvider('soundProvider')]
    public function saysWhenTheAmountsProveNothing(RevenueResults $results, bool $sound): void
    {
        Assert::same($results->isSound(), $sound);
    }

    public static function soundProvider(): iterable
    {
        $results = static fn(int ...$counts): RevenueResults => new RevenueResults(...[
            'variants' => [], 'mixed' => 1, 'otherCurrencies' => 0, 'withoutAmount' => 0, 'refundsAboveOrders' => 0,
            'lateRefunds' => 1, 'lateRefundAmount' => 1, 'preliminary' => true, ...$counts,
        ]);

        yield 'late refunds, mixed participants and a preliminary sum are not mistakes' => [$results(), true];
        yield 'another currency' => [$results(otherCurrencies: 1), false];
        yield 'no amount' => [$results(withoutAmount: 1), false];
        yield 'too much refunded' => [$results(refundsAboveOrders: 1), false];
    }

    /**
     * @param Closure(ResultsReader, Experiment): mixed $read
     */
    #[DataProvider('invalidProvider')]
    public function rejects(Closure $read, string $message): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage($message);

        $read(new ResultsReader(FakeClient::answering([])), $this->experiment());
    }

    public static function invalidProvider(): iterable
    {
        yield 'no time to convert' => [
            static fn(ResultsReader $reader, Experiment $experiment): mixed
                => $reader->conversions($experiment, 'purchase', Duration::millis(999)),
            'Attribution window must be at least one second',
        ];
        yield 'no money at all' => [
            static fn(ResultsReader $reader, Experiment $experiment): mixed
                => $reader->revenue($experiment, 'purchase', 'EUR', Duration::days(1), Duration::zero(), 0),
            'Cap per participant must be at least 1, got 0',
        ];
    }

    private function revenue(FakeClient $client, ?Duration $refundWindow = null): RevenueResults
    {
        return (new ResultsReader($client))->revenue(
            experiment: $this->experiment(),
            goal: 'purchase',
            currency: 'EUR',
            attributionWindow: Duration::days(7),
            refundWindow: $refundWindow ?? Duration::days(14),
        );
    }

    /**
     * With a variant nobody can get.
     */
    private function experiment(): Experiment
    {
        return new Experiment(
            name: 'checkout',
            variants: ['control' => 1, 'green' => 1, 'blue' => 1, 'off' => 0],
            fallbackVariant: 'control',
        );
    }
}
