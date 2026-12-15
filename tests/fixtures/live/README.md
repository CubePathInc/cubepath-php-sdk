# Live REST answers (smoke of 2026-12-15)

Answers the REST routes gave on the live API on 2026-12-15, next to the GraphQL answer for the
same call, for the routes where the SDK's GraphQL transport did not give the same output. Unlike
`../restshape/` (synthetic, synced from cubepath-graphql), these are real numbers of a test zone of
our own; the zone identifier and its domain are replaced by the made-up ones of `../restshape/`.
Edit nothing here by hand: a new capture replaces a whole directory.

`LiveParityTest` calls the SDK method with the REST query of `rest.request.json`, answers with
`graphql.response.json` and expects `rest.response.json` back, value by value and type by type
(`167.0` is not `167`), minus `domain`, `from` and `to`, which GraphQL does not return.

| Directory | What it shows |
|---|---|
| `cdn-metrics-cache/` | Only `HIT` and `MISS` count. The GraphQL answer is the one the server gave for the same window (44 rows: `MISS` 17, `HIT` 10, `''` 11, `ALWAYS-ONLINE` 3, `CLUSTER` 3); the other statuses are neither hits nor misses. |
| `cdn-metrics-latency/` | Percentiles rounded to 2 decimals as REST rounds them (`46.585` is `46.59`, `167` is `167.0`). |
| `cdn-metrics-latency-timeseries/` | The same per bucket; REST writes `timestamp` after the figures. |

The GraphQL latency answers are not a raw capture: they are the numbers of the SDK's output of
the same call, which passed the GraphQL percentiles through unchanged before this fix.
