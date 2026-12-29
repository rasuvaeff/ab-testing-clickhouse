<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests;

use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use Psr\Log\NullLogger;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\ClickHouse\AnalyticsSchema;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\Event\ConversionValue;
use Rasuvaeff\AbTesting\Event\EventSerializer;
use Rasuvaeff\AbTesting\Tracking\LoggerTracker;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(AnalyticsSchema::class)]
final class AnalyticsSchemaTest
{
    /**
     * The exporter refuses a message without a column of its route, and a column
     * nobody fills would stay empty without a word.
     */
    public function hasTheFieldsOfTheEventsInTheirOrder(): void
    {
        $serializer = new EventSerializer();
        $abTesting = new AbTesting(
            experiments: new ConfigExperimentProvider([
                'checkout' => ['variants' => ['control' => 1, 'green' => 1], 'fallbackVariant' => 'control'],
            ]),
            tracker: new LoggerTracker(new NullLogger()),
        );
        $assignment = $abTesting->assign('checkout', 'user-1');
        $exposure = $abTesting->expose($assignment);
        $conversion = $abTesting->convert($assignment, 'purchase');
        $refund = $abTesting->refund('order-1', 'refund-1', new ConversionValue(1, 'EUR'), new DateTimeImmutable());

        Assert::notNull($exposure);
        Assert::notNull($conversion);
        Assert::same(array_keys($serializer->exposure($exposure)), AnalyticsSchema::EXPOSURE_COLUMNS);
        Assert::same(array_keys($serializer->conversion($conversion)), AnalyticsSchema::CONVERSION_COLUMNS);
        Assert::same(array_keys($serializer->refund($refund)), AnalyticsSchema::REFUND_COLUMNS);
    }

    /**
     * Every column of the constants is in the DDL, and the DDL has nothing but them
     * and the time of delivery.
     */
    #[DataProvider('migrationProvider')]
    public function matchesTheMigration(string $file, array $columns): void
    {
        $sql = (string) file_get_contents(__DIR__ . '/../migrations/' . $file);
        preg_match_all('/^    (\w+) +(?:UInt|Int|String|DateTime|LowCardinality|Nullable)/m', $sql, $matches);

        Assert::same($matches[1], [...$columns, 'ingested_at']);
    }

    public static function migrationProvider(): iterable
    {
        yield 'exposures' => ['0001_create_ab_exposures.sql', AnalyticsSchema::EXPOSURE_COLUMNS];
        yield 'conversions' => ['0002_create_ab_conversions.sql', AnalyticsSchema::CONVERSION_COLUMNS];
        yield 'refunds' => ['0003_create_ab_refunds.sql', AnalyticsSchema::REFUND_COLUMNS];
    }

    public function sendsEveryEventToItsTable(): void
    {
        Assert::same((new AnalyticsSchema())->routes(), [
            'ab.exposure.v1' => ['table' => 'ab_exposures', 'columns' => AnalyticsSchema::EXPOSURE_COLUMNS],
            'ab.conversion.v1' => ['table' => 'ab_conversions', 'columns' => AnalyticsSchema::CONVERSION_COLUMNS],
            'ab.refund.v1' => ['table' => 'ab_refunds', 'columns' => AnalyticsSchema::REFUND_COLUMNS],
        ]);
    }

    public function takesOtherNames(): void
    {
        $routes = (new AnalyticsSchema('shop.exposures', 'shop.conversions', 'shop.refunds'))->routes();

        Assert::same(array_column($routes, 'table'), ['shop.exposures', 'shop.conversions', 'shop.refunds']);
    }

    #[DataProvider('invalidProvider')]
    public function rejectsANameThatIsNotAnIdentifier(Closure $create): void
    {
        Expect::exception(InvalidArgumentException::class);

        $create('ab_events; DROP TABLE users');
    }

    public static function invalidProvider(): iterable
    {
        yield 'exposures' => [static fn(string $name): AnalyticsSchema => new AnalyticsSchema(exposures: $name)];
        yield 'conversions' => [static fn(string $name): AnalyticsSchema => new AnalyticsSchema(conversions: $name)];
        yield 'refunds' => [static fn(string $name): AnalyticsSchema => new AnalyticsSchema(refunds: $name)];
    }
}
