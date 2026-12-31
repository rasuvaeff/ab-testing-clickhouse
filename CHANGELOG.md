# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 0.2.0 — 2026-12-31

- Needs `rasuvaeff/ab-testing` 0.2 and `rasuvaeff/ab-testing-stats` 0.2: a plan may name
  goals where fewer is better, such as an error or an unsubscription, in `lowerIsBetter`.
  Nothing changes in the tables.

## 0.1.0 — 2026-12-30

- First version: tables for exposures, conversions and refunds, routes for delivery,
  and `ResultsReader` with participants, conversions, net revenue per variant and a verdict.
- An event reported again with another time counts at its earliest time in both reports;
  the time is part of the sorting key of the tables, so a merge does not change a report.
- `RevenueResults::$preliminary`: a sum read without a refund window gives no verdict.
- A goal may be any text; names of tables may be any identifier.
