-- Template, applied by nobody but you: rows older than {{days}} days are deleted.
-- Run it for each of the three tables. Keep refunds at least as long as conversions,
-- and everything longer than the longest test with its attribution and refund windows.
ALTER TABLE {{table}} MODIFY TTL toDateTime(occurred_at) + INTERVAL {{days}} DAY
