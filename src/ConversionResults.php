<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

use Rasuvaeff\AbTesting\Stats\ConversionData;
use Rasuvaeff\AbTesting\Stats\Report;
use Rasuvaeff\AbTesting\Stats\TestAnalysis;
use Rasuvaeff\AbTesting\Stats\TestPlan;

/**
 * @api
 */
final readonly class ConversionResults
{
    /**
     * @param array<string, VariantConversions> $variants by name, every variant with a weight, also one
     *     nobody has got yet
     * @param int $mixed participants who saw more than one variant; they are in no other number
     */
    public function __construct(
        public array $variants,
        public int $mixed,
    ) {}

    /**
     * Whether a variant is better than the control, or why it cannot be said yet.
     *
     * @param TestPlan $plan made before the start, with the weights the test started with
     * @param string $metric name of this goal among the deciding metrics of the plan
     */
    public function verdict(TestPlan $plan, string $metric): Report
    {
        $assigned = $data = [];

        foreach ($this->variants as $variant => $row) {
            $assigned[$variant] = $row->assigned;
            $data[] = new ConversionData(
                variant: $row->variant,
                participants: $row->participants,
                converted: $row->converted,
            );
        }

        return (new TestAnalysis(plan: $plan, assigned: $assigned))->conversion(metric: $metric, variants: $data);
    }
}
