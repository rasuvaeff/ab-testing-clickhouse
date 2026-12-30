# Examples

| Script | Shows | Needs server? |
|---|---|---|
| `verdict.php` | The whole way: a plan made before the start, tables, events through a queue, the numbers of a test, the verdict of `rasuvaeff/ab-testing-stats`, and a preliminary sum that gives none | Yes, ClickHouse |

Run from the package root after `composer install`:

```bash
docker run -d --name ab-clickhouse -p 8123:8123 -e CLICKHOUSE_PASSWORD=secret clickhouse/clickhouse-server:24.8
docker run --rm --network host -v "$PWD":/app -w /app \
  -e CLICKHOUSE_HOST=127.0.0.1 -e CLICKHOUSE_PASSWORD=secret \
  composer:2 php examples/verdict.php
```

| Variable | Default |
|---|---|
| `CLICKHOUSE_HOST` | none: the script says so and stops |
| `CLICKHOUSE_PORT` | `8123` |
| `CLICKHOUSE_DB` | `default` |
| `CLICKHOUSE_USER` | `default` |
| `CLICKHOUSE_PASSWORD` | empty |

The script creates tables that start with `ab_example_` and drops them at the end.
