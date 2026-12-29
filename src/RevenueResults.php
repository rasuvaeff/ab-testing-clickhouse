<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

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
        return $this->otherCurrencies === 0 && $this->withoutAmount === 0 && $this->refundsAboveOrders === 0;
    }
}
