<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

/**
 * @api
 */
final readonly class VariantConversions
{
    /**
     * @param int $assigned everyone who entered the test with this variant
     * @param int $participants those of them whose attribution window has closed
     * @param int $converted participants who reached the goal in the window, each counted once
     */
    public function __construct(
        public string $variant,
        public int $assigned,
        public int $participants,
        public int $converted,
    ) {}
}
