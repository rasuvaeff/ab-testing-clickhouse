<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\Duration\Duration;
use SimPod\ClickHouseClient\Client\ClickHouseClient;
use SimPod\ClickHouseClient\Format\JsonEachRow;

/**
 * The numbers of a test, ready for `rasuvaeff/ab-testing-stats` or any other
 * calculation. They say how much, not who has won.
 *
 * A report covers one allocation: the experiment with its salt, weights and
 * targeting as they are in the given definition. After a change of any of them
 * the numbers start from zero. For an earlier one pass the earlier definition.
 *
 * Who is counted:
 *
 * - A participant is a subject whose first exposure in this allocation was drawn
 *   in it. Kept from an earlier allocation, they are not; nor are forced variants.
 *   Exposures of the fallback variant are ignored: they show the site as it was
 *   before the test.
 * - A participant who saw two variants is taken out and reported apart.
 * - A conversion counts from the first exposure until the end of the attribution
 *   window. A participant whose window is still open is only in `assigned`:
 *   otherwise the latest ones would look like those who did not buy.
 * - An event delivered twice counts once, whatever the server has merged so far.
 *   Reported again with another time, it counts at the earliest of the times that
 *   were delivered, in whatever order the rows arrived.
 *
 * Only reads, and works for a read-only user of the server.
 *
 * @api
 */
final readonly class ResultsReader
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.v';

    /**
     * The server reads a parameter of the type String as escaped text. Sent as it is,
     * a goal with a backslash is another goal, and a tab or a line feed is refused.
     */
    private const array ESCAPES = ['\\' => '\\\\', "\t" => '\t', "\n" => '\n', "\r" => '\r', "\0" => '\0'];

    /**
     * Names inside a query are quoted and have a hyphen, which no name of a table in
     * {@see AnalyticsSchema} may have: a table called `orders` or `e` is not taken for
     * a part of the query.
     */
    private const string ENTRANTS_NAME = '`ab-entrants`';

    private const string ACTIVE_NAME = '`ab-active`';

    /**
     * Fallback exposures are left out before anything else. The first of the rest
     * decides whether the subject is a participant. The variant is any of them: whoever
     * saw two is not counted for either.
     *
     * There may be millions of subjects, so what the server keeps for each of them is
     * numbers: `entry` is the time of an exposure in milliseconds, doubled, plus one
     * when the variant was not drawn here.
     */
    private const string ENTRANTS = <<<'SQL'
        %1$s AS (
            SELECT
                subject_id,
                min(entry) AS first_entry,
                any(variant) AS entry_variant,
                fromUnixTimestamp64Milli(intDiv(first_entry, 2), 'UTC') AS entered_at,
                min(cityHash64(variant)) != max(cityHash64(variant)) AS mixed
            FROM (
                SELECT
                    subject_id,
                    variant,
                    toUnixTimestamp64Milli(occurred_at) * 2
                        + (decision_reason = 'forced' OR assignment_source = 'carried_over') AS entry
                FROM %2$s
                WHERE experiment = {experiment:String}
                    AND allocation_id = {allocation:String}
                    AND decision_reason IN ('assigned', 'forced')
                    AND occurred_at < {as_of:DateTime64(3, 'UTC')}
                    %3$s
            )
            GROUP BY subject_id
            HAVING first_entry %% 2 = 0
        )
        SQL;

    /** Those with a conversion are few: with them alone the server needs little memory to join. */
    private const string WITH_CONVERSION = <<<'SQL'
        AND subject_id IN (
            SELECT subject_id FROM %1$s WHERE experiment = {experiment:String} AND goal = {goal:String}
        )
        SQL;

    /**
     * One row for every event of the goal. The rows of one event are put together by
     * `event_id`, and the one with the earliest time wins: neither the order of delivery
     * nor a merge on the server changes it. Rows of the same time are taken for equal,
     * and which of two different ones counts is not defined. `argMin` takes a tuple, because it skips a NULL that stands alone.
     */
    private const string REACHED = <<<'SQL'
        `ab-reached` AS (
            SELECT
                event_id AS order_id,
                argMin((subject_id, conversion_key, occurred_at, value_minor, currency), occurred_at) AS earliest,
                earliest.1 AS order_subject,
                earliest.2 AS order_key,
                earliest.3 AS ordered_at,
                earliest.4 AS amount,
                earliest.5 AS order_currency
            FROM %1$s
            WHERE experiment = {experiment:String} AND goal = {goal:String}
            GROUP BY event_id
        )
        SQL;

    /** The same rule without the money: a goal may have many more events than there are orders. */
    private const string HAPPENED = <<<'SQL'
        `ab-reached` AS (
            SELECT argMin(subject_id, occurred_at) AS order_subject, min(occurred_at) AS ordered_at
            FROM %1$s
            WHERE experiment = {experiment:String} AND goal = {goal:String}
            GROUP BY event_id
        )
        SQL;

    private const string CONVERSIONS = <<<'SQL'
        WITH %1$s,
        %2$s,
        `ab-converted` AS (
            SELECT DISTINCT `ab-c`.order_subject AS converted_id
            FROM `ab-reached` AS `ab-c`
            INNER JOIN `ab-active` AS `ab-e` ON `ab-e`.subject_id = `ab-c`.order_subject
            WHERE `ab-c`.ordered_at >= `ab-e`.entered_at
                AND `ab-c`.ordered_at < `ab-e`.entered_at + toIntervalSecond({attribution:UInt32})
        )
        SELECT
            entry_variant AS variant_name,
            countIf(NOT mixed) AS assigned,
            countIf(NOT mixed AND closed) AS participants,
            countIf(NOT mixed AND closed AND subject_id IN (SELECT converted_id FROM `ab-converted`)) AS converted_count,
            countIf(mixed) AS mixed_count
        FROM (
            SELECT
                *,
                entered_at + toIntervalSecond({attribution:UInt32}) <= {as_of:DateTime64(3, 'UTC')} AS closed
            FROM `ab-entrants`
        )
        GROUP BY variant_name
        SQL;

    /**
     * From events to orders, from orders to participants, from participants to
     * variants. A refund reported twice is put together like a conversion: by
     * `event_id`, the earliest time wins. Without a refund window every refund is late, also
     * one dated before its order by a clock that is behind. Every `ifNull` is there for a server where
     * `join_use_nulls` is on.
     */
    private const string REVENUE = <<<'SQL'
        WITH %1$s,
        %2$s,
        `ab-refunds` AS (
            SELECT
                event_id AS refund_id,
                argMin((conversion_key, occurred_at, value_minor, currency), occurred_at) AS earliest,
                earliest.1 AS refund_key,
                earliest.2 AS refunded_at,
                earliest.3 AS refund_amount,
                earliest.4 AS refund_currency
            FROM %4$s
            WHERE occurred_at < {as_of:DateTime64(3, 'UTC')}
                AND conversion_key IN (
                    SELECT conversion_key FROM %3$s WHERE experiment = {experiment:String} AND goal = {goal:String}
                )
            GROUP BY event_id
        ),
        `ab-orders` AS (
            SELECT
                `ab-c`.order_id AS order_id,
                `ab-e`.subject_id AS buyer_id,
                `ab-c`.order_key AS order_key,
                `ab-c`.ordered_at AS ordered_at,
                ifNull(`ab-c`.amount, 0) AS price,
                `ab-c`.amount IS NULL AS unpriced,
                NOT unpriced AND `ab-c`.order_currency != {currency:String} AS foreign_currency
            FROM `ab-reached` AS `ab-c`
            INNER JOIN `ab-active` AS `ab-e` ON `ab-e`.subject_id = `ab-c`.order_subject
            WHERE NOT `ab-e`.mixed
                AND `ab-e`.entered_at + toIntervalSecond({maturity:UInt32}) <= {as_of:DateTime64(3, 'UTC')}
                AND `ab-c`.ordered_at >= `ab-e`.entered_at
                AND `ab-c`.ordered_at < `ab-e`.entered_at + toIntervalSecond({attribution:UInt32})
        ),
        `ab-settled` AS (
            SELECT
                `ab-o`.order_id AS settled_id,
                any(`ab-o`.buyer_id) AS settled_buyer,
                any(`ab-o`.price) AS settled_price,
                any(NOT `ab-o`.unpriced AND NOT `ab-o`.foreign_currency) AS counted,
                any(`ab-o`.unpriced) AS is_unpriced,
                any(`ab-o`.foreign_currency) AS is_foreign,
                ifNull(sumIf(`ab-r`.refund_amount, {refund:UInt32} > 0 AND `ab-r`.refunded_at < `ab-o`.ordered_at + toIntervalSecond({refund:UInt32})), 0) AS refund,
                ifNull(sumIf(`ab-r`.refund_amount, `ab-r`.refund_key != '' AND ({refund:UInt32} = 0 OR `ab-r`.refunded_at >= `ab-o`.ordered_at + toIntervalSecond({refund:UInt32}))), 0) AS late,
                countIf(`ab-r`.refund_key != '' AND ({refund:UInt32} = 0 OR `ab-r`.refunded_at >= `ab-o`.ordered_at + toIntervalSecond({refund:UInt32}))) AS late_count,
                countIf(`ab-r`.refund_key = `ab-o`.order_key AND `ab-r`.refund_currency != {currency:String}) AS foreign_refunds
            FROM `ab-orders` AS `ab-o`
            LEFT JOIN `ab-refunds` AS `ab-r` ON `ab-r`.refund_key = `ab-o`.order_key
            GROUP BY `ab-o`.order_id
        ),
        `ab-buyers` AS (
            SELECT
                settled_buyer AS buyer_id,
                sumIf(settled_price, counted) AS buyer_gross,
                sumIf(refund, counted) AS buyer_refunds,
                least(buyer_gross - buyer_refunds, {cap:Int64}) AS buyer_net,
                buyer_gross - buyer_refunds > {cap:Int64} AS buyer_capped,
                countIf(counted AND (refund = 0 OR refund < settled_price)) AS buyer_orders,
                countIf(is_foreign) AS buyer_foreign,
                countIf(is_unpriced) AS buyer_unpriced,
                countIf(counted AND (foreign_refunds > 0 OR refund + late > settled_price)) AS buyer_overrefunded,
                sumIf(late_count, counted) AS buyer_late_count,
                sumIf(late, counted) AS buyer_late
            FROM `ab-settled`
            GROUP BY settled_buyer
        )
        SELECT
            `ab-e`.entry_variant AS variant_name,
            countIf(NOT `ab-e`.mixed) AS assigned,
            countIf(NOT `ab-e`.mixed AND `ab-e`.entered_at + toIntervalSecond({maturity:UInt32}) <= {as_of:DateTime64(3, 'UTC')}) AS participants,
            countIf(`ab-e`.mixed) AS mixed_count,
            countIf(`ab-b`.buyer_id = `ab-e`.subject_id) AS converted_count,
            sum(`ab-b`.buyer_gross) AS gross,
            sum(`ab-b`.buyer_refunds) AS refunded,
            sum(`ab-b`.buyer_net) AS net,
            sum(toFloat64(`ab-b`.buyer_net) * toFloat64(`ab-b`.buyer_net)) AS net_squares,
            sum(`ab-b`.buyer_orders) AS kept_orders,
            sum(toFloat64(`ab-b`.buyer_orders) * toFloat64(`ab-b`.buyer_orders)) AS order_squares,
            sum(toFloat64(`ab-b`.buyer_net) * toFloat64(`ab-b`.buyer_orders)) AS net_order_products,
            sum(`ab-b`.buyer_capped) AS capped,
            sum(`ab-b`.buyer_foreign) AS other_currencies,
            sum(`ab-b`.buyer_unpriced) AS without_amount,
            sum(`ab-b`.buyer_overrefunded) AS refunds_above_orders,
            sum(`ab-b`.buyer_late_count) AS late_refunds,
            sum(`ab-b`.buyer_late) AS late_refund_amount
        FROM `ab-entrants` AS `ab-e`
        LEFT JOIN `ab-buyers` AS `ab-b` ON `ab-b`.buyer_id = `ab-e`.subject_id
        GROUP BY variant_name
        SQL;

    public function __construct(
        private ClickHouseClient $client,
        private AnalyticsSchema $schema = new AnalyticsSchema(),
    ) {}

    /**
     * How many participants reached a goal.
     *
     * @param Duration $attributionWindow how long after the first exposure a conversion is still
     *     put down to the variant
     * @param ?DateTimeImmutable $asOf the report as it was at this moment; null is now. When events
     *     are delivered with a delay, take a moment before it: a window that has just closed may
     *     still lack its last conversions
     */
    public function conversions(
        Experiment $experiment,
        string $goal,
        Duration $attributionWindow,
        ?DateTimeImmutable $asOf = null,
    ): ConversionResults {
        $rows = $this->select(
            sprintf(self::CONVERSIONS, $this->entrants(), sprintf(self::HAPPENED, $this->schema->conversions)),
            $this->parameters($experiment, $goal, $attributionWindow, $asOf),
        );
        $variants = [];

        foreach ($this->variantsOf($experiment) as $variant) {
            $row = $rows[$variant] ?? [];
            $variants[$variant] = new VariantConversions(
                variant: $variant,
                assigned: (int) ($row['assigned'] ?? 0),
                participants: (int) ($row['participants'] ?? 0),
                converted: (int) ($row['converted_count'] ?? 0),
            );
        }

        return new ConversionResults(variants: $variants, mixed: $this->total($rows, 'mixed_count'));
    }

    /**
     * How much the participants brought, refunds taken off. A participant is
     * counted once the attribution and the refund windows have closed: a fresh
     * order may still come back, and every participant is given the same time.
     *
     * @param string $currency ISO 4217; orders in another one are counted apart
     * @param Duration $refundWindow how long after the order a refund is still taken off. Zero, or less
     *     than a second, counts no refunds: that is a preliminary sum, the results say so and give
     *     no verdict
     * @param ?int $capPerParticipant minor units; a larger net revenue of one participant is cut down to
     *     it, so that a single wholesale order does not decide the test. Fix it before the start
     * @param ?DateTimeImmutable $asOf see {@see conversions()}
     */
    public function revenue(
        Experiment $experiment,
        string $goal,
        string $currency,
        Duration $attributionWindow,
        Duration $refundWindow,
        ?int $capPerParticipant = null,
        ?DateTimeImmutable $asOf = null,
    ): RevenueResults {
        if ($capPerParticipant !== null && $capPerParticipant < 1) {
            throw new InvalidArgumentException(sprintf('Cap per participant must be at least 1, got %d', $capPerParticipant));
        }

        $refundSeconds = $this->seconds($refundWindow);
        $rows = $this->select(
            sprintf(self::REVENUE, $this->entrants(), sprintf(self::REACHED, $this->schema->conversions), $this->schema->conversions, $this->schema->refunds),
            [
                ...$this->parameters($experiment, $goal, $attributionWindow, $asOf),
                'currency' => $this->text($currency),
                'refund' => $refundSeconds,
                'maturity' => $this->seconds($attributionWindow) + $refundSeconds,
                'cap' => $capPerParticipant ?? PHP_INT_MAX,
            ],
        );
        $variants = [];

        foreach ($this->variantsOf($experiment) as $variant) {
            $row = $rows[$variant] ?? [];
            $variants[$variant] = new VariantRevenue(
                variant: $variant,
                assigned: (int) ($row['assigned'] ?? 0),
                participants: (int) ($row['participants'] ?? 0),
                converted: (int) ($row['converted_count'] ?? 0),
                gross: (int) ($row['gross'] ?? 0),
                refunds: (int) ($row['refunded'] ?? 0),
                net: (int) ($row['net'] ?? 0),
                netSquares: (float) ($row['net_squares'] ?? 0),
                orders: (int) ($row['kept_orders'] ?? 0),
                orderSquares: (float) ($row['order_squares'] ?? 0),
                netOrderProducts: (float) ($row['net_order_products'] ?? 0),
                capped: (int) ($row['capped'] ?? 0),
            );
        }

        return new RevenueResults(
            variants: $variants,
            mixed: $this->total($rows, 'mixed_count'),
            otherCurrencies: $this->total($rows, 'other_currencies'),
            withoutAmount: $this->total($rows, 'without_amount'),
            refundsAboveOrders: $this->total($rows, 'refunds_above_orders'),
            lateRefunds: $this->total($rows, 'late_refunds'),
            lateRefundAmount: $this->total($rows, 'late_refund_amount'),
            preliminary: $refundSeconds === 0,
        );
    }

    /**
     * The first is everyone, the second those of them who have reached the goal at any time.
     */
    private function entrants(): string
    {
        return implode(",\n", [
            sprintf(self::ENTRANTS, self::ENTRANTS_NAME, $this->schema->exposures, ''),
            sprintf(self::ENTRANTS, self::ACTIVE_NAME, $this->schema->exposures, sprintf(self::WITH_CONVERSION, $this->schema->conversions)),
        ]);
    }

    /**
     * @return array<string, string|int>
     */
    private function parameters(
        Experiment $experiment,
        string $goal,
        Duration $attributionWindow,
        ?DateTimeImmutable $asOf,
    ): array {
        $seconds = $this->seconds($attributionWindow);

        if ($seconds < 1) {
            throw new InvalidArgumentException('Attribution window must be at least one second');
        }

        return [
            'experiment' => $this->text($experiment->name),
            'allocation' => $this->text($experiment->allocationId),
            'goal' => $this->text($goal),
            'attribution' => $seconds,
            'as_of' => ($asOf ?? new DateTimeImmutable())->setTimezone(new DateTimeZone('UTC'))->format(self::TIME_FORMAT),
        ];
    }

    /**
     * A value of the type String as the server expects it, see {@see self::ESCAPES}.
     */
    private function text(string $value): string
    {
        return strtr($value, self::ESCAPES);
    }

    private function seconds(Duration $duration): int
    {
        return intdiv($duration->toMicros(), 1_000_000);
    }

    /**
     * A variant without a weight is given to nobody.
     *
     * @return list<string>
     */
    private function variantsOf(Experiment $experiment): array
    {
        return array_keys(array_filter($experiment->variants));
    }

    /**
     * @param array<string, string|int> $parameters
     *
     * @return array<string, array<string, int|float|string|null>> by variant
     */
    private function select(string $sql, array $parameters): array
    {
        /** @var JsonEachRow<array{variant_name: string, ...<string, int|float|string|null>}> $format */
        $format = new JsonEachRow();
        $rows = [];

        foreach ($this->client->selectWithParams($sql, $parameters, $format)->data as $row) {
            $rows[$row['variant_name']] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string, array<string, int|float|string|null>> $rows
     */
    private function total(array $rows, string $column): int
    {
        return array_sum(array_map(intval(...), array_column($rows, $column)));
    }
}
