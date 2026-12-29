CREATE TABLE IF NOT EXISTS {{refunds}}
(
    v              UInt8,
    event_id       String,
    occurred_at    DateTime64(3, 'UTC'),
    conversion_key String,
    value_minor    Int64,
    currency       LowCardinality(String),
    ingested_at    DateTime('UTC') DEFAULT now()
)
ENGINE = ReplacingMergeTree(ingested_at)
PARTITION BY toYYYYMM(occurred_at)
ORDER BY (conversion_key, event_id)
