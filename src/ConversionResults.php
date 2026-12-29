<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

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
}
