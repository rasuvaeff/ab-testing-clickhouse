<?php

declare(strict_types=1);

namespace Rasuvaeff\AbTesting\ClickHouse\Tests\Support;

use Closure;
use LogicException;
use Psr\Http\Message\StreamInterface;
use SimPod\ClickHouseClient\Client\ClickHouseClient;
use SimPod\ClickHouseClient\Format\Format;
use SimPod\ClickHouseClient\Output\Output;
use SimPod\ClickHouseClient\Schema\Table;

/**
 * Remembers what it is asked; every select is answered by the closure.
 */
final class FakeClient implements ClickHouseClient
{
    /** @var list<string> */
    public array $executed = [];

    /** @var list<string> */
    public array $inserted = [];

    /** @var array<string, mixed> */
    public array $params = [];

    public string $sql = '';

    /**
     * @param Closure(string, array<string, mixed>, Format<Output<mixed>>): Output<mixed> $answer
     */
    public function __construct(private readonly Closure $answer) {}

    /**
     * @param list<array<string, mixed>> $rows
     */
    public static function answering(array $rows): self
    {
        $json = implode("\n", array_map(static fn(array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $rows));

        return new self(static fn(string $sql, array $params, Format $format): Output => $format::output($json));
    }

    #[\Override]
    public function executeQuery(string $query, array $settings = []): void
    {
        $this->executed[] = $query;
    }

    #[\Override]
    public function select(string $query, Format $outputFormat, array $settings = []): Output
    {
        return ($this->answer)($query, [], $outputFormat);
    }

    #[\Override]
    public function selectWithParams(string $query, array $params, Format $outputFormat, array $settings = []): Output
    {
        $this->sql = $query;
        $this->params = $params;

        return ($this->answer)($query, $params, $outputFormat);
    }

    #[\Override]
    public function insert(Table|string $table, array $values, ?array $columns = null, array $settings = []): void
    {
        $this->inserted[] = (string) $table;
    }

    #[\Override]
    public function executeQueryWithParams(string $query, array $params, array $settings = []): void
    {
        throw new LogicException('Not expected');
    }

    #[\Override]
    public function insertWithFormat(Table|string $table, Format $inputFormat, string $data, array $settings = []): void
    {
        throw new LogicException('Not expected');
    }

    #[\Override]
    public function insertPayload(
        Table|string $table,
        Format $inputFormat,
        StreamInterface $payload,
        array $columns = [],
        array $settings = [],
    ): void {
        throw new LogicException('Not expected');
    }
}
