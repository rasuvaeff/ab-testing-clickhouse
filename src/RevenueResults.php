<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

use Rasuvaeff\AbTesting\Stats\DataProblem;
use Rasuvaeff\AbTesting\Stats\Report;
use Rasuvaeff\AbTesting\Stats\RevenueData;
use Rasuvaeff\AbTesting\Stats\TestAnalysis;
use Rasuvaeff\AbTesting\Stats\TestPlan;

/**
 * Three of the numbers are mistakes in the data: above zero, the amounts prove
 * nothing, see {@see isSound()}.
 *
 * @api
 */
final readonly class RevenueResults
{
    /**
     * @param array<string, VariantRevenue> $variants by name, every variant with a weight, also one
     *     nobody has got yet
     * @param int $mixed participants who saw more than one variant; they are in no other number
     * @param int $otherCurrencies orders in another currency; not in the revenue
     * @param int $withoutAmount conversions without an amount; not in the revenue
     * @param int $refundsAboveOrders orders with refunds above the amount or in another currency
     * @param int $lateRefunds refunds that came after the refund window; not subtracted
     * @param int $lateRefundAmount their sum
     */
    public function __construct(
        public array $variants,
        public int $mixed,
        public int $otherCurrencies,
        public int $withoutAmount,
        public int $refundsAboveOrders,
        public int $lateRefunds,
        public int $lateRefundAmount,
    ) {}

    public function isSound(): bool
    {
        return $this->problems() === [];
    }

    /**
     * Whether a variant brings more than the control, or why it cannot be said
     * yet. Amounts that are not sound give no verdict.
     *
     * @param TestPlan $plan made before the start, with the weights of the experiment
     * @param string $metric name of the revenue among the deciding metrics of the plan
     */
    public function verdict(TestPlan $plan, string $metric): Report
    {
        $assigned = $data = [];

        foreach ($this->variants as $variant => $row) {
            $assigned[$variant] = $row->assigned;
            $data[] = new RevenueData(
                variant: $row->variant,
                participants: $row->participants,
                gross: $row->gross,
                refunds: $row->refunds,
                net: $row->net,
                netSquares: $row->netSquares,
                orders: $row->orders,
                orderSquares: $row->orderSquares,
                netOrderProducts: $row->netOrderProducts,
            );
        }

        return (new TestAnalysis(plan: $plan, assigned: $assigned))->revenue(
            metric: $metric,
            variants: $data,
            problems: $this->problems(),
        );
    }

    /**
     * @return list<DataProblem>
     */
    private function problems(): array
    {
        $problems = [];

        if ($this->otherCurrencies > 0) {
            $problems[] = DataProblem::MixedCurrencies;
        }

        if ($this->withoutAmount > 0) {
            $problems[] = DataProblem::MissingAmounts;
        }

        if ($this->refundsAboveOrders > 0) {
            $problems[] = DataProblem::RefundsAboveOrders;
        }

        return $problems;
    }
}
