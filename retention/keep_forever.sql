-- Template: the opposite of keep_for.sql. Rows already deleted do not come back.
ALTER TABLE {{table}} REMOVE TTL
