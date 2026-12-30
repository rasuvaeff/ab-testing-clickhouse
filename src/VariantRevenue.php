<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

/**
 * Amounts are in minor units. The sums of squares and of products are what the
 * spread of the revenue and of the average order is computed from: each is taken
 * per participant and then added up.
 *
 * @api
 */
final readonly class VariantRevenue
{
    /**
     * @param int $assigned everyone who entered the test with this variant
     * @param int $participants those of them whose attribution and refund windows have closed, buyers or not
     * @param int $converted participants who reached the goal in the attribution window, whatever became of the order
     * @param int $gross everything they ordered in the attribution window
     * @param int $refunds everything refunded in the refund window
     * @param int $net gross minus refunds, after the cap
     * @param int $orders orders that were not refunded in full
     * @param int $capped participants whose net revenue was cut down to the cap
     */
    public function __construct(
        public string $variant,
        public int $assigned,
        public int $participants,
        public int $converted,
        public int $gross,
        public int $refunds,
        public int $net,
        public float $netSquares,
        public int $orders,
        public float $orderSquares,
        public float $netOrderProducts,
        public int $capped,
    ) {}
}
