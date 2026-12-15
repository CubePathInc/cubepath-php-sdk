# Live REST answers (smoke of 2026-12-15)

Answers the REST routes gave on the live API on 2026-12-15, next to the GraphQL answer for the
same call, for the routes where the SDK's GraphQL transport did not give the same output (and the
ranking by reason, whose labels the server now resolves instead of the SDK). Unlike
`../restshape/` (synthetic, synced from cubepath-graphql), these are real numbers of a test zone of
our own; the zone identifier and its domain are replaced by the made-up ones of `../restshape/`.
Edit nothing here by hand: a new capture replaces a whole directory.

`LiveParityTest` calls the SDK method with the REST query of `rest.request.json`, answers with
`graphql.response.json` and expects `rest.response.json` back, value by value and type by type
(`167.0` is not `167`), minus `domain`, `from` and `to`, which GraphQL does not return (and
`retention_days` and `visitor_data_visible` for the security rankings).

| Directory | What it shows |
|---|---|
| `cdn-metrics-cache/` | Only `HIT` and `MISS` count. The GraphQL answer is the one the server gave for the same window (44 rows: `MISS` 17, `HIT` 10, `''` 11, `ALWAYS-ONLINE` 3, `CLUSTER` 3); the other statuses are neither hits nor misses. |
| `cdn-metrics-latency/` | Percentiles rounded to 2 decimals as REST rounds them (`46.585` is `46.59`, `167` is `167.0`). |
| `cdn-metrics-latency-timeseries/` | The same per bucket; REST writes `timestamp` after the figures. |
| `cdn-metrics-pops/` | `cache_hit_pct` is a float as REST gave it (`28.0`), also when the server writes a whole `28`. |
| `cdn-metrics-top-uncached-urls/` | The same for `hit_rate` (`0.0` in 19 of the 20 rows, `76.3` in the other). |
| `cdn-security-analytics-rule/` | The label of the ranking by rule is the name of the rule: the protections of the platform (`bf_js` is `Bot protection: browser signals`, 7 of the 8 rows) and `allow_methods`, which has none and keeps the key. |
| `cdn-security-analytics-reason/` | The label of the ranking by reason is the sentence of the reasons that have one (`bot_js_score`, `bot_no_score`, `bot_ja4_mismatch`), the key for the rest. |

The GraphQL latency, PoP and uncached URL answers are not a raw capture: they are the numbers of
the SDK's output of the same call, which passed those GraphQL fields through unchanged before
the fixes, so the values and their JSON type (`28`, `167`) are the ones the server sent.

Neither are the GraphQL answers of the security rankings: the smoke ran before the server had
`displayLabel` and `resolvedRule` (cubepath-graphql, branch `cdnlogs-rule-labels`). They are the
rows of the same call as that contract answers them: `key`, the counters, `label` the key (as the
server gave it), `displayLabel` the label REST gave, and by rule `resolvedRule` the rule of the key
(`system` with the name of the protection, `system` without a name for `allow_methods`).
So only the REST side of these two is live: they check that the SDK takes the label from
`displayLabel` and keeps the rest of the row as REST had it, not that the server's
`displayLabel` is the label REST gives. That is tested in cubepath-graphql and by the live
smoke against the deployed API.
