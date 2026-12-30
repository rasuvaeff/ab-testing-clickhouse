CREATE TABLE IF NOT EXISTS {{exposures}}
(
    v                 UInt8,
    event_id          String,
    -- Time of the event, not of its delivery.
    occurred_at       DateTime64(3, 'UTC'),
    experiment        LowCardinality(String),
    variant           LowCardinality(String),
    subject_id        String,
    decision_reason   LowCardinality(String),
    assignment_source LowCardinality(String),
    allocation_id     LowCardinality(String),
    variant_weight    UInt32,
    total_weight      UInt32,
    environment       LowCardinality(String),
    dimensions        String,
    ingested_at       DateTime('UTC') DEFAULT now()
)
ENGINE = ReplacingMergeTree(ingested_at)
PARTITION BY toYYYYMM(occurred_at)
-- The time closes the key: a merge puts together rows that are equal, and an event
-- reported again with another time keeps both, so that the report can take the first.
ORDER BY (experiment, allocation_id, event_id, occurred_at)
