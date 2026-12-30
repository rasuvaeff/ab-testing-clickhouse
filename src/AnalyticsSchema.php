<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

use InvalidArgumentException;
use Rasuvaeff\AbTesting\Event\EventType;

/**
 * Names of the tables and their columns. Everything that writes, creates or
 * reads the tables takes them from here, so the three cannot disagree.
 *
 * @api
 */
final readonly class AnalyticsSchema
{
    /** Fields of the row of an exposure, contract v1. `ingested_at` is not among them: the table fills it. */
    public const array EXPOSURE_COLUMNS = [
        'v',
        'event_id',
        'occurred_at',
        'experiment',
        'variant',
        'subject_id',
        'decision_reason',
        'assignment_source',
        'allocation_id',
        'variant_weight',
        'total_weight',
        'environment',
        'dimensions',
    ];

    public const array CONVERSION_COLUMNS = [
        'v',
        'event_id',
        'occurred_at',
        'experiment',
        'variant',
        'subject_id',
        'goal',
        'decision_reason',
        'assignment_source',
        'allocation_id',
        'exposure_event_id',
        'conversion_key',
        'value_minor',
        'currency',
        'environment',
        'dimensions',
    ];

    public const array REFUND_COLUMNS = [
        'v',
        'event_id',
        'occurred_at',
        'conversion_key',
        'value_minor',
        'currency',
    ];

    /**
     * @param non-empty-string $exposures
     * @param non-empty-string $conversions
     * @param non-empty-string $refunds
     */
    public function __construct(
        public string $exposures = 'ab_exposures',
        public string $conversions = 'ab_conversions',
        public string $refunds = 'ab_refunds',
    ) {
        foreach ([$exposures, $conversions, $refunds] as $table) {
            if (preg_match('/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/', $table) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid table name "%s"', $table));
            }
        }
    }

    /**
     * Message type => table and columns, for the exporter of an outbox: the shape
     * `MapClickHouseMessageRouter` of `rasuvaeff/yii3-outbox-clickhouse` takes.
     *
     * @return non-empty-array<string, array{table: non-empty-string, columns: non-empty-list<non-empty-string>}>
     */
    public function routes(): array
    {
        return [
            EventType::Exposure->value => ['table' => $this->exposures, 'columns' => self::EXPOSURE_COLUMNS],
            EventType::Conversion->value => ['table' => $this->conversions, 'columns' => self::CONVERSION_COLUMNS],
            EventType::Refund->value => ['table' => $this->refunds, 'columns' => self::REFUND_COLUMNS],
        ];
    }
}
