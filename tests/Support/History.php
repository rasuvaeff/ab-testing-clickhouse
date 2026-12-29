<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\ClickHouseToolkit\ClickHouseBatchWriter;
use SimPod\ClickHouseClient\Client\ClickHouseClient;

/**
 * What visitors did, written as rows of the contract. Times are relative to the
 * start of the test: `+1 day`.
 */
final class History
{
    private const string START = '2026-03-01 00:00:00 UTC';

    private int $events = 0;

    public function __construct(
        private readonly ClickHouseClient $client,
        private readonly Experiment $experiment,
        private readonly AnalyticsSchema $schema = new AnalyticsSchema(),
    ) {}

    public static function at(string $time): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::START))->modify($time);
    }

    public function saw(
        string $subject,
        string $variant,
        string $at = '+0 seconds',
        string $reason = 'assigned',
        string $source = 'computed',
        ?string $allocation = null,
        ?string $eventId = null,
    ): self {
        $this->write($this->schema->exposures, AnalyticsSchema::EXPOSURE_COLUMNS, [
            'v' => 1,
            'event_id' => $eventId ?? $this->nextId(),
            'occurred_at' => $this->time($at),
            'experiment' => $this->experiment->name,
            'variant' => $variant,
            'subject_id' => $subject,
            'decision_reason' => $reason,
            'assignment_source' => $source,
            'allocation_id' => $allocation ?? $this->experiment->allocationId,
            'variant_weight' => 1,
            'total_weight' => 2,
            'environment' => '',
            'dimensions' => '{}',
        ]);

        return $this;
    }

    public function bought(
        string $subject,
        string $at = '+1 hour',
        ?string $order = null,
        ?int $amount = null,
        string $currency = 'EUR',
        string $goal = 'purchase',
        ?string $experiment = null,
        ?string $eventId = null,
        string $allocation = 'any',
    ): self {
        $this->write($this->schema->conversions, AnalyticsSchema::CONVERSION_COLUMNS, [
            'v' => 1,
            'event_id' => $eventId ?? ($order === null ? $this->nextId() : 'conversion of ' . $order . $goal . $experiment),
            'occurred_at' => $this->time($at),
            'experiment' => $experiment ?? $this->experiment->name,
            'variant' => 'not looked at',
            'subject_id' => $subject,
            'goal' => $goal,
            'decision_reason' => 'assigned',
            'assignment_source' => 'computed',
            'allocation_id' => $allocation,
            'exposure_event_id' => '',
            'conversion_key' => $order ?? '',
            'value_minor' => $amount,
            'currency' => $amount === null ? '' : $currency,
            'environment' => '',
            'dimensions' => '{}',
        ]);

        return $this;
    }

    public function returned(
        string $order,
        int $amount,
        string $at = '+2 days',
        string $currency = 'EUR',
        string $refund = 'refund',
    ): self {
        $this->write($this->schema->refunds, AnalyticsSchema::REFUND_COLUMNS, [
            'v' => 1,
            'event_id' => $refund . ' of ' . $order,
            'occurred_at' => $this->time($at),
            'conversion_key' => $order,
            'value_minor' => $amount,
            'currency' => $currency,
        ]);

        return $this;
    }

    /**
     * @param list<string> $columns
     * @param array<string, scalar|null> $row
     */
    private function write(string $table, array $columns, array $row): void
    {
        (new ClickHouseBatchWriter($this->client, $table, $columns))->write([$row]);
    }

    private function nextId(): string
    {
        return sprintf('event-%05d', ++$this->events);
    }

    private function time(string $at): string
    {
        return self::at($at)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    }
}
