<?php

namespace Cubepath\GraphQL;

use Cubepath\APIError;
use Cubepath\CubepathClient;

/**
 * Queries of the public GraphQL API for the routes the SDK used to read over REST, and the
 * translation of each answer back to the shape the REST route had.
 *
 * Every method sends exactly one GraphQL request (the delivery history also reads the bucket
 * list to name the buckets) and never falls back to REST. The fields REST derived from the
 * database or from other routes and GraphQL does not carry are left out or computed here; the
 * list is in the README, section "GraphQL transport".
 */
final class RestShape
{
    /**
     * The CDN analytics routes. op/field/sel are the operation, the root field and the selection;
     * limit and interval say which optional variables the field takes; filter is false for the
     * fields that take no CdnFilter.
     */
    private const CDN = [
        'summary' => ['CdnMetricsSummary', 'cdnSummary', 'totalRequests totalBandwidth cacheHitRate errorRate cacheHits cacheMisses cacheHitBytes cacheMissBytes cacheByteHitRate error4xxRate error5xxRate from to previous { from to totalRequests totalBandwidth cacheHitRate errorRate } delta { totalRequestsPct totalBandwidthPct cacheHitRatePp errorRatePp }'],
        'requests' => ['CdnMetricsRequests', 'cdnRequests', 'ts value'],
        'bandwidth-time' => ['CdnMetricsBandwidthTime', 'cdnBandwidth', 'ts value'],
        'bandwidth-region' => ['CdnMetricsBandwidthRegion', 'cdnBandwidthByRegion', 'region bandwidth requests'],
        'cache' => ['CdnMetricsCache', 'cdnCache', 'ts cacheStatus requests bytes'],
        'status-codes' => ['CdnMetricsStatusCodes', 'cdnStatusCodes', 'status2xx status3xx status4xx status5xx blocked'],
        'status-series' => ['CdnMetricsStatusSeries', 'cdnStatusSeries', 'ts status2xx status3xx status4xx status5xx blocked'],
        'top-urls' => ['CdnMetricsTopUrls', 'cdnTopUrls', 'url requests bandwidth'],
        'top-countries' => ['CdnMetricsTopCountries', 'cdnTopCountries', 'country requests bandwidth'],
        'top-asn' => ['CdnMetricsTopAsn', 'cdnTopAsns', 'asn organization requests bandwidth'],
        'top-user-agents' => ['CdnMetricsTopUserAgents', 'cdnTopUserAgents', 'userAgent requests'],
        'top-ja4' => ['CdnMetricsTopJa4', 'cdnTopJa4', 'ja4 requests userAgent'],
        'top-ips' => ['CdnMetricsTopIps', 'cdnTopIps', 'clientIp requests bandwidth blockedRequests country asn organization'],
        'top-referers' => ['CdnMetricsTopReferers', 'cdnTopReferers', 'referer requests bandwidth'],
        'top-cached-urls' => ['CdnMetricsTopCachedUrls', 'cdnTopCachedUrls', 'url requests bandwidth totalRequests hitRate'],
        'top-uncached-urls' => ['CdnMetricsTopUncachedUrls', 'cdnTopUncachedUrls', 'url requests bandwidth totalRequests hitRate'],
        'blocked' => ['CdnMetricsBlocked', 'cdnBlocked', 'reason requests'],
        'pops' => ['CdnMetricsPops', 'cdnPops', 'pop requests bandwidth cacheHitPct'],
        'file-extensions' => ['CdnMetricsFileExtensions', 'cdnFileExtensions', 'extension requests bandwidth'],
        'latency' => ['CdnMetricsLatency', 'cdnLatency', 'total { samples p50 p95 p99 } hit { samples p50 p95 p99 } miss { samples p50 p95 p99 }'],
        'latency-timeseries' => ['CdnMetricsLatencyTimeseries', 'cdnLatencySeries', 'ts samples p50 p95 p99'],
        'origin' => ['CdnMetricsOrigin', 'cdnOriginSummary', 'originRequests answered failed status2xx status3xx status4xx status5xx bytesRead p50Ms p95Ms p99Ms totalP95Ms edgeIncluded edgeRequests edgeBytes'],
        'origin-servers' => ['CdnMetricsOriginServers', 'cdnOriginServers', 'server originRequests answered failed status4xx status5xx bytesRead p50Ms p95Ms totalP95Ms lastSeenMs'],
        'origin-timeseries' => ['CdnMetricsOriginTimeseries', 'cdnOriginSeries', 'ts originRequests answered failed status5xx p50Ms p95Ms p99Ms'],
    ];

    /** Fields that take intervalSeconds. */
    private const WITH_INTERVAL = ['requests', 'bandwidth-time', 'cache', 'status-series', 'latency-timeseries', 'origin-timeseries'];

    /** Fields that take limit. */
    private const WITH_LIMIT = ['top-urls', 'top-countries', 'top-asn', 'top-user-agents', 'top-ja4', 'top-ips', 'top-referers', 'top-cached-urls', 'top-uncached-urls', 'file-extensions', 'origin-servers'];

    /** Fields that take no CdnFilter (the origin log has no visitor dimension). */
    private const NO_FILTER = ['origin', 'origin-servers', 'origin-timeseries'];

    /**
     * The filters a route leaves out because they are its own breakdown (the REST routes called
     * metrics_context with omit=...): filtering top-countries by country would hide the others.
     */
    private const OWN_FILTERS = [
        'top-countries' => ['country'],
        'top-asn' => ['asn'],
        'top-cached-urls' => ['cache_status'],
        'top-uncached-urls' => ['cache_status'],
        'status-codes' => ['status', 'status_range'],
        'status-series' => ['status', 'status_range'],
        'blocked' => ['status', 'status_range', 'cache_status'],
    ];

    /** Readable labels of the block reasons of the edge that have one. */
    private const REASON_LABELS = [
        'rep_firehol' => 'Listed by FireHOL level1',
        'bot_js_score' => 'Browser signals scored low',
        'bot_ja4_mismatch' => 'Browser fingerprint does not match its User-Agent',
        'bot_no_score' => 'No browser signals after several pages',
    ];

    private const WAF_QUERY = 'query CdnMetricsWaf($zoneUuid: ID!, $minutes: Int!) { '
        . 'summary: cdnWafSummary(zoneUuid: $zoneUuid, minutes: $minutes) { evaluated flagged wouldBlock blocked skipped ruleset notes } '
        . 'rules: cdnWafRules(zoneUuid: $zoneUuid, minutes: $minutes, limit: 20) { ruleId category description hits } '
        . 'paths: cdnWafPaths(zoneUuid: $zoneUuid, minutes: $minutes, limit: 20) { path hits } '
        . 'countries: cdnWafCountries(zoneUuid: $zoneUuid, minutes: $minutes, limit: 20) { country hits } }';

    private const WAF_EVENTS_QUERY = 'query CdnMetricsWafEvents($zoneUuid: ID!, $minutes: Int!, $limit: Int!, $minScore: Int!) { '
        . 'cdnWafEvents(zoneUuid: $zoneUuid, minutes: $minutes, limit: $limit, minScore: $minScore) { '
        . 'timestampMs host method path status country asn clientIp score wouldBlock ruleIds ruleset requestId pop } }';

    private const DDOS_INTERVALS = ['10s' => 'S10', '30s' => 'S30', '1m' => 'M1', '5m' => 'M5', '15m' => 'M15', '1h' => 'H1'];

    // --- CDN analytics -------------------------------------------------------------------------

    /**
     * One CDN metric of a zone as the JSON text GET /cdn/zones/{uuid}/metrics/{type} returned.
     *
     * @throws APIError
     */
    public static function cdnMetrics(CubepathClient $client, string $zoneUUID, string $metricType, ?array $params): string
    {
        $params = $params ?? [];
        $minutes = !empty($params['minutes']) ? (int) $params['minutes'] : 60;

        if ($metricType === 'waf') {
            $data = $client->graphql(self::WAF_QUERY, ['zoneUuid' => $zoneUUID, 'minutes' => $minutes]);
            return self::json(self::shapeWaf($data, $zoneUUID, $minutes));
        }
        if ($metricType === 'waf/events') {
            $variables = [
                'zoneUuid' => $zoneUUID,
                'minutes' => $minutes,
                'limit' => !empty($params['limit']) ? (int) $params['limit'] : 50,
                'minScore' => !empty($params['min_score']) ? (int) $params['min_score'] : 0,
            ];
            $data = $client->graphql(self::WAF_EVENTS_QUERY, $variables);
            return self::json(self::shapeWafEvents($data));
        }

        $key = $metricType;
        if ($metricType === 'bandwidth') {
            $key = (($params['group_by'] ?? 'time') === 'region') ? 'bandwidth-region' : 'bandwidth-time';
        }
        if (!isset(self::CDN[$key])) {
            throw new APIError(400, "Unknown CDN metric type \"{$metricType}\"");
        }
        [$operation, $field, $selection] = self::CDN[$key];

        $declared = ['$zoneUuid: ID!', '$minutes: Int!'];
        $args = ['zoneUuid: $zoneUuid', 'minutes: $minutes'];
        $variables = ['zoneUuid' => $zoneUUID, 'minutes' => $minutes];
        $add = function (string $name, string $type, $value) use (&$declared, &$args, &$variables): void {
            $declared[] = "\${$name}: {$type}";
            $args[] = "{$name}: \${$name}";
            $variables[$name] = $value;
        };
        if (in_array($key, self::WITH_INTERVAL, true) && !empty($params['interval_seconds'])) {
            $add('intervalSeconds', 'Int!', (int) $params['interval_seconds']);
        }
        if (in_array($key, self::WITH_LIMIT, true) && !empty($params['limit'])) {
            $add('limit', 'Int!', (int) $params['limit']);
        }
        if ($key === 'summary' && !empty($params['compare'])) {
            $add('compare', 'CdnCompare', strtoupper((string) $params['compare']));
        }
        if (!in_array($key, self::NO_FILTER, true)) {
            $filter = self::cdnFilter($params, self::OWN_FILTERS[$key] ?? []);
            if (!empty($filter)) {
                $add('filter', 'CdnFilter', $filter);
            }
        }

        $query = "query {$operation}(" . implode(', ', $declared) . ") { {$field}(" . implode(', ', $args) . ") { {$selection} } }";
        $data = $client->graphql($query, $variables);

        return self::json(self::shapeCdn($key, $data[$field] ?? null, $zoneUUID, $minutes, $params));
    }

    /**
     * The REST filter parameters as a CdnFilter. country, asn and status take a comma separated
     * list; the filters named in $omit are left out.
     *
     * @param string[] $omit
     * @throws APIError 400 when asn or status holds something that is not an integer
     */
    private static function cdnFilter(array $params, array $omit = []): array
    {
        $given = function (string $name) use ($params, $omit): ?string {
            if (in_array($name, $omit, true) || !isset($params[$name])) {
                return null;
            }
            $value = trim((string) $params[$name]);
            return $value === '' ? null : $value;
        };
        $csv = function (string $value): array {
            return array_values(array_filter(array_map('trim', explode(',', $value)), function ($v) {
                return $v !== '';
            }));
        };
        $integers = function (string $name, string $value) use ($csv): array {
            $out = [];
            foreach ($csv($value) as $item) {
                if (!preg_match('/^[+-]?\d+$/', $item)) {
                    throw new APIError(400, "{$name} filter must be a CSV of integers");
                }
                $out[] = (int) $item;
            }
            return $out;
        };

        $filter = [];
        if (($v = $given('country')) !== null) {
            $countries = array_map('strtoupper', $csv($v));
            if ($countries) {
                $filter['countries'] = $countries;
            }
        }
        if (($v = $given('asn')) !== null) {
            $asns = $integers('asn', $v);
            if ($asns) {
                $filter['asns'] = $asns;
            }
        }
        // An explicit status wins over status_range, as in the REST route.
        if (($v = $given('status')) !== null) {
            $statuses = $integers('status', $v);
            if ($statuses) {
                $filter['statuses'] = $statuses;
            }
        } elseif (($v = $given('status_range')) !== null) {
            if (!preg_match('/^([1-5])xx$/i', $v, $m)) {
                throw new \InvalidArgumentException('status_range must be a class such as "5xx"');
            }
            $filter['statusRange'] = ['min' => (int) $m[1] * 100, 'max' => ((int) $m[1] + 1) * 100];
        }
        if (($v = $given('cache_status')) !== null) {
            $filter['cacheStatus'] = strtoupper($v);
        }
        if (($v = $given('device_type')) !== null) {
            $filter['deviceType'] = strtoupper($v);
        }
        if (!empty($params['path_prefix']) && !in_array('path_prefix', $omit, true)) {
            $filter['pathPrefix'] = (string) $params['path_prefix'];
        }
        return $filter;
    }

    /** @param mixed $d */
    private static function shapeCdn(string $key, $d, string $zone, int $minutes, array $params): array
    {
        $head = ['zone_uuid' => $zone, 'period_minutes' => $minutes];
        $rows = is_array($d) ? $d : [];

        switch ($key) {
            case 'summary':
                $previous = null;
                if (!empty($d['previous'])) {
                    $p = $d['previous'];
                    $previous = [
                        'from' => self::rfc($p['from']),
                        'to' => self::rfc($p['to']),
                        'total_requests' => $p['totalRequests'],
                        'total_bandwidth' => $p['totalBandwidth'],
                        'cache_hit_rate' => $p['cacheHitRate'],
                        'error_rate' => $p['errorRate'],
                    ];
                }
                $delta = null;
                if (!empty($d['delta'])) {
                    $x = $d['delta'];
                    $delta = [
                        'total_requests_pct' => $x['totalRequestsPct'],
                        'total_bandwidth_pct' => $x['totalBandwidthPct'],
                        'cache_hit_rate_pp' => $x['cacheHitRatePp'],
                        'error_rate_pp' => $x['errorRatePp'],
                    ];
                }
                return $head + [
                    'from' => self::rfc($d['from']),
                    'to' => self::rfc($d['to']),
                    'total_requests' => $d['totalRequests'],
                    'total_bandwidth' => $d['totalBandwidth'],
                    'cache_hit_rate' => $d['cacheHitRate'],
                    'error_rate' => $d['errorRate'],
                    'cache_hits' => $d['cacheHits'],
                    'cache_misses' => $d['cacheMisses'],
                    'cache_hit_bytes' => $d['cacheHitBytes'],
                    'cache_miss_bytes' => $d['cacheMissBytes'],
                    'cache_byte_hit_rate' => $d['cacheByteHitRate'],
                    'error_4xx_rate' => $d['error4xxRate'],
                    'error_5xx_rate' => $d['error5xxRate'],
                    'previous' => $previous,
                    'delta' => $delta,
                ];

            case 'requests':
            case 'bandwidth-time':
                $out = $head + ['interval_seconds' => self::interval($params)];
                if ($key === 'bandwidth-time') {
                    $out['group_by'] = 'time';
                }
                return $out + ['data' => self::map($rows, function ($r) {
                    return ['timestamp' => self::ts($r['ts']), 'value' => $r['value']];
                })];

            case 'bandwidth-region':
                return $head + ['group_by' => 'region', 'data' => self::map($rows, function ($r) {
                    return ['region' => $r['region'], 'bandwidth' => $r['bandwidth'], 'requests' => $r['requests']];
                })];

            case 'cache':
                return self::shapeCache($rows);

            case 'status-codes':
                return $head + [
                    'status_2xx' => $d['status2xx'],
                    'status_3xx' => $d['status3xx'],
                    'status_4xx' => $d['status4xx'],
                    'status_5xx' => $d['status5xx'],
                    'blocked' => $d['blocked'],
                ];

            case 'status-series':
                return $head + ['interval_seconds' => self::interval($params), 'data' => self::map($rows, function ($r) {
                    return [
                        'timestamp' => self::ts($r['ts']),
                        'status_2xx' => $r['status2xx'],
                        'status_3xx' => $r['status3xx'],
                        'status_4xx' => $r['status4xx'],
                        'status_5xx' => $r['status5xx'],
                        'blocked' => $r['blocked'],
                    ];
                })];

            case 'top-urls':
                return $head + ['data' => self::map($rows, function ($r) {
                    return ['url' => $r['url'], 'requests' => $r['requests'], 'bandwidth' => $r['bandwidth']];
                })];

            case 'top-countries':
                return $head + ['data' => self::map($rows, function ($r) {
                    return [
                        'country_code' => $r['country'],
                        // The REST route put the code in both keys.
                        'country_name' => $r['country'],
                        'requests' => $r['requests'],
                        'bandwidth' => $r['bandwidth'],
                    ];
                })];

            case 'top-asn':
                return $head + ['data' => self::map($rows, function ($r) {
                    $name = (string) $r['organization'];
                    return [
                        'asn' => $r['asn'],
                        'asn_name' => $name !== '' ? $name : 'AS' . $r['asn'],
                        'requests' => $r['requests'],
                        'bandwidth' => $r['bandwidth'],
                    ];
                })];

            case 'top-user-agents':
                return $head + ['data' => self::map($rows, function ($r) {
                    return ['user_agent' => $r['userAgent'], 'requests' => $r['requests']];
                })];

            case 'top-ja4':
                return $head + ['data' => self::map($rows, function ($r) {
                    return ['ja4' => $r['ja4'], 'requests' => $r['requests'], 'user_agent_sample' => $r['userAgent']];
                })];

            case 'top-ips':
                return $head + ['data' => self::map($rows, function ($r) {
                    return [
                        'client_ip' => $r['clientIp'],
                        'requests' => $r['requests'],
                        'bandwidth' => $r['bandwidth'],
                        'blocked_requests' => $r['blockedRequests'],
                        'country_code' => $r['country'],
                        'asn' => $r['asn'],
                        'asn_name' => $r['organization'],
                    ];
                })];

            case 'top-referers':
                return $head + ['data' => self::map($rows, function ($r) {
                    return ['referer_host' => $r['referer'], 'requests' => $r['requests'], 'bandwidth' => $r['bandwidth']];
                })];

            case 'top-cached-urls':
            case 'top-uncached-urls':
                return $head + ['data' => self::map($rows, function ($r) {
                    return [
                        'url' => $r['url'],
                        'requests' => $r['requests'],
                        'bandwidth' => $r['bandwidth'],
                        'total_requests' => $r['totalRequests'],
                        'hit_rate' => $r['hitRate'],
                    ];
                })];

            case 'blocked':
                return $head + ['data' => self::map($rows, function ($r) {
                    return ['reason' => $r['reason'], 'requests' => $r['requests']];
                })];

            case 'pops':
                return $head + ['data' => self::map($rows, function ($r) {
                    return ['pop' => $r['pop'], 'requests' => $r['requests'], 'bandwidth' => $r['bandwidth'], 'cache_hit_pct' => $r['cacheHitPct']];
                })];

            case 'file-extensions':
                return ['data' => self::map($rows, function ($r) {
                    return ['extension' => $r['extension'], 'requests' => $r['requests'], 'bandwidth' => $r['bandwidth']];
                })];

            case 'latency':
                return $head + ['ttfb' => [
                    'total' => self::latencyStats($d['total']),
                    'hit' => self::latencyStats($d['hit']),
                    'miss' => self::latencyStats($d['miss']),
                ]];

            case 'latency-timeseries':
                // The REST route wrote the timestamp after the figures of the bucket.
                return $head + ['interval_seconds' => self::interval($params), 'data' => self::map($rows, function ($r) {
                    return self::latencyStats($r) + ['timestamp' => self::ts($r['ts'])];
                })];

            case 'origin':
                return $head + self::shapeOrigin($d);

            case 'origin-servers':
                $total = 0;
                foreach ($rows as $r) {
                    $total += $r['originRequests'];
                }
                return $head + ['data' => self::map($rows, function ($r) use ($total) {
                    $n = $r['originRequests'];
                    return [
                        'server' => $r['server'],
                        'origin_uuid' => null,
                        'origin_name' => null,
                        'enabled' => null,
                        'is_backup' => null,
                        'priority' => null,
                        'weight' => null,
                        'health_status' => null,
                        'health_detail' => null,
                        'health_changed_at' => null,
                        'origin_requests' => $n,
                        'share_pct' => $total > 0 ? self::pyRound($n * 100 / $total, 1) : 0.0,
                        'failed' => $r['failed'],
                        'status_4xx' => $r['status4xx'],
                        'status_5xx' => $r['status5xx'],
                        'error_rate' => $n > 0 ? self::pyRound(($r['failed'] + $r['status5xx']) * 100 / $n, 2) : 0.0,
                        'bytes_from_origin' => $r['bytesRead'],
                        'response_time_p50_ms' => self::originMs($r, 'p50Ms'),
                        'response_time_p95_ms' => self::originMs($r, 'p95Ms'),
                        'total_time_p95_ms' => self::originMs($r, 'totalP95Ms'),
                        'last_seen' => self::isoSeconds((int) $r['lastSeenMs']),
                    ];
                })];

            case 'origin-timeseries':
                return ['zone_uuid' => $zone, 'interval_seconds' => self::interval($params), 'data' => self::map($rows, function ($r) {
                    return [
                        'timestamp' => self::ts($r['ts']),
                        'origin_requests' => $r['originRequests'],
                        'failed' => $r['failed'],
                        'status_5xx' => $r['status5xx'],
                        'response_time_p50_ms' => self::originMs($r, 'p50Ms'),
                        'response_time_p95_ms' => self::originMs($r, 'p95Ms'),
                        'response_time_p99_ms' => self::originMs($r, 'p99Ms'),
                    ];
                })];
        }
        return [];
    }

    /**
     * REST gave one point per bucket with hits and misses side by side plus the totals; GraphQL
     * gives one row per (bucket, cache status). As the REST route, only HIT and MISS count: the
     * other statuses of the edge ('', ALWAYS-ONLINE, CLUSTER...) are neither, and a bucket that
     * has only those is not in the answer.
     */
    private static function shapeCache(array $rows): array
    {
        $buckets = [];
        $hits = $misses = $hitBytes = $missBytes = 0;
        foreach ($rows as $r) {
            $status = (string) $r['cacheStatus'];
            if ($status !== 'HIT' && $status !== 'MISS') {
                continue;
            }
            $ts = (int) $r['ts'];
            if (!isset($buckets[$ts])) {
                $buckets[$ts] = ['timestamp' => self::ts($ts), 'hits' => 0, 'misses' => 0, 'hit_bytes' => 0, 'miss_bytes' => 0];
            }
            $requests = (int) $r['requests'];
            $bytes = (int) ($r['bytes'] ?? 0);
            if ($status === 'HIT') {
                $buckets[$ts]['hits'] += $requests;
                $buckets[$ts]['hit_bytes'] += $bytes;
                $hits += $requests;
                $hitBytes += $bytes;
            } else {
                $buckets[$ts]['misses'] += $requests;
                $buckets[$ts]['miss_bytes'] += $bytes;
                $misses += $requests;
                $missBytes += $bytes;
            }
        }
        ksort($buckets);
        // The rates as the REST route worked them out: the share first, then times 100, and a
        // whole 0 without traffic.
        return [
            'hits' => $hits,
            'misses' => $misses,
            'hit_rate' => $hits + $misses > 0 ? self::pyRound($hits / ($hits + $misses) * 100, 2) : 0,
            'hit_bytes' => $hitBytes,
            'miss_bytes' => $missBytes,
            'byte_hit_rate' => $hitBytes + $missBytes > 0 ? self::pyRound($hitBytes / ($hitBytes + $missBytes) * 100, 2) : 0,
            'data' => array_values($buckets),
        ];
    }

    private static function shapeOrigin(array $d): array
    {
        $n = $d['originRequests'];
        $edge = !empty($d['edgeIncluded']);
        return [
            'origin_requests' => $n,
            'answered' => $d['answered'],
            'failed' => $d['failed'],
            'status_2xx' => $d['status2xx'],
            'status_3xx' => $d['status3xx'],
            'status_4xx' => $d['status4xx'],
            'status_5xx' => $d['status5xx'],
            'error_rate' => $n > 0 ? self::pyRound(($d['failed'] + $d['status5xx']) * 100 / $n, 2) : 0.0,
            'bytes_from_origin' => $d['bytesRead'],
            'response_time_p50_ms' => self::originMs($d, 'p50Ms'),
            'response_time_p95_ms' => self::originMs($d, 'p95Ms'),
            'response_time_p99_ms' => self::originMs($d, 'p99Ms'),
            'total_time_p95_ms' => self::originMs($d, 'totalP95Ms'),
            'edge_requests' => $edge ? $d['edgeRequests'] : null,
            'edge_bytes_sent' => $edge ? $d['edgeBytes'] : null,
            'offload_requests_pct' => $edge ? self::offload($n, $d['edgeRequests']) : null,
            'offload_bytes_pct' => $edge ? self::offload($d['bytesRead'], $d['edgeBytes']) : null,
        ];
    }

    /**
     * Share of the edge's traffic the origin was spared, in percent, as REST worked it out:
     * between 0 and 100 (more origin than edge traffic, say an origin answer the edge compressed,
     * is 0, not a negative share), null without edge traffic.
     */
    private static function offload($origin, $edge)
    {
        if ($edge <= 0) {
            return null;
        }
        $spared = 100 - $origin * 100 / $edge;
        // Python's max(x, 0) is the whole 0 when x is negative, and round() keeps it whole.
        return $spared < 0 ? 0 : self::pyRound(min($spared, 100), 1);
    }

    /** A time of the origin log in ms, rounded to 2 decimals; null when no attempt got an answer (0 ms would be a lie). */
    private static function originMs(array $row, string $key)
    {
        return (int) ($row['answered'] ?? 0) > 0 ? self::pyRound((float) $row[$key], 2) : null;
    }

    /** A time in epoch milliseconds as the whole second in UTC, null for 0 (never seen). */
    private static function isoSeconds(int $ms): ?string
    {
        return $ms > 0 ? gmdate('Y-m-d\TH:i:s\Z', intdiv($ms, 1000)) : null;
    }

    /**
     * Samples and the three percentiles in ms, rounded to 2 decimals as REST did. GraphQL
     * percentiles are 0 when there are no samples; REST gave null.
     */
    private static function latencyStats(array $s): array
    {
        $none = (int) $s['samples'] === 0;
        return [
            'samples' => (int) $s['samples'],
            'p50_ms' => $none ? null : self::pyRound((float) $s['p50'], 2),
            'p95_ms' => $none ? null : self::pyRound((float) $s['p95'], 2),
            'p99_ms' => $none ? null : self::pyRound((float) $s['p99'], 2),
        ];
    }

    private static function shapeWaf(array $d, string $zone, int $minutes): array
    {
        $s = $d['summary'];
        return [
            'ruleset' => $s['ruleset'] !== '' ? $s['ruleset'] : null,
            'period_minutes' => $minutes,
            'evaluated' => $s['evaluated'],
            'flagged' => $s['flagged'],
            'would_block' => $s['wouldBlock'],
            'blocked' => $s['blocked'],
            'skipped' => $s['skipped'],
            'top_rules' => self::map($d['rules'] ?? [], function ($r) {
                return ['rule_id' => $r['ruleId'], 'category' => $r['category'], 'description' => $r['description'], 'hits' => $r['hits']];
            }),
            'top_paths' => self::map($d['paths'] ?? [], function ($r) {
                return ['path' => $r['path'], 'hits' => $r['hits']];
            }),
            'top_countries' => self::map($d['countries'] ?? [], function ($r) {
                return ['country' => $r['country'], 'hits' => $r['hits']];
            }),
            'notes' => $s['notes'],
        ];
    }

    private static function shapeWafEvents(array $d): array
    {
        $events = $d['cdnWafEvents'] ?? [];
        $visible = true;
        if (!empty($events)) {
            $visible = false;
            foreach ($events as $e) {
                if ($e['clientIp'] !== null) {
                    $visible = true;
                    break;
                }
            }
        }
        return [
            'events' => self::map($events, function ($e) {
                $ms = (int) $e['timestampMs'];
                return [
                    'timestamp' => gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000),
                    'score' => $e['score'],
                    'would_block' => $e['wouldBlock'],
                    'rule_ids' => $e['ruleIds'],
                    'ruleset' => $e['ruleset'],
                    'host' => $e['host'],
                    'method' => $e['method'],
                    'path' => $e['path'],
                    'status' => $e['status'],
                    'country' => $e['country'],
                    'asn' => $e['asn'],
                    'client_ip' => $e['clientIp'],
                    'request_id' => $e['requestId'],
                    'pop' => $e['pop'],
                ];
            }),
            'visitor_data_visible' => $visible,
        ];
    }

    // --- Security analytics --------------------------------------------------------------------

    /** @throws APIError */
    public static function securityAnalytics(CubepathClient $client, string $zoneUUID, string $by, ?array $params): array
    {
        $params = $params ?? [];
        $minutes = !empty($params['minutes']) ? (int) $params['minutes'] : 60;
        $declared = ['$zoneUuid: ID!', '$minutes: Int!', '$by: CdnSecurityTopBy!'];
        $args = ['zoneUuid: $zoneUuid', 'minutes: $minutes', 'by: $by'];
        $variables = ['zoneUuid' => $zoneUUID, 'minutes' => $minutes, 'by' => strtoupper($by)];
        if (!empty($params['limit'])) {
            $declared[] = '$limit: Int!';
            $args[] = 'limit: $limit';
            $variables['limit'] = (int) $params['limit'];
        }
        $filter = self::securityFilter($params);
        if (!empty($filter)) {
            $declared[] = '$filter: CdnSecurityTopFilter';
            $args[] = 'filter: $filter';
            $variables['filter'] = $filter;
        }
        $query = 'query CdnSecurityAnalytics(' . implode(', ', $declared) . ') { cdnSecurityTop(' . implode(', ', $args)
            . ') { key label events blocked challenged monitored rateLimited } }';
        $data = $client->graphql($query, $variables);

        // The label of a rule is its name and the label of a reason is its sentence, as the REST
        // route resolved them; the ranking by rule reads the rules of the zone (two more requests).
        $ruleName = strtolower($by) === 'rule' ? self::ruleNames($client, $zoneUUID) : null;
        $isReason = strtolower($by) === 'reason';

        return [
            'zone_uuid' => $zoneUUID,
            'period_minutes' => $minutes,
            'by' => $by,
            'data' => self::map($data['cdnSecurityTop'] ?? [], function ($r) use ($ruleName, $isReason) {
                $label = $r['label'];
                if ($ruleName !== null) {
                    $label = $ruleName((string) $r['key']) ?? $label;
                } elseif ($isReason) {
                    $label = self::REASON_LABELS[$r['key']] ?? $label;
                }
                return [
                    'key' => $r['key'],
                    'label' => $label,
                    'events' => $r['events'],
                    'blocked' => $r['blocked'],
                    'challenged' => $r['challenged'],
                    'monitored' => $r['monitored'],
                    'rate_limited' => $r['rateLimited'],
                ];
            }),
        ];
    }

    /**
     * Maps a rule matcher of the edge ("r" + the first 8 or all 32 hex digits of the rule uuid,
     * maybe "_blk") to the name of the rule of the zone (firewall and WAF rules); null when no
     * rule matches. A short matcher shared by two rules is not guessed.
     *
     * @return callable(string): ?string
     * @throws APIError
     */
    private static function ruleNames(CubepathClient $client, string $zoneUUID): callable
    {
        $byFull = [];
        $byShort = [];
        $seen = [];
        $rules = array_merge(
            $client->get("/cdn/zones/{$zoneUUID}/rules"),
            $client->get("/cdn/zones/{$zoneUUID}/waf-rules")
        );
        foreach ($rules as $rule) {
            $uuid = (string) ($rule['uuid'] ?? '');
            if ($uuid === '' || isset($seen[$uuid])) {
                continue;
            }
            $seen[$uuid] = true;
            $clean = strtolower(str_replace('-', '', $uuid));
            $byFull[$clean] = (string) ($rule['name'] ?? '');
            $byShort[substr($clean, 0, 8)][] = (string) ($rule['name'] ?? '');
        }

        return function (string $key) use ($byFull, $byShort): ?string {
            if (!preg_match('/^r([0-9a-f]{8}|[0-9a-f]{32})(_blk)?$/', $key, $m)) {
                return null;
            }
            $name = strlen($m[1]) === 32 ? ($byFull[$m[1]] ?? '') : (count($byShort[$m[1]] ?? []) === 1 ? $byShort[$m[1]][0] : '');
            return $name !== '' ? $name : null;
        };
    }

    /** @throws APIError */
    public static function securityTimeline(CubepathClient $client, string $zoneUUID, ?array $params): array
    {
        $params = $params ?? [];
        $minutes = !empty($params['minutes']) ? (int) $params['minutes'] : 60;
        // 300 s, or the smallest width that keeps the window within 1500 points (the REST default).
        $bucket = !empty($params['bucket']) ? (int) $params['bucket'] : max(300, (int) ceil($minutes * 60 / 1500));
        $declared = ['$zoneUuid: ID!', '$minutes: Int!', '$bucketSeconds: Int!'];
        $args = ['zoneUuid: $zoneUuid', 'minutes: $minutes', 'bucketSeconds: $bucketSeconds'];
        $variables = ['zoneUuid' => $zoneUUID, 'minutes' => $minutes, 'bucketSeconds' => $bucket];
        $filter = self::securityFilter($params);
        if (!empty($filter)) {
            $declared[] = '$filter: CdnSecurityTopFilter';
            $args[] = 'filter: $filter';
            $variables['filter'] = $filter;
        }
        $query = 'query CdnSecurityTimeline(' . implode(', ', $declared) . ') { cdnSecurityTimeline(' . implode(', ', $args)
            . ') { ts blocked challenged monitored rateLimited } }';
        $data = $client->graphql($query, $variables);

        return self::map($data['cdnSecurityTimeline'] ?? [], function ($r) {
            return [
                'ts' => self::rfc($r['ts']),
                'blocked' => $r['blocked'],
                'challenged' => $r['challenged'],
                'monitored' => $r['monitored'],
                'rate_limited' => $r['rateLimited'],
            ];
        });
    }

    /**
     * The four names the edge can give a rule: "r" + the first 8 or all 32 hex digits of its uuid,
     * each with and without "_blk" (what the REST route matched rule_uuid against).
     *
     * @return string[]
     */
    public static function ruleMatcherNames(string $ruleUUID): array
    {
        $clean = strtolower(str_replace('-', '', $ruleUUID));
        $bases = ['r' . substr($clean, 0, 8), 'r' . $clean];
        return [$bases[0], $bases[1], $bases[0] . '_blk', $bases[1] . '_blk'];
    }

    private static function securityFilter(array $params): array
    {
        $filter = [];
        if (!empty($params['action'])) {
            $filter['actions'] = [(string) $params['action']];
        }
        if (!empty($params['reason'])) {
            $filter['reason'] = (string) $params['reason'];
        }
        $names = [];
        if (!empty($params['rule_uuid'])) {
            $names = self::ruleMatcherNames((string) $params['rule_uuid']);
        }
        if (!empty($params['rule_names'])) {
            $names = array_merge($names, array_map('strval', (array) $params['rule_names']));
        }
        if (!empty($names)) {
            $filter['ruleNames'] = array_values(array_unique($names));
        }
        return $filter;
    }

    // --- DDoS traffic capture ------------------------------------------------------------------

    /** @throws APIError */
    public static function ddosCapture(CubepathClient $client, array $filters): array
    {
        $enumLists = ['include_protocols', 'exclude_protocols', 'include_actions', 'exclude_actions', 'include_tcp_flags', 'exclude_tcp_flags'];
        $filter = [];
        foreach ($filters as $key => $value) {
            if ($value === null) {
                continue;
            }
            $name = lcfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', (string) $key))));
            if ($key === 'start_time' || $key === 'end_time') {
                $value = self::unix($value);
            } elseif (in_array($key, $enumLists, true)) {
                $value = array_map(function ($v) {
                    return strtoupper((string) $v);
                }, (array) $value);
            }
            $filter[$name] = $value;
        }
        $query = 'query DdosTrafficCapture($filter: DdosCaptureFilter!) { ddosTrafficCapture(filter: $filter) { '
            . 'tsUs node srcIp dstIp srcCountry srcPort dstPort protocol mitigationName isDrop packetLen ttl sampleRate '
            . 'tcpFlags icmpType icmpCode payloadLen payload } }';
        $data = $client->graphql($query, ['filter' => $filter]);
        $packets = $data['ddosTrafficCapture'] ?? [];

        return [
            'start_time' => self::iso(self::unix($filters['start_time'] ?? 0)),
            'end_time' => self::iso(self::unix($filters['end_time'] ?? 0)),
            'total_logs' => count($packets),
            'logs' => self::map($packets, function ($p) {
                $us = (int) $p['tsUs'];
                return [
                    'timestamp' => gmdate('Y-m-d\TH:i:s', intdiv($us, 1000000)) . sprintf('.%06d', $us % 1000000) . '+00:00',
                    'node' => $p['node'],
                    'src_ip' => $p['srcIp'],
                    'dst_ip' => $p['dstIp'],
                    'src_port' => $p['srcPort'],
                    'dst_port' => $p['dstPort'],
                    'protocol' => $p['protocol'],
                    'action' => $p['isDrop'] ? 'DROP' : 'PASS',
                    'mitigation_name' => $p['mitigationName'],
                    'is_drop' => $p['isDrop'],
                    'packet_len' => $p['packetLen'],
                    'ttl' => $p['ttl'],
                    'sample_rate' => $p['sampleRate'],
                    'tcp_flags' => $p['tcpFlags'],
                    'icmp_type' => $p['icmpType'],
                    'icmp_code' => $p['icmpCode'],
                    'src_country' => $p['srcCountry'] !== '' ? $p['srcCountry'] : null,
                    'payload_len' => $p['payloadLen'],
                    'payload' => $p['payload'],
                ];
            }),
        ];
    }

    /** @throws APIError */
    public static function ddosStats(CubepathClient $client, array $filters): array
    {
        $interval = (string) ($filters['interval'] ?? '1m');
        if (!isset(self::DDOS_INTERVALS[$interval])) {
            throw new \InvalidArgumentException('interval must be one of 10s, 30s, 1m, 5m, 15m or 1h');
        }
        $filter = [
            'startTime' => self::unix($filters['start_time'] ?? 0),
            'endTime' => self::unix($filters['end_time'] ?? 0),
            'interval' => self::DDOS_INTERVALS[$interval],
        ];
        if (isset($filters['destination_ips'])) {
            $filter = ['startTime' => $filter['startTime'], 'endTime' => $filter['endTime'],
                'destinationIps' => array_values((array) $filters['destination_ips']), 'interval' => $filter['interval']];
        }
        $query = 'query DdosTrafficStats($filter: DdosStatsFilter!) { ddosTrafficStats(filter: $filter) { intervalSeconds '
            . 'scrubber { ts passCount dropCount passBytes dropBytes } edge { ts totalCount totalBytes } '
            . 'buckets { ts passCount droppedCount totalCount passBytes droppedBytes totalBytes } } }';
        $data = $client->graphql($query, ['filter' => $filter]);
        $stats = $data['ddosTrafficStats'] ?? ['intervalSeconds' => 60, 'scrubber' => [], 'edge' => null, 'buckets' => []];

        $seconds = max(1, (int) $stats['intervalSeconds']);
        $edge = ($stats['edge'] ?? null) !== null;
        $scrubber = [];
        foreach ($stats['scrubber'] as $b) {
            $scrubber[(int) $b['ts']] = $b;
        }
        $totalPass = $totalDrop = $totalPackets = $dropped = 0;
        $buckets = [];
        foreach ($stats['buckets'] as $b) {
            $s = $scrubber[(int) $b['ts']] ?? ['dropCount' => $b['droppedCount'], 'dropBytes' => $b['droppedBytes']];
            $totalPass += $b['passCount'];
            $totalDrop += $s['dropCount'];
            $totalPackets += $b['totalCount'];
            $dropped += $b['droppedCount'];
            $buckets[] = [
                'timestamp' => gmdate('Y-m-d\TH:i:s', (int) $b['ts']) . '+00:00',
                'pass_count' => $b['passCount'],
                'drop_count' => $s['dropCount'],
                'pass_bytes' => $b['passBytes'],
                'drop_bytes' => $s['dropBytes'],
                'pass_pps' => self::pyRound($b['passCount'] / $seconds, 2),
                'drop_pps' => self::pyRound($s['dropCount'] / $seconds, 2),
                'pass_bps' => self::pyRound($b['passBytes'] * 8 / $seconds, 2),
                'drop_bps' => self::pyRound($s['dropBytes'] * 8 / $seconds, 2),
                // Everything the edge saw: null when the edge side could not be read.
                'total_count' => $edge ? $b['totalCount'] : null,
                'total_bytes' => $edge ? $b['totalBytes'] : null,
                'total_pps' => $edge ? self::pyRound($b['totalCount'] / $seconds, 2) : null,
                'total_bps' => $edge ? self::pyRound($b['totalBytes'] * 8 / $seconds, 2) : null,
                'dropped_count' => $b['droppedCount'],
                'dropped_bytes' => $b['droppedBytes'],
                'dropped_pps' => self::pyRound($b['droppedCount'] / $seconds, 2),
                'dropped_bps' => self::pyRound($b['droppedBytes'] * 8 / $seconds, 2),
            ];
        }

        return [
            'start_time' => self::iso($filter['startTime']),
            'end_time' => self::iso($filter['endTime']),
            'interval' => $interval,
            'total_pass' => $totalPass,
            'total_drop' => $totalDrop,
            'total_packets' => $edge ? $totalPackets : null,
            'dropped_packets' => $dropped,
            'edge_available' => $edge,
            'buckets' => $buckets,
        ];
    }

    // --- Object Storage ------------------------------------------------------------------------

    /**
     * @param string[] $tags "key" or "key=value"
     * @throws APIError
     */
    public static function objectStorageUsage(CubepathClient $client, array $filters): array
    {
        $tags = array_values((array) ($filters['tags'] ?? []));
        $variables = [
            'period' => isset($filters['period']) ? (string) $filters['period'] : null,
            'projectId' => isset($filters['project_id']) ? (string) $filters['project_id'] : null,
            'tier' => isset($filters['tier']) ? (string) $filters['tier'] : null,
            'tag' => !empty($tags) ? $tags : null,
        ];
        $query = 'query ObjectStorageUsage($period: String, $projectId: ID, $tier: String, $tag: [String!]) { '
            . 'objectStorageUsage(period: $period, projectId: $projectId, tier: $tier, tag: $tag) { '
            . 'period since until metricsAvailable totalCost projectedCost availableMonths '
            . 'tiers { tier { uuid slug name media } storageGibHours storageGibMonth egressBytes cdnBytes classARequests '
            . 'classBRequests classBCdnRequests replicationEgressBytes cost projectedCost '
            . 'freeTier { storageGbMonth { included used } egressGb { included used } requests { included used } } } '
            . 'buckets { uuid name status projectId tierUuid storageGibHours storageGibMonth egressBytes cdnBytes '
            . 'classARequests classBRequests classBCdnRequests replicationEgressBytes cost tags { key value } } } }';
        $u = $client->graphql($query, $variables)['objectStorageUsage'] ?? [];

        $usage = function (array $r): array {
            return [
                'storage_gib_hours' => $r['storageGibHours'],
                'storage_gib_month' => $r['storageGibMonth'],
                'egress_bytes' => $r['egressBytes'],
                'cdn_bytes' => $r['cdnBytes'],
                'class_a_requests' => $r['classARequests'],
                'class_b_requests' => $r['classBRequests'],
                'class_b_cdn_requests' => $r['classBCdnRequests'],
                'replication_egress_bytes' => $r['replicationEgressBytes'],
            ];
        };
        $free = function (array $i): array {
            return ['included' => $i['included'], 'used' => $i['used']];
        };

        return [
            'period' => $u['period'],
            'since' => gmdate('Y-m-d\TH:i:s', (int) $u['since']),
            'until' => gmdate('Y-m-d\TH:i:s', (int) $u['until']),
            'metrics_available' => $u['metricsAvailable'],
            'total_cost' => $u['totalCost'],
            'projected_cost' => $u['projectedCost'],
            'tiers' => self::map($u['tiers'] ?? [], function ($t) use ($usage, $free) {
                return ['tier' => [
                    'uuid' => $t['tier']['uuid'],
                    'slug' => $t['tier']['slug'],
                    'name' => $t['tier']['name'],
                    'media' => $t['tier']['media'],
                ]] + $usage($t) + [
                    'cost' => $t['cost'],
                    'projected_cost' => $t['projectedCost'],
                    'free_tier' => [
                        'storage_gb_month' => $free($t['freeTier']['storageGbMonth']),
                        'egress_gb' => $free($t['freeTier']['egressGb']),
                        'requests' => $free($t['freeTier']['requests']),
                    ],
                ];
            }),
            'buckets' => self::map($u['buckets'] ?? [], function ($b) use ($usage) {
                $tags = [];
                foreach ($b['tags'] as $tag) {
                    $tags[$tag['key']] = $tag['value'];
                }
                return [
                    'uuid' => $b['uuid'],
                    'name' => $b['name'],
                    'status' => $b['status'],
                    'project_id' => $b['projectId'] !== null ? (int) $b['projectId'] : null,
                    'tier_uuid' => $b['tierUuid'],
                ] + $usage($b) + ['cost' => $b['cost'], 'tags' => $tags];
            }),
            'available_months' => $u['availableMonths'],
        ];
    }

    /**
     * A page of the delivery history. The bucket names come from the bucket list (REST has them
     * in the answer; GraphQL only has the uuid).
     *
     * @param callable $bucketNames Returns the list of buckets (uuid, name); called only when the page has rows
     * @throws APIError
     */
    public static function eventDeliveries(CubepathClient $client, string $uuid, array $filters, callable $bucketNames): array
    {
        $limit = isset($filters['limit']) ? (int) $filters['limit'] : 50;
        $variables = [
            'destinationUuid' => $uuid,
            'status' => !empty($filters['status']) ? strtoupper((string) $filters['status']) : null,
            'limit' => $limit,
            'before' => isset($filters['before']) ? (int) $filters['before'] : null,
        ];
        $query = 'query ObjectStorageEventDeliveries($destinationUuid: ID!, $status: DeliveryStatus, $limit: Int!, $before: Count) { '
            . 'objectStorageEventDeliveries(destinationUuid: $destinationUuid, status: $status, limit: $limit, before: $before) { '
            . 'available deliveries { tsMs eventId deliveryId eventType bucketUuid ruleUuid objectKey attempt status httpStatus latencyMs error } } }';
        $page = $client->graphql($query, $variables)['objectStorageEventDeliveries'] ?? ['available' => false, 'deliveries' => []];
        if (empty($page['available'])) {
            throw new APIError(503, 'Delivery history is not available right now');
        }
        $rows = $page['deliveries'];

        $names = [];
        if (!empty($rows)) {
            foreach ($bucketNames() as $bucket) {
                if (isset($bucket['uuid'])) {
                    $names[$bucket['uuid']] = $bucket['name'] ?? null;
                }
            }
        }

        $deliveries = self::map($rows, function ($d) use ($names) {
            $ms = (int) $d['tsMs'];
            return [
                'ts' => gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03d', $ms % 1000),
                'ts_ms' => $ms,
                'event_id' => $d['eventId'],
                'delivery_id' => $d['deliveryId'],
                'event_type' => $d['eventType'],
                'bucket_uuid' => $d['bucketUuid'],
                'bucket_name' => $names[$d['bucketUuid']] ?? null,
                'rule_uuid' => $d['ruleUuid'],
                'object_key' => $d['objectKey'],
                'attempt' => $d['attempt'],
                'status' => strtolower((string) $d['status']),
                'http_status' => $d['httpStatus'],
                'latency_ms' => $d['latencyMs'],
                'error' => $d['error'],
            ];
        });
        $last = empty($rows) ? null : end($rows);

        return [
            'deliveries' => $deliveries,
            'next_before' => (count($rows) >= $limit && $last !== null) ? (int) $last['tsMs'] : null,
        ];
    }

    // --- Managed databases ---------------------------------------------------------------------

    /**
     * GET /managed-databases/{uuid}/metrics over GraphQL (ManagedDatabase.metrics).
     *
     * @param string[] $metrics series names of the engine; empty is the default list of the engine
     * @throws APIError
     */
    public static function managedDatabaseMetrics(CubepathClient $client, string $uuid, array $metrics, string $timeRange): array
    {
        $query = 'query ManagedDatabaseMetrics($uuid: ID!, $range: TimeRange!, $metrics: [String!]) { managedDatabase(uuid: $uuid) { '
            . 'metrics(range: $range, metrics: $metrics) { start end step series { name unit points { ts value } } } } }';
        $variables = ['uuid' => $uuid, 'range' => self::timeRange($timeRange)];
        if (!empty($metrics)) {
            $variables['metrics'] = array_values($metrics);
        }
        $data = $client->graphql($query, $variables);
        if (empty($data['managedDatabase'])) {
            throw new APIError(404, 'Managed database not found');
        }
        return self::seriesShape($data['managedDatabase']['metrics']);
    }

    // --- Kubernetes ----------------------------------------------------------------------------

    /** @throws APIError */
    public static function kubernetesMetrics(CubepathClient $client, string $clusterUUID, string $timeRange): array
    {
        $query = 'query KubernetesMetrics($uuid: ID!, $range: TimeRange!) { kubernetesCluster(uuid: $uuid) { '
            . 'metrics(range: $range) { start end step series { name unit points { ts value } } } } }';
        $data = $client->graphql($query, ['uuid' => $clusterUUID, 'range' => self::timeRange($timeRange)]);
        if (empty($data['kubernetesCluster'])) {
            throw new APIError(404, 'Cluster not found');
        }
        return self::seriesShape($data['kubernetesCluster']['metrics']);
    }

    /**
     * True for the refusal of the server of another node than $nodeName (a failed or suspended VPS
     * is FORBIDDEN on KubernetesNode.vps): the query reads every node, the caller asked for one, and
     * the REST route never looked at the other servers. The refusal of the node asked for is kept.
     */
    public static function otherNodeVpsRefusal(array $error, array $data, string $nodeName): bool
    {
        $path = $error['path'] ?? [];
        if (($error['extensions']['code'] ?? '') !== 'FORBIDDEN' || !is_array($path) || count($path) !== 4) {
            return false;
        }
        if ($path[0] !== 'kubernetesCluster' || $path[1] !== 'nodes' || !is_int($path[2]) || $path[3] !== 'vps') {
            return false;
        }
        $node = $data['kubernetesCluster']['nodes'][$path[2]] ?? null;
        return is_array($node) && ($node['name'] ?? null) !== $nodeName;
    }

    /**
     * Kubelet series are renamed in GraphQL: cpu_usage is a ratio of the allocatable CPU (REST
     * gave cpu_m, millicores), memory_usage is mem_bytes. The server series come with a vps_ prefix.
     * The public schema has no way to ask for one node, so the query reads the series of every node
     * and keeps the one asked for. The series budget of a request (24000 points) is charged per
     * node, 1080 points for 1h and 2700 for 3h or more: with more than 8 nodes, 3h to 30d is refused
     * with QUERY_TOO_COMPLEX (400) and 1h still answers; with more than 22 nodes every range is.
     *
     * @throws APIError
     */
    public static function kubernetesNodeMetrics(CubepathClient $client, string $clusterUUID, string $nodeName, string $timeRange): array
    {
        $series = 'series { name unit points { ts value } }';
        $query = 'query KubernetesNodeMetrics($uuid: ID!, $range: TimeRange!) { kubernetesCluster(uuid: $uuid) { nodes { name '
            . 'allocatable { cpuM } '
            . "metrics(range: \$range) { start end step {$series} } "
            . "vps { metrics(range: \$range, metrics: [CPU_USAGE, DISK_READ, DISK_WRITE, NETWORK_RECEIVE, NETWORK_TRANSMIT, MEMORY_USAGE]) { {$series} } } } } }";
        $data = $client->graphql(
            $query,
            ['uuid' => $clusterUUID, 'range' => self::timeRange($timeRange)],
            function (array $error, array $data) use ($nodeName): bool {
                return self::otherNodeVpsRefusal($error, $data, $nodeName);
            }
        );
        if (empty($data['kubernetesCluster'])) {
            throw new APIError(404, 'Cluster not found');
        }
        $node = null;
        foreach ($data['kubernetesCluster']['nodes'] ?? [] as $n) {
            if ($n['name'] === $nodeName) {
                $node = $n;
                break;
            }
        }
        if ($node === null) {
            throw new APIError(404, 'Node not found');
        }

        $cpuM = $node['allocatable']['cpuM'] ?? null;
        $metrics = [];
        foreach ($node['metrics']['series'] as $s) {
            $points = self::points($s['points']);
            if ($s['name'] === 'ready') {
                $metrics['ready'] = $points;
            } elseif ($s['name'] === 'cpu_usage') {
                if ($cpuM !== null) {
                    $metrics['cpu_m'] = array_map(function ($p) use ($cpuM) {
                        return [$p[0], round($p[1] * $cpuM, 6)];
                    }, $points);
                }
            } elseif ($s['name'] === 'memory_usage') {
                $metrics['mem_bytes'] = $points;
            } else {
                $metrics[$s['name']] = $points;
            }
        }
        foreach ($node['vps']['metrics']['series'] ?? [] as $s) {
            $metrics['vps_' . $s['name']] = self::points($s['points']);
        }

        return [
            'start' => $node['metrics']['start'],
            'end' => $node['metrics']['end'],
            'step' => $node['metrics']['step'],
            'metrics' => $metrics,
        ];
    }

    private static function seriesShape(array $m): array
    {
        $metrics = [];
        foreach ($m['series'] as $s) {
            $metrics[$s['name']] = self::points($s['points']);
        }
        return ['start' => $m['start'], 'end' => $m['end'], 'step' => $m['step'], 'metrics' => $metrics];
    }

    private static function points(array $points): array
    {
        return array_map(function ($p) {
            return [$p['ts'], $p['value']];
        }, $points);
    }

    /** "1h" is H1, "24h" is H24, "3d" is D3. */
    private static function timeRange(string $range): string
    {
        if (!preg_match('/^(\d+)([hd])$/i', $range, $m)) {
            throw new \InvalidArgumentException('time range must look like 1h, 24h, 3d or 30d');
        }
        return strtoupper($m[2]) . $m[1];
    }

    // --- Helpers -------------------------------------------------------------------------------

    private static function interval(array $params): int
    {
        return !empty($params['interval_seconds']) ? (int) $params['interval_seconds'] : 60;
    }

    private static function map(array $rows, callable $fn): array
    {
        return array_values(array_map($fn, $rows));
    }

    /**
     * round($x, $places) as the REST routes (Python) rounded: on the exact value of the double,
     * an exact half to the even digit. PHP's round() looks at the decimal text instead, so it
     * gives 0.49 for 0.485 (stored as 0.48499999...) and 3.13 for 3.125, where REST gave 0.48
     * and 3.12.
     */
    private static function pyRound(float $x, int $places): float
    {
        if (!is_finite($x) || abs($x) >= 2 ** 52) {
            return $x; // a double this big is a whole number already
        }
        // The digits of |x| to the 53rd decimal (PHP's cap), exact up to there: far more than
        // enough to tell a figure of these magnitudes from an exact half.
        [$int, $frac] = explode('.', sprintf('%.53F', abs($x)));
        $digits = $int . substr($frac, 0, $places);
        $rest = rtrim(substr($frac, $places), '0');
        $odd = ((int) substr($digits, -1)) % 2 === 1;
        if ($rest !== '' && ($rest[0] > '5' || ($rest[0] === '5' && (strlen($rest) > 1 || $odd)))) {
            // One unit up in the last kept digit, carrying through the nines.
            $i = strlen($digits) - 1;
            while ($i >= 0 && $digits[$i] === '9') {
                $digits[$i] = '0';
                $i--;
            }
            $digits = $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
        }
        $whole = substr($digits, 0, strlen($digits) - $places);
        $rounded = (float) ($places > 0 ? $whole . '.' . substr($digits, -$places) : $digits);
        return $x < 0 ? -$rounded : $rounded;
    }

    /** Start of a bucket as REST wrote it: "2026-12-01 09:20:00" (UTC). */
    private static function ts($seconds): string
    {
        return gmdate('Y-m-d H:i:s', (int) $seconds);
    }

    private static function rfc($seconds): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int) $seconds);
    }

    private static function iso(int $seconds): string
    {
        return gmdate('Y-m-d\TH:i:s', $seconds) . '+00:00';
    }

    /** @param int|string $value Unix seconds or an ISO 8601 text (no offset means UTC) */
    private static function unix($value): int
    {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return (int) $value;
        }
        try {
            return (new \DateTimeImmutable((string) $value, new \DateTimeZone('UTC')))->getTimestamp();
        } catch (\Exception $e) {
            throw new \InvalidArgumentException("Invalid time \"{$value}\": use ISO 8601");
        }
    }

    private static function json(array $shape): string
    {
        return json_encode($shape, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
