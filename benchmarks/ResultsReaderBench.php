<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Benchmarks;

use DateTimeImmutable;
use Rasuvaeff\AbTesting\ClickHouse\ResultsReader;
use Rasuvaeff\AbTesting\ClickHouse\Tests\Support\FakeClient;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\Duration\Duration;
use Testo\Bench;

/**
 * What a report costs on our side: the query put together and the answer read. The
 * server is not here.
 */
final class ResultsReaderBench
{
    #[Bench(callables: ['revenue' => [self::class, 'revenue']], calls: 1_000, iterations: 10)]
    public static function conversions(): int
    {
        return self::reader()->conversions(self::experiment(), 'purchase', Duration::days(7), new DateTimeImmutable('@0'))->mixed;
    }

    public static function revenue(): int
    {
        return self::reader()->revenue(
            experiment: self::experiment(),
            goal: 'purchase',
            currency: 'EUR',
            attributionWindow: Duration::days(7),
            refundWindow: Duration::days(14),
            asOf: new DateTimeImmutable('@0'),
        )->mixed;
    }

    private static function reader(): ResultsReader
    {
        static $reader = null;

        return $reader ??= new ResultsReader(FakeClient::answering([
            ['variant_name' => 'control', 'assigned' => 10, 'participants' => 9, 'mixed_count' => 1],
            ['variant_name' => 'green', 'assigned' => 11, 'participants' => 10, 'mixed_count' => 0],
        ]));
    }

    private static function experiment(): Experiment
    {
        static $experiment = null;

        return $experiment ??= new Experiment('checkout', ['control' => 1, 'green' => 1], 'control');
    }
}
