CREATE TABLE IF NOT EXISTS {{conversions}}
(
    v                 UInt8,
    event_id          String,
    occurred_at       DateTime64(3, 'UTC'),
    experiment        LowCardinality(String),
    variant           LowCardinality(String),
    subject_id        String,
    goal              LowCardinality(String),
    decision_reason   LowCardinality(String),
    assignment_source LowCardinality(String),
    allocation_id     LowCardinality(String),
    exposure_event_id String,
    conversion_key    String,
    -- NULL is a conversion without an amount. That is not zero.
    value_minor       Nullable(Int64),
    currency          LowCardinality(String),
    environment       LowCardinality(String),
    dimensions        String,
    ingested_at       DateTime('UTC') DEFAULT now()
)
ENGINE = ReplacingMergeTree(ingested_at)
PARTITION BY toYYYYMM(occurred_at)
-- No allocation here: an order reported again after a change of weights has the
-- same event id and another allocation, and must still collapse. The time closes
-- the key: reported again with another time, the order keeps both rows, and the
-- report takes the first, whatever was delivered last.
ORDER BY (experiment, goal, event_id, occurred_at)
