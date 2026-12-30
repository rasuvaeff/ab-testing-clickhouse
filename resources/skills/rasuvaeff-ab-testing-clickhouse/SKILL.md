---
name: rasuvaeff-ab-testing-clickhouse
description: >-
  Store A/B testing events in ClickHouse and read the numbers of a test with
  rasuvaeff/ab-testing-clickhouse — AnalyticsSchema, SchemaMigrations, ResultsReader. Use
  when creating the tables, routing ab.exposure.v1, ab.conversion.v1 and ab.refund.v1,
  building a report of conversions or net revenue per variant, or explaining why
  participants, orders or refunds are missing from it, in a project that has this package.
---

# rasuvaeff/ab-testing-clickhouse

| Need | Use |
|---|---|
| Create the tables | `(new SchemaMigrations($client, $schema))->apply()` on deploy |
| Route messages of the outbox | `new MapClickHouseMessageRouter($schema->routes())` |
| Conversions per variant | `ResultsReader::conversions()` |
| Net revenue per variant | `ResultsReader::revenue()` |
| Has a variant won | `verdict($plan, $metric)` of the results, not a comparison of the numbers by eye |

Do not write your own SQL over the tables for a report: duplicates, open windows and
refunds are easy to miss, and the reader handles them.

## Check on every change

1. **Windows and the cap are fixed before the start** and stored with the test. Changed
   after a look, they void the error level.
2. **`assigned` goes to the check of the split, `participants` to the comparison.**
3. **Not sound amounts give no verdict**: when `isSound()` is false, find the cause first.
   A sum read with `refundWindow: Duration::zero()` gives none either: it has
   `preliminary === true` and is for watching. Show `$report->problems` next to the reason.
4. **The definition of the experiment is the one the test ran with.** After a change of
   weights, salt or targeting the numbers start from zero.
5. **The plan is stored when the test starts**, with the weights of that moment and without
   variants of weight 0. Do not build it from the current definition at every look.
6. **`asOf` is earlier than now by the delay of delivery.**
7. **The same order reported again keeps its first time.** Pass `occurredAt` of the order
   to `convert()` when you report it again: without it the call takes the current time,
   and the report counts the earliest one.

## Numbers are lower than expected

| Symptom | Cause |
|---|---|
| Everything is zero | Another allocation: weights, salt or targeting have changed. Compare `allocation_id` in `ab_exposures` with `$experiment->allocationId` |
| `assigned` is there, `participants` is small | Windows are still open. For revenue it is attribution plus refunds |
| Exposures in the table, not in the report | `decision_reason` is a fallback or `forced`, or the first exposure is `carried_over` |
| Many `mixed` | One person has two ids or variants: no store of assignments, or the id changes on sign-in |
| Orders, but no revenue | `withoutAmount` or `otherCurrencies` is not zero |
| Refunds not taken off | `lateRefunds`, or the refund has another order number than the conversion, or `refundWindow` is zero (`preliminary`) |
| `NoDecisionYet` with `DataProblem` on clean amounts | `$report->problems` has `PreliminaryAmounts`: read the revenue with the real refund window |
| The second set of tables is not created | It shares the migrations table with the first: give `SchemaMigrations` its own `migrationsTable` |

```sql
SELECT decision_reason, assignment_source, allocation_id, uniqExact(subject_id)
FROM ab_exposures WHERE experiment = 'checkout' GROUP BY ALL
```
