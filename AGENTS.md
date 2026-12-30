# AGENTS.md — ab-testing-clickhouse

Guidance for AI agents working on this package. Read before changing code.

## What this is

ClickHouse side of the A/B testing family, namespace `Rasuvaeff\AbTesting\ClickHouse`:
`AnalyticsSchema` (names, columns and routes), `SchemaMigrations`, and `ResultsReader`,
which turns events into numbers per variant. Events come from `rasuvaeff/ab-testing`,
delivery is in `rasuvaeff/ab-testing-outbox` or a log collector, `verdict()` of
the results hands the numbers to `rasuvaeff/ab-testing-stats`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **A rule of the report is a test on a live server.** `ResultsReader` is SQL: unit tests
   see only what is sent. Every rule about who is counted has its case in
   `tests/Integration/ResultsReaderIntegrationTest.php`; change them together.
4. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

Integration tests need a server: `CLICKHOUSE_HOST`, `CLICKHOUSE_PORT`, `CLICKHOUSE_DB`,
`CLICKHOUSE_USER`, `CLICKHOUSE_PASSWORD`, then `composer test:integration`. Without
`CLICKHOUSE_HOST` they pass without checking anything.

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- `migrations/` is append-only: the checksum of an applied file is compared, and a
  changed one stops the deploy. One statement per file. `retention/` is never applied
  by the package: deleting events must not come with an upgrade. The checksum is taken
  with the names of the tables in the file, so a second `AnalyticsSchema` in one database
  needs its own `migrationsTable`.
- The columns are the fields of `EventSerializer`, in its order. A new field of the
  contract needs a migration, a constant in `AnalyticsSchema` and a new message type.
- No `FINAL` and no `SETTINGS` in the queries. `FINAL` is open to a `readonly = 1` user,
  and with the defaults of 24.8 it does put together the rows of one event from two
  partitions. But that depends on `do_not_merge_across_partitions_select_final`, a
  setting of the server or of a profile: the query cannot rely on it, and a
  `readonly = 1` user may not set it in a query. `FINAL` also keeps the row delivered
  last, and the report needs the earliest time. So the rows of one event are put
  together by `event_id` in the query itself.
- **The earliest time of an event wins, in both reports**: `REACHED` is the one place for
  conversions, the refunds follow it, exposures take `min`. It must not depend on the
  order of delivery, so `ingested_at` is never read. The time closes the sorting key of
  every table for the same reason: without it a merge keeps the row delivered last, and
  the report changes when the server merges.
- Text goes to the server through `text()`: a `String` parameter is read as escaped,
  a backslash sent as it is turns `paid\trial` into another goal, a tab or a line feed
  is refused.
- Names of the parts of a query are quoted and have a hyphen (`` `ab-orders` ``), which
  `AnalyticsSchema` refuses in a name of a table. A new part is named the same way.
- Every `ifNull` in the SQL is for `join_use_nulls = 1`. The integration tests read
  every report twice, the second time with that setting and `readonly = 1`.
- What is kept per subject is numbers. Check memory after a change of `ENTRANTS`:
  there may be millions of them.
- The integration tests drop their tables. Never point them at a database in use.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- **Validation patterns anchor with `\z`, never `$`.** In PCRE `$` also matches
  immediately before a trailing newline, so `/^…$/` silently accepts one `\n` —
  the value the whitelist was supposed to reject then travels on as if it were
  clean. `/D` does the same job. Cover it with a data-provider case carrying
  `"value\n"`, or the regression comes back unnoticed.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI workflows are SHA-pinned.** Every `uses:` in `.github/workflows/*.yml`
  references a 40-char commit SHA with a `# vN` trailing comment
  (e.g. `actions/checkout@<sha> # v4`). Never revert to floating `@vN` tags.
  Updates go through Dependabot, which bumps the SHA and preserves the comment.
  Workflows also carry `permissions: { contents: read }` at workflow level and
  `persist-credentials: false` on every `actions/checkout` step. Verify with
  `zizmor --persona=auditor .github/` — must report no `unpinned-uses`,
  `excessive-permissions`, or `artipacked` findings.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit), and
  `examples/`, `llms.txt` and `resources/skills/` if usage changed; update
  `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
