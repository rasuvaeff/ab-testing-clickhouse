<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests;

use Rasuvaeff\AbTesting\ClickHouse\ConversionResults;
use Rasuvaeff\AbTesting\ClickHouse\RevenueResults;
use Rasuvaeff\AbTesting\ClickHouse\VariantConversions;
use Rasuvaeff\AbTesting\ClickHouse\VariantRevenue;
use Rasuvaeff\AbTesting\Stats\ConversionData;
use Rasuvaeff\AbTesting\Stats\DataProblem;
use Rasuvaeff\AbTesting\Stats\NoDecisionReason;
use Rasuvaeff\AbTesting\Stats\Outcome;
use Rasuvaeff\AbTesting\Stats\RevenueData;
use Rasuvaeff\AbTesting\Stats\TestAnalysis;
use Rasuvaeff\AbTesting\Stats\TestPlan;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

/**
 * The numbers of the report reach the statistics without a loss: the verdict
 * equals the one of the same numbers written by hand.
 */
#[Test]
#[Covers(ConversionResults::class)]
#[Covers(RevenueResults::class)]
final class VerdictTest
{
    private const array ASSIGNED = ['control' => 10_400, 'green' => 10_300];

    public function theConversionIsJudged(): void
    {
        $results = new ConversionResults(variants: [
            'control' => new VariantConversions(variant: 'control', assigned: 10_400, participants: 10_000, converted: 1_000),
            'green' => new VariantConversions(variant: 'green', assigned: 10_300, participants: 9_900, converted: 1_400),
        ], mixed: 3);

        $report = $results->verdict(self::plan(), 'purchase');

        Assert::equals($report, (new TestAnalysis(self::plan(), self::ASSIGNED))->conversion('purchase', [
            new ConversionData(variant: 'control', participants: 10_000, converted: 1_000),
            new ConversionData(variant: 'green', participants: 9_900, converted: 1_400),
        ]));
        Assert::same($report->comparisons['green']->outcome, Outcome::BetterThanControl);
    }

    /** Participants whose window is still open are in no rate, but the split is checked on them too. */
    public function theSplitIsCheckedOnEverybodyAssigned(): void
    {
        $results = new ConversionResults(variants: [
            'control' => new VariantConversions(variant: 'control', assigned: 20_000, participants: 10_000, converted: 1_000),
            'green' => new VariantConversions(variant: 'green', assigned: 10_300, participants: 9_900, converted: 1_400),
        ], mixed: 0);

        Assert::same($results->verdict(self::plan(), 'purchase')->comparisons['green']->outcome, Outcome::SampleRatioMismatch);
    }

    public function theRevenueIsJudged(): void
    {
        $report = self::revenue()->verdict(self::plan(), 'net_revenue');

        Assert::equals($report, (new TestAnalysis(self::plan(), self::ASSIGNED))->revenue('net_revenue', [
            new RevenueData('control', 10_000, 2_100_000, 100_000, 2_000_000, 4.4e9, 990, 1_010.0, 2_050_000.0),
            new RevenueData('green', 9_900, 3_000_000, 120_000, 2_880_000, 6.5e9, 1_390, 1_430.0, 2_950_000.0),
        ], []));
        Assert::same($report->comparisons['green']->outcome, Outcome::BetterThanControl);
        Assert::same($report->revenue['green']->refunds, 120_000);
    }

    /** @param list<DataProblem> $problems */
    #[DataProvider('problemProvider')]
    public function unsoundAmountsGiveNoVerdict(RevenueResults $results, array $problems): void
    {
        $report = $results->verdict(self::plan(), 'net_revenue');

        Assert::false($results->isSound());
        Assert::same($report->problems, $problems);
        Assert::same($report->comparisons['green']->reason, NoDecisionReason::DataProblem);
    }

    public static function problemProvider(): iterable
    {
        yield 'another currency' => [self::revenue(otherCurrencies: 1), [DataProblem::MixedCurrencies]];
        yield 'no amount' => [self::revenue(withoutAmount: 1), [DataProblem::MissingAmounts]];
        yield 'more returned than paid' => [self::revenue(refundsAboveOrders: 1), [DataProblem::RefundsAboveOrders]];
        yield 'everything at once' => [
            self::revenue(otherCurrencies: 1, withoutAmount: 1, refundsAboveOrders: 1),
            [DataProblem::MixedCurrencies, DataProblem::MissingAmounts, DataProblem::RefundsAboveOrders],
        ];
    }

    public function lateRefundsDoNotSpoilTheAmounts(): void
    {
        Assert::true(self::revenue()->isSound());
    }

    /**
     * Read without a refund window, the same numbers that make green better give no decision: what
     * comes back is not taken off yet.
     */
    public function aPreliminarySumGivesNoVerdict(): void
    {
        $results = self::revenue(preliminary: true);
        $report = $results->verdict(self::plan(), 'net_revenue');
        $green = $report->comparisons['green'];

        Assert::true($results->isSound());
        Assert::same($report->problems, [DataProblem::PreliminaryAmounts]);
        Assert::same([$green->outcome, $green->reason], [Outcome::NoDecisionYet, NoDecisionReason::DataProblem]);
        Assert::null($green->difference);
        Assert::same($report->betterThanControl(), []);
        // the sums are still there to be watched
        Assert::same($report->revenue['green']->net, 2_880_000);
    }

    public function aPreliminarySumWithMistakesNamesBoth(): void
    {
        $report = self::revenue(otherCurrencies: 1, refundsAboveOrders: 1, preliminary: true)->verdict(self::plan(), 'net_revenue');

        Assert::same($report->problems, [DataProblem::MixedCurrencies, DataProblem::RefundsAboveOrders, DataProblem::PreliminaryAmounts]);
    }

    private static function plan(): TestPlan
    {
        return new TestPlan(
            control: 'control',
            weights: ['control' => 50, 'green' => 50],
            plannedParticipants: 20_000,
            decidingMetrics: ['purchase', 'net_revenue'],
        );
    }

    private static function revenue(
        int $otherCurrencies = 0,
        int $withoutAmount = 0,
        int $refundsAboveOrders = 0,
        bool $preliminary = false,
    ): RevenueResults {
        return new RevenueResults(
            variants: [
                'control' => new VariantRevenue('control', 10_400, 10_000, 1_000, 2_100_000, 100_000, 2_000_000, 4.4e9, 990, 1_010.0, 2_050_000.0, 0),
                'green' => new VariantRevenue('green', 10_300, 9_900, 1_400, 3_000_000, 120_000, 2_880_000, 6.5e9, 1_390, 1_430.0, 2_950_000.0, 4),
            ],
            mixed: 0,
            otherCurrencies: $otherCurrencies,
            withoutAmount: $withoutAmount,
            refundsAboveOrders: $refundsAboveOrders,
            lateRefunds: 2,
            lateRefundAmount: 500,
            preliminary: $preliminary,
        );
    }
}
