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
        Assert::string($client->sql)->contains('entrants AS (')->contains('active AS (')->contains('FROM e')->contains('FROM c AS c');
        Assert::false(str_contains($client->sql, 'bound'));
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
        Assert::string($client->sql)->contains('FROM e')->contains('FROM c')->contains('FROM r');
    }

    public function withoutACapNothingIsCutDown(): void
    {
        $client = FakeClient::answering([]);
        $this->revenue($client, refundWindow: Duration::zero());

        Assert::same($client->params['cap'], PHP_INT_MAX);
        Assert::same($client->params['refund'], 0);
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
                'variant_name' => 'green', 'assigned' => '12', 'participants' => '10', 'mixed_count' => '2',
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
            'lateRefunds' => 1, 'lateRefundAmount' => 1, ...$counts,
        ]);

        yield 'late refunds and mixed participants are not mistakes' => [$results(), true];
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
