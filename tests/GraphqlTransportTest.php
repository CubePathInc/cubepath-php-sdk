<?php

namespace Cubepath\Tests;

use Cubepath\APIError;
use Cubepath\CubepathClient;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class GraphqlTransportTest extends TestCase
{
    private array $history = [];

    private function client(array $responses, int $maxRetries = 0): CubepathClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => $maxRetries,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    public function testClientHeaderOnRestAndGraphql(): void
    {
        $client = $this->client([new Response(200, [], '[]'), new Response(200, [], '{"data":{"cdnTopUrls":[]}}')]);
        $client->get('/vps');
        $client->cdn()->getMetrics('z1', 'top-urls');

        foreach ($this->history as $entry) {
            $this->assertSame('cubepath-php-sdk/' . CubepathClient::VERSION, $entry['request']->getHeaderLine('X-CubePath-Client'));
            $this->assertStringStartsWith('cubepath-sdk-php/', $entry['request']->getHeaderLine('User-Agent'));
        }
    }

    public function errorCodes(): array
    {
        return [
            'unauthenticated' => ['UNAUTHENTICATED', 401],
            'forbidden' => ['FORBIDDEN', 403],
            'not found' => ['NOT_FOUND', 404],
            'rate limited' => ['RATE_LIMITED', 429],
            'bad input' => ['BAD_USER_INPUT', 400],
            'too complex' => ['QUERY_TOO_COMPLEX', 400],
            'metrics unavailable' => ['METRICS_UNAVAILABLE', 503],
            'internal' => ['INTERNAL_ERROR', 500],
        ];
    }

    /**
     * @dataProvider errorCodes
     */
    public function testErrorCodeBecomesTheStatusRestGave(string $code, int $status): void
    {
        $client = $this->client([new Response(200, [], json_encode([
            'data' => null,
            'errors' => [['message' => 'nope', 'extensions' => ['code' => $code, 'reason' => 'x']]],
        ]))]);
        try {
            $client->cdn()->getMetrics('z1', 'top-ips');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertSame($status, $e->getStatusCode());
            $this->assertSame('nope', $e->getDetail());
        }
    }

    public function testHttpErrorWithGraphqlBody(): void
    {
        $client = $this->client([new Response(401, [], '{"errors":[{"message":"Authentication required","extensions":{"code":"UNAUTHENTICATED"}}]}')]);
        try {
            $client->cdn()->getMetrics('z1', 'summary');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertTrue($e->isUnauthorized());
            $this->assertSame('Authentication required', $e->getDetail());
        }
    }

    public function testWafSummaryAndEvents(): void
    {
        $waf = '{"data":{"summary":{"evaluated":950000,"flagged":630,"wouldBlock":210,"blocked":45,"skipped":2000,"ruleset":"managed@2026.11","notes":["log mode"]},'
            . '"rules":[{"ruleId":"942100","category":"sqli","description":"SQL injection","hits":410}],'
            . '"paths":[{"path":"/search","hits":380}],"countries":[{"country":"US","hits":300}]}}';
        $events = '{"data":{"cdnWafEvents":[{"timestampMs":1796118072345,"host":"www.shop.example","method":"GET","path":"/search","status":200,'
            . '"country":"US","asn":64497,"clientIp":null,"score":8,"wouldBlock":true,"ruleIds":["942100"],"ruleset":"managed@2026.11","requestId":"r1","pop":"AMS"}]}}';
        $client = $this->client([new Response(200, [], $waf), new Response(200, [], $events)]);

        $out = json_decode($client->cdn()->getMetrics('z1', 'waf', ['minutes' => 30]), true);
        $this->assertSame(['ruleset', 'period_minutes', 'evaluated', 'flagged', 'would_block', 'blocked', 'skipped', 'top_rules', 'top_paths', 'top_countries', 'notes'], array_keys($out));
        $this->assertSame('managed@2026.11', $out['ruleset']);
        $this->assertSame('sqli', $out['top_rules'][0]['category']);
        $this->assertSame('US', $out['top_countries'][0]['country']);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame(['zoneUuid' => 'z1', 'minutes' => 30], $vars);

        $out = json_decode($client->cdn()->getMetrics('z1', 'waf/events', ['minutes' => 30, 'limit' => 2]), true);
        $this->assertSame('2026-12-01T09:41:12.345Z', $out['events'][0]['timestamp']);
        $this->assertNull($out['events'][0]['client_ip']);
        $this->assertFalse($out['visitor_data_visible']);
        $vars = json_decode((string) $this->history[1]['request']->getBody(), true)['variables'];
        $this->assertSame(['zoneUuid' => 'z1', 'minutes' => 30, 'limit' => 2, 'minScore' => 0], $vars);
    }

    public function testRuleUuidIsSentAsTheFourMatcherNamesOfTheEdge(): void
    {
        $client = $this->client([
            new Response(200, [], '{"data":{"cdnSecurityTimeline":[]}}'),
            new Response(200, [], '{"data":{"cdnSecurityTop":[]}}'),
        ]);
        $uuid = '0A1B2C3D-4E5F-4a6b-8c7d-9e0f1a2b3c4d';
        $names = ['r0a1b2c3d', 'r0a1b2c3d4e5f4a6b8c7d9e0f1a2b3c4d', 'r0a1b2c3d_blk', 'r0a1b2c3d4e5f4a6b8c7d9e0f1a2b3c4d_blk'];
        $client->cdn()->securityTimeline('z1', ['rule_uuid' => $uuid]);
        $client->cdn()->securityAnalytics('z1', 'path', ['rule_uuid' => $uuid, 'action' => 'blocked']);
        $first = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame(['ruleNames' => $names], $first['filter']);
        $second = json_decode((string) $this->history[1]['request']->getBody(), true)['variables'];
        $this->assertSame(['actions' => ['blocked'], 'ruleNames' => $names], $second['filter']);
    }

    public function testRuleUuidAndRuleNamesTogetherMatchEither(): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"cdnSecurityTimeline":[]}}')]);
        $client->cdn()->securityTimeline('z1', ['rule_uuid' => '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d', 'rule_names' => ['rffff0000', 'r0a1b2c3d']]);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame(
            ['r0a1b2c3d', 'r0a1b2c3d4e5f4a6b8c7d9e0f1a2b3c4d', 'r0a1b2c3d_blk', 'r0a1b2c3d4e5f4a6b8c7d9e0f1a2b3c4d_blk', 'rffff0000'],
            $vars['filter']['ruleNames']
        );
    }

    public function testRuleNamesGoToTheFilter(): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"cdnSecurityTimeline":[]}}')]);
        $client->cdn()->securityTimeline('z1', ['rule_names' => ['r0a1b2c3d_blk'], 'reason' => 'firewall_rule']);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertEquals(['ruleNames' => ['r0a1b2c3d_blk'], 'reason' => 'firewall_rule'], $vars['filter']);
    }

    public function testCacheWithoutTrafficHasZeroRates(): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"cdnCache":[]}}')]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'cache'), true);
        $this->assertSame(0.0, (float) $out['hit_rate']);
        $this->assertSame([], $out['data']);
    }

    public function testOriginWithoutEdgeLeavesEdgeNull(): void
    {
        $origin = '{"data":{"cdnOriginSummary":{"originRequests":0,"answered":0,"failed":0,"status2xx":0,"status3xx":0,"status4xx":0,"status5xx":0,'
            . '"bytesRead":0,"p50Ms":0,"p95Ms":0,"p99Ms":0,"totalP95Ms":0,"edgeIncluded":false,"edgeRequests":0,"edgeBytes":0}}}';
        $client = $this->client([new Response(200, [], $origin)]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'origin', ['minutes' => 2880]), true);
        $this->assertNull($out['edge_requests']);
        $this->assertNull($out['offload_bytes_pct']);
        $this->assertSame(0.0, (float) $out['error_rate']);
    }

    public function testLatencyWithoutSamplesIsNull(): void
    {
        $zero = '{"samples":0,"p50":0,"p95":0,"p99":0}';
        $client = $this->client([new Response(200, [], '{"data":{"cdnLatency":{"total":' . $zero . ',"hit":' . $zero . ',"miss":' . $zero . '}}}')]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'latency'), true);
        $this->assertNull($out['ttfb']['total']['p95_ms']);
    }

    public function testCacheCountsOnlyHitAndMissAsTheRestRouteDid(): void
    {
        $rows = [
            [1796116800, 'HIT', 5, 500], [1796116800, 'MISS', 3, 300], [1796116800, '', 2, 200],
            [1796116800, 'ALWAYS-ONLINE', 1, 100], [1796116800, 'CLUSTER', 1, 50], [1796116800, 'hit', 4, 400],
            // A bucket with no HIT and no MISS is not in the answer.
            [1796117400, '', 7, 700], [1796117400, 'ALWAYS-ONLINE', 2, 20],
            [1796118000, 'MISS', 1, 10],
        ];
        $answer = ['data' => ['cdnCache' => array_map(function ($r) {
            return ['ts' => $r[0], 'cacheStatus' => $r[1], 'requests' => $r[2], 'bytes' => $r[3]];
        }, $rows)]];
        $client = $this->client([new Response(200, [], json_encode($answer))]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'cache', ['minutes' => 30, 'interval_seconds' => 600]), true);

        $this->assertSame([
            'hits' => 5,
            'misses' => 4,
            'hit_rate' => 55.56,
            'hit_bytes' => 500,
            'miss_bytes' => 310,
            'byte_hit_rate' => 61.73,
            'data' => [
                ['timestamp' => '2026-12-01 09:20:00', 'hits' => 5, 'misses' => 3, 'hit_bytes' => 500, 'miss_bytes' => 300],
                ['timestamp' => '2026-12-01 09:40:00', 'hits' => 0, 'misses' => 1, 'hit_bytes' => 0, 'miss_bytes' => 10],
            ],
        ], $out);

        // Nothing but other statuses: no bucket and whole zero rates, as REST answered.
        $client = $this->client([new Response(200, [], '{"data":{"cdnCache":[{"ts":1796117400,"cacheStatus":"","requests":7,"bytes":700}]}}')]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'cache'), true);
        $this->assertSame(['hits' => 0, 'misses' => 0, 'hit_rate' => 0, 'hit_bytes' => 0, 'miss_bytes' => 0, 'byte_hit_rate' => 0, 'data' => []], $out);
    }

    public function testLatencySeriesIsRoundedAndNullWithoutSamples(): void
    {
        $answer = '{"data":{"cdnLatencySeries":[{"ts":1796116800,"samples":3,"p50":0.485,"p95":0.125,"p99":167},'
            . '{"ts":1796117400,"samples":0,"p50":0,"p95":0,"p99":0}]}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'latency-timeseries', ['minutes' => 30, 'interval_seconds' => 600]), true);
        $this->assertSame([
            ['samples' => 3, 'p50_ms' => 0.48, 'p95_ms' => 0.12, 'p99_ms' => 167.0, 'timestamp' => '2026-12-01 09:20:00'],
            ['samples' => 0, 'p50_ms' => null, 'p95_ms' => null, 'p99_ms' => null, 'timestamp' => '2026-12-01 09:30:00'],
        ], $out['data']);
    }

    /**
     * The REST routes rounded with Python's round(): on the exact value of the double, an exact
     * half to the even digit. For each figure below PHP's round() gives the other neighbour
     * (0.49, 0.13, 2.68, 0.29, 3.13, 6.3, 0.02).
     */
    public function testLatencyIsRoundedAsTheRestRouteRoundedIt(): void
    {
        $answer = '{"data":{"cdnLatency":{"total":{"samples":3,"p50":0.485,"p95":0.125,"p99":2.675},'
            . '"hit":{"samples":1,"p50":0.375,"p95":46.585,"p99":0.285},"miss":{"samples":0,"p50":0,"p95":0,"p99":0}}}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $ttfb = json_decode($client->cdn()->getMetrics('z1', 'latency'), true)['ttfb'];
        $this->assertSame(['samples' => 3, 'p50_ms' => 0.48, 'p95_ms' => 0.12, 'p99_ms' => 2.67], $ttfb['total']);
        $this->assertSame(['samples' => 1, 'p50_ms' => 0.38, 'p95_ms' => 46.59, 'p99_ms' => 0.28], $ttfb['hit']);
        $this->assertSame(['samples' => 0, 'p50_ms' => null, 'p95_ms' => null, 'p99_ms' => null], $ttfb['miss']);
    }

    public function testCacheRatesAreRoundedAsTheRestRouteRoundedThem(): void
    {
        $answer = '{"data":{"cdnCache":[{"ts":1796116800,"cacheStatus":"HIT","requests":1,"bytes":1},'
            . '{"ts":1796116800,"cacheStatus":"MISS","requests":31,"bytes":31}]}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'cache'), true);
        $this->assertSame(3.12, $out['hit_rate']);
        $this->assertSame(3.12, $out['byte_hit_rate']);
    }

    public function testOriginSummaryIsRoundedAsTheRestRouteRoundedIt(): void
    {
        $answer = '{"data":{"cdnOriginSummary":{"originRequests":32,"answered":31,"failed":1,"status2xx":0,"status3xx":0,"status4xx":0,"status5xx":0,'
            . '"bytesRead":10,"p50Ms":0.285,"p95Ms":2.675,"p99Ms":0.125,"totalP95Ms":0.485,"edgeIncluded":true,"edgeRequests":40,"edgeBytes":80}}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'origin'), true);
        $this->assertSame(3.12, $out['error_rate']);
        $this->assertSame([0.28, 2.67, 0.12, 0.48], [$out['response_time_p50_ms'], $out['response_time_p95_ms'], $out['response_time_p99_ms'], $out['total_time_p95_ms']]);
        $this->assertSame(20.0, $out['offload_requests_pct']);
        $this->assertSame(87.5, $out['offload_bytes_pct']);
    }

    public function testOffloadIsRoundedAndKeptBetween0And100AsTheRestRouteDid(): void
    {
        $answer = function (int $origin, int $edge, int $bytesRead, int $edgeBytes): Response {
            return new Response(200, [], '{"data":{"cdnOriginSummary":{"originRequests":' . $origin . ',"answered":' . $origin
                . ',"failed":0,"status2xx":0,"status3xx":0,"status4xx":0,"status5xx":0,"bytesRead":' . $bytesRead
                . ',"p50Ms":1,"p95Ms":1,"p99Ms":1,"totalP95Ms":1,"edgeIncluded":true,"edgeRequests":' . $edge . ',"edgeBytes":' . $edgeBytes . '}}}');
        };
        $client = $this->client([$answer(15, 16, 0, 8), $answer(3, 2, 10, 8)]);

        $out = json_decode($client->cdn()->getMetrics('z1', 'origin'), true);
        $this->assertSame(6.2, $out['offload_requests_pct']);
        $this->assertSame(100.0, $out['offload_bytes_pct']);

        // More origin than edge traffic (retries, an answer the edge compressed) is no offload:
        // REST answered a whole 0, not -50.0 and -25.0.
        $out = json_decode($client->cdn()->getMetrics('z1', 'origin'), true);
        $this->assertSame(0, $out['offload_requests_pct']);
        $this->assertSame(0, $out['offload_bytes_pct']);
    }

    public function testOriginServersAreRoundedAsTheRestRouteRoundedThem(): void
    {
        $answer = '{"data":{"cdnOriginServers":['
            . '{"server":"a","originRequests":32,"answered":31,"failed":1,"status4xx":0,"status5xx":0,"bytesRead":5,"p50Ms":0.485,"p95Ms":1,"totalP95Ms":1,"lastSeenMs":0},'
            . '{"server":"b","originRequests":480,"answered":480,"failed":0,"status4xx":0,"status5xx":0,"bytesRead":5,"p50Ms":1,"p95Ms":1,"totalP95Ms":1,"lastSeenMs":0}]}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'origin-servers'), true)['data'];
        $this->assertSame([6.2, 3.12, 0.48], [$out[0]['share_pct'], $out[0]['error_rate'], $out[0]['response_time_p50_ms']]);
        $this->assertSame(93.8, $out[1]['share_pct']);
    }

    public function testDdosRatesAreRoundedAsTheRestRouteRoundedThem(): void
    {
        $answer = '{"data":{"ddosTrafficStats":{"intervalSeconds":3600,"scrubber":[],"edge":[{"ts":1796115600,"totalCount":54,"totalBytes":54}],'
            . '"buckets":[{"ts":1796115600,"passCount":54,"droppedCount":0,"totalCount":54,"passBytes":0,"droppedBytes":0,"totalBytes":54}]}}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = $client->ddosMitigation()->getTrafficStats(['start_time' => '2026-12-01T09:00:00Z', 'end_time' => '2026-12-01T10:00:00Z']);
        $this->assertSame(0.01, $out['buckets'][0]['pass_pps']);
        $this->assertSame(0.01, $out['buckets'][0]['total_pps']);
        $this->assertSame(0.12, $out['buckets'][0]['total_bps']);
    }

    public function testTopAsnNamesAnEmptyOrganization(): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"cdnTopAsns":[{"asn":64500,"organization":"","requests":1,"bandwidth":2}]}}')]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'top-asn'), true);
        $this->assertSame('AS64500', $out['data'][0]['asn_name']);
    }

    public function testDeliveriesUnavailableIs503AndPageCursor(): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"objectStorageEventDeliveries":{"available":false,"deliveries":[]}}}')]);
        try {
            $client->objectStorage()->listEventDeliveries('d1');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertSame(503, $e->getStatusCode());
        }

        // A short page has no next_before and an empty one reads no bucket list.
        $client = $this->client([new Response(200, [], '{"data":{"objectStorageEventDeliveries":{"available":true,"deliveries":[]}}}')]);
        $out = $client->objectStorage()->listEventDeliveries('d1', ['limit' => 5]);
        $this->assertSame(['deliveries' => [], 'next_before' => null], $out);
        $this->assertCount(1, $this->history);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame(['destinationUuid' => 'd1', 'status' => null, 'limit' => 5, 'before' => null], $vars);
    }

    public function testKubernetesNotFound(): void
    {
        $client = $this->client([
            new Response(200, [], '{"data":{"kubernetesCluster":{"nodes":[{"name":"a","allocatable":null,"metrics":{"start":1,"end":2,"step":3,"series":[]},"vps":null}]}}}'),
            new Response(200, [], '{"data":null,"errors":[{"message":"cluster not found","extensions":{"code":"NOT_FOUND"}}]}'),
        ]);
        try {
            $client->kubernetes()->getNodeMetrics('c1', 'missing');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertTrue($e->isNotFound());
        }
        try {
            $client->kubernetes()->getMetrics('c1', '1h');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertTrue($e->isNotFound());
        }
    }

    public function testKubernetesTimeRanges(): void
    {
        $answer = '{"data":{"kubernetesCluster":{"metrics":{"start":1,"end":2,"step":3,"series":[]}}}}';
        $client = $this->client(array_fill(0, 3, new Response(200, [], $answer)));
        foreach (['3h' => 'H3', '30d' => 'D30', '7d' => 'D7'] as $in => $enum) {
            $client->kubernetes()->getMetrics('c1', $in);
            $vars = json_decode((string) end($this->history)['request']->getBody(), true)['variables'];
            $this->assertSame($enum, $vars['range']);
        }
        $this->expectException(\InvalidArgumentException::class);
        $client->kubernetes()->getMetrics('c1', 'forever');
    }

    public function testDdosStatsWithoutEdge(): void
    {
        $answer = '{"data":{"ddosTrafficStats":{"intervalSeconds":60,"scrubber":[{"ts":1796115600,"passCount":60,"dropCount":120,"passBytes":600,"dropBytes":1200}],'
            . '"edge":null,"buckets":[{"ts":1796115600,"passCount":60,"droppedCount":120,"totalCount":180,"passBytes":600,"droppedBytes":1200,"totalBytes":1800}]}}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = $client->ddosMitigation()->getTrafficStats(['start_time' => '2026-12-01T09:00:00Z', 'end_time' => '2026-12-01T09:01:00Z']);
        $this->assertFalse($out['edge_available']);
        $this->assertNull($out['total_packets']);
        foreach (['total_count', 'total_bytes', 'total_pps', 'total_bps'] as $key) {
            $this->assertNull($out['buckets'][0][$key], $key);
        }
        $this->assertSame(120, $out['buckets'][0]['dropped_count']);
        $this->assertSame(120, $out['dropped_packets']);
        $this->assertSame('1m', $out['interval']);
        $this->assertSame(1.0, (float) $out['buckets'][0]['pass_pps']);
        $this->assertSame(160.0, (float) $out['buckets'][0]['drop_bps']);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame('M1', $vars['filter']['interval']);
    }

    public function testDdosStatsWithEdgeKeepsTheTotals(): void
    {
        $answer = '{"data":{"ddosTrafficStats":{"intervalSeconds":60,"scrubber":[],'
            . '"edge":[{"ts":1796115600,"totalCount":180,"totalBytes":1800}],"buckets":[{"ts":1796115600,"passCount":60,"droppedCount":120,"totalCount":180,"passBytes":600,"droppedBytes":1200,"totalBytes":1800}]}}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = $client->ddosMitigation()->getTrafficStats(['start_time' => '2026-12-01T09:00:00Z', 'end_time' => '2026-12-01T09:01:00Z']);
        $this->assertTrue($out['edge_available']);
        $this->assertSame(180, $out['total_packets']);
        $this->assertSame(180, $out['buckets'][0]['total_count']);
        $this->assertSame(3.0, (float) $out['buckets'][0]['total_pps']);
    }

    public function testDdosCaptureFilterNames(): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"ddosTrafficCapture":[]}}')]);
        $client->ddosMitigation()->queryTrafficCapture([
            'start_time' => 1796115600, 'end_time' => '2026-12-01T09:05:00', 'destination_ip' => '192.0.2.0/24',
            'exclude_src_ports' => [53], 'min_packet_len' => 40, 'has_payload' => false,
            'include_tcp_flags' => ['syn'], 'include_actions' => ['drop'],
        ]);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame([
            'startTime' => 1796115600, 'endTime' => 1796115900, 'destinationIp' => '192.0.2.0/24',
            'excludeSrcPorts' => [53], 'minPacketLen' => 40, 'hasPayload' => false,
            'includeTcpFlags' => ['SYN'], 'includeActions' => ['DROP'],
        ], $vars['filter']);
    }

    public function testUnknownTimeIsRefused(): void
    {
        $client = $this->client([]);
        $this->expectException(\InvalidArgumentException::class);
        $client->ddosMitigation()->queryTrafficCapture(['start_time' => 'yesterday-ish', 'end_time' => 'x', 'destination_ip' => '192.0.2.1']);
    }

    private function filterOf(string $metric, array $params): ?array
    {
        $client = $this->client([new Response(200, [], '{"data":{"cdnStatusCodes":{"status2xx":0,"status3xx":0,"status4xx":0,"status5xx":0,"blocked":0}}}')]);
        $client->cdn()->getMetrics('z1', $metric, $params);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        return $vars['filter'] ?? null;
    }

    public function testFiltersTakeCommaSeparatedLists(): void
    {
        $this->assertSame(
            ['countries' => ['ES', 'FR'], 'asns' => [13335, 15169], 'statuses' => [500, 502]],
            $this->filterOf('requests', ['country' => 'es, fr', 'asn' => '13335,15169', 'status' => '500, 502'])
        );
        $this->assertSame(['countries' => ['ES']], $this->filterOf('requests', ['country' => 'es,,']));
    }

    public function testExplicitStatusWinsOverStatusRange(): void
    {
        $this->assertSame(['statuses' => [404]], $this->filterOf('requests', ['status' => '404', 'status_range' => '5xx']));
        $this->assertSame(['statusRange' => ['min' => 500, 'max' => 600]], $this->filterOf('requests', ['status_range' => '5xx']));
    }

    public function testNonIntegerAsnOrStatusIsA400BeforeAnyRequest(): void
    {
        foreach (['asn' => 'AS13335', 'status' => '500,abc'] as $name => $value) {
            $client = $this->client([]);
            try {
                $client->cdn()->getMetrics('z1', 'requests', [$name => $value]);
                $this->fail('Expected APIError');
            } catch (APIError $e) {
                $this->assertSame(400, $e->getStatusCode());
                $this->assertSame("{$name} filter must be a CSV of integers", $e->getDetail());
                $this->assertCount(0, $this->history);
            }
        }
    }

    public function testARouteLeavesOutItsOwnBreakdownFilter(): void
    {
        $all = ['country' => 'ES', 'asn' => '1', 'status' => '500', 'cache_status' => 'hit', 'device_type' => 'mobile'];
        $this->assertSame(['asns' => [1], 'statuses' => [500], 'cacheStatus' => 'HIT', 'deviceType' => 'MOBILE'], $this->filterOf('top-countries', $all));
        $this->assertSame(['countries' => ['ES'], 'statuses' => [500], 'cacheStatus' => 'HIT', 'deviceType' => 'MOBILE'], $this->filterOf('top-asn', $all));
        $this->assertSame(['countries' => ['ES'], 'asns' => [1], 'statuses' => [500], 'deviceType' => 'MOBILE'], $this->filterOf('top-cached-urls', $all));
        $this->assertSame(['countries' => ['ES'], 'asns' => [1], 'statuses' => [500], 'deviceType' => 'MOBILE'], $this->filterOf('top-uncached-urls', $all));
        $this->assertSame(['countries' => ['ES'], 'asns' => [1], 'cacheStatus' => 'HIT', 'deviceType' => 'MOBILE'], $this->filterOf('status-codes', $all + ['status_range' => '5xx']));
        $this->assertSame(['countries' => ['ES'], 'asns' => [1], 'deviceType' => 'MOBILE'], $this->filterOf('blocked', $all));
    }

    public function testOriginTimesAreNullWithoutAnsweredAttemptsAndRoundedToTwoDecimals(): void
    {
        $servers = '{"data":{"cdnOriginServers":['
            . '{"server":"a","originRequests":1,"answered":1,"failed":0,"status4xx":0,"status5xx":0,"bytesRead":5,"p50Ms":12.3456,"p95Ms":20.001,"totalP95Ms":30.999,"lastSeenMs":1796118072345},'
            . '{"server":"b","originRequests":2,"answered":0,"failed":2,"status4xx":0,"status5xx":0,"bytesRead":0,"p50Ms":0,"p95Ms":0,"totalP95Ms":0,"lastSeenMs":0}]}}';
        $series = '{"data":{"cdnOriginSeries":[{"ts":1796118000,"originRequests":2,"answered":0,"failed":2,"status5xx":0,"p50Ms":0,"p95Ms":0,"p99Ms":0}]}}';
        $client = $this->client([new Response(200, [], $servers), new Response(200, [], $series)]);

        $out = json_decode($client->cdn()->getMetrics('z1', 'origin-servers'), true)['data'];
        $this->assertSame(12.35, $out[0]['response_time_p50_ms']);
        $this->assertSame(31.0, $out[0]['total_time_p95_ms']);
        $this->assertSame('2026-12-01T09:41:12Z', $out[0]['last_seen']);
        $this->assertSame(33.3, $out[0]['share_pct']);
        $this->assertSame(66.7, $out[1]['share_pct']);
        $this->assertNull($out[1]['response_time_p50_ms']);
        $this->assertNull($out[1]['response_time_p95_ms']);
        $this->assertNull($out[1]['total_time_p95_ms']);
        $this->assertNull($out[1]['last_seen']);

        $out = json_decode($client->cdn()->getMetrics('z1', 'origin-timeseries'), true)['data'];
        $this->assertNull($out[0]['response_time_p50_ms']);
        $this->assertNull($out[0]['response_time_p99_ms']);
    }

    public function testOriginSummaryTimesAreNullWithoutAnsweredAttempts(): void
    {
        $origin = '{"data":{"cdnOriginSummary":{"originRequests":3,"answered":0,"failed":3,"status2xx":0,"status3xx":0,"status4xx":0,"status5xx":0,'
            . '"bytesRead":0,"p50Ms":0,"p95Ms":0,"p99Ms":0,"totalP95Ms":0,"edgeIncluded":false,"edgeRequests":0,"edgeBytes":0}}}';
        $client = $this->client([new Response(200, [], $origin)]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'origin'), true);
        foreach (['response_time_p50_ms', 'response_time_p95_ms', 'response_time_p99_ms', 'total_time_p95_ms'] as $key) {
            $this->assertNull($out[$key], $key);
        }
    }

    public function testNodeMetricsAskForEveryServerSeries(): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"kubernetesCluster":{"nodes":[{"name":"a","allocatable":null,"metrics":{"start":1,"end":2,"step":3,"series":[]},"vps":null}]}}}')]);
        $client->kubernetes()->getNodeMetrics('c1', 'a');
        $query = json_decode((string) $this->history[0]['request']->getBody(), true)['query'];
        // All six, in the order of the REST VPS_METRICS, as the kubernetes-node-metrics fixture asks (not only CPU_USAGE).
        $this->assertStringContainsString('vps { metrics(range: $range, metrics: [CPU_USAGE, DISK_READ, DISK_WRITE, NETWORK_RECEIVE, NETWORK_TRANSMIT, MEMORY_USAGE]) {', $query);
    }

    private static function k8sNode(string $name, ?array $vps = null): array
    {
        return [
            'name' => $name,
            'allocatable' => ['cpuM' => 1000],
            'metrics' => ['start' => 1, 'end' => 2, 'step' => 3, 'series' => [['name' => 'ready', 'unit' => 'RATIO', 'points' => [['ts' => 1, 'value' => 1]]]]],
            'vps' => $vps,
        ];
    }

    private static function vpsRefusal(int $index): array
    {
        return ['message' => 'This VPS is suspended', 'path' => ['kubernetesCluster', 'nodes', $index, 'vps'], 'extensions' => ['code' => 'FORBIDDEN']];
    }

    public function testARefusedServerOfAnotherNodeDoesNotFailTheNodeRead(): void
    {
        $vps = ['metrics' => ['series' => [['name' => 'cpu_usage', 'unit' => 'RATIO', 'points' => [['ts' => 1, 'value' => 0.5]]]]]];
        $client = $this->client([new Response(200, [], json_encode([
            'data' => ['kubernetesCluster' => ['nodes' => [self::k8sNode('a'), self::k8sNode('b', $vps)]]],
            'errors' => [self::vpsRefusal(0)],
        ]))]);
        $out = $client->kubernetes()->getNodeMetrics('c1', 'b');
        $this->assertEquals([[1, 1]], $out['metrics']['ready']);
        $this->assertEquals([[1, 0.5]], $out['metrics']['vps_cpu_usage']);
    }

    public function testTheRefusalOfTheNodeAskedForAndOtherErrorsAreKept(): void
    {
        $data = ['kubernetesCluster' => ['nodes' => [self::k8sNode('a'), self::k8sNode('b')]]];
        $down = ['message' => 'down', 'path' => ['kubernetesCluster', 'nodes', 0, 'metrics'], 'extensions' => ['code' => 'METRICS_UNAVAILABLE']];
        $client = $this->client([
            new Response(200, [], json_encode(['data' => $data, 'errors' => [self::vpsRefusal(0)]])),
            new Response(200, [], json_encode(['data' => $data, 'errors' => [self::vpsRefusal(0), $down]])),
        ]);
        try {
            $client->kubernetes()->getNodeMetrics('c1', 'a');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        try {
            $client->kubernetes()->getNodeMetrics('c1', 'b');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertSame(503, $e->getStatusCode());
        }
    }

    public function testNodeMetricsOf30dOnAClusterOf9NodesIsA400QueryTooComplex(): void
    {
        // The budget is 24000 points and a node costs 2700 for 3h or more: the ninth node goes over and the
        // null bubbles up to the cluster.
        $client = $this->client([new Response(200, [], json_encode([
            'data' => ['kubernetesCluster' => null],
            'errors' => [[
                'message' => 'Query exceeds the metrics budget of 200 series-equivalents per request; ask for fewer resources, fewer metrics or a shorter range.',
                'path' => ['kubernetesCluster', 'nodes', 8, 'vps', 'metrics'],
                'extensions' => ['code' => 'QUERY_TOO_COMPLEX'],
            ]],
        ]))]);
        try {
            $client->kubernetes()->getNodeMetrics('c1', 'worker-1', '30d');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertSame(400, $e->getStatusCode());
            $this->assertStringContainsString('shorter range', $e->getMessage());
        }
        $this->assertCount(1, $this->history);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame(['uuid' => 'c1', 'range' => 'D30'], $vars);
    }

    public function bucketDefaults(): array
    {
        return [
            'default window' => [null, 60, 300],
            'up to 7500 minutes stays 300' => [null, 7500, 300],
            'a 30 day window widens it' => [null, 43200, 1728],
            'just over the edge' => [null, 7501, 301],
            'explicit bucket is kept' => [60, 43200, 60],
        ];
    }

    /**
     * @dataProvider bucketDefaults
     */
    public function testSecurityTimelineAlwaysSendsABucketWidthWithin1500Points(?int $bucket, int $minutes, int $expected): void
    {
        $client = $this->client([new Response(200, [], '{"data":{"cdnSecurityTimeline":[]}}')]);
        $params = ['minutes' => $minutes] + ($bucket === null ? [] : ['bucket' => $bucket]);
        $client->cdn()->securityTimeline('z1', $params);
        $vars = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame($expected, $vars['bucketSeconds']);
    }

    /** The document and variables of the one GraphQL request of the test. */
    private function onlyGraphqlRequest(): array
    {
        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('/graphql', $request->getUri()->getPath());
        return json_decode((string) $request->getBody(), true);
    }

    private static function topRow(string $key, string $label, string $displayLabel, ?array $rule = null): array
    {
        $row = ['key' => $key, 'label' => $label, 'displayLabel' => $displayLabel];
        if ($rule !== null) {
            $row['resolvedRule'] = array_combine(['kind', 'uuid', 'name', 'type'], $rule);
        }
        return $row + ['events' => 1, 'blocked' => 1, 'challenged' => 0, 'monitored' => 0, 'rateLimited' => 0];
    }

    public function testSecurityRankingByReasonTakesTheLabelTheServerResolved(): void
    {
        $top = json_encode(['data' => ['cdnSecurityTop' => [
            self::topRow('rep_firehol', 'rep_firehol', 'Listed by FireHOL level1'),
            self::topRow('blocked_ip', 'blocked_ip', 'blocked_ip'),
        ]]]);
        $client = $this->client([new Response(200, [], $top)]);
        $out = $client->cdn()->securityAnalytics('z1', 'reason');
        $this->assertSame(['Listed by FireHOL level1', 'blocked_ip'], array_column($out['data'], 'label'));
        $this->assertSame(['rep_firehol', 'blocked_ip'], array_column($out['data'], 'key'));

        $body = $this->onlyGraphqlRequest();
        $this->assertStringStartsWith('query CdnSecurityAnalytics(', $body['query']);
        $this->assertStringContainsString('{ key label displayLabel events blocked challenged monitored rateLimited }', $body['query']);
        $this->assertStringNotContainsString('resolvedRule', $body['query']);
    }

    public function testSecurityRankingByRuleTakesTheRuleNameTheServerResolved(): void
    {
        // A rule of the zone by its short and its full matcher, a protection of the platform, a
        // prefix two rules share and a rule deleted since (no name: the key), the managed WAF.
        $customer = ['customer', '3f0c9b1e-5a6d-4c7e-9f21-0a1b2c3d4e5f', 'block-bots', 'firewall_ua'];
        $unknown = ['unknown', null, null, null];
        $top = json_encode(['data' => ['cdnSecurityTop' => [
            self::topRow('r3f0c9b1e', 'r3f0c9b1e', 'block-bots', $customer),
            self::topRow('r3f0c9b1e5a6d4c7e9f210a1b2c3d4e5f_blk', 'r3f0c9b1e5a6d4c7e9f210a1b2c3d4e5f_blk', 'block-bots', $customer),
            self::topRow('bf_js', 'bf_js', 'Bot protection: browser signals', ['system', null, 'Bot protection: browser signals', null]),
            self::topRow('raaaaaaaa', 'raaaaaaaa', 'raaaaaaaa', $unknown),
            self::topRow('r0b0c0d0e_blk', 'r0b0c0d0e_blk', 'r0b0c0d0e_blk', $unknown),
            self::topRow('waf', 'waf', 'waf', ['system', null, null, null]),
        ]]]);
        $client = $this->client([new Response(200, [], $top)]);

        $out = $client->cdn()->securityAnalytics('z1', 'rule', ['minutes' => 30]);
        $this->assertSame(
            ['block-bots', 'block-bots', 'Bot protection: browser signals', 'raaaaaaaa', 'r0b0c0d0e_blk', 'waf'],
            array_column($out['data'], 'label')
        );
        // The rule is not part of the output, as REST gave only the label.
        $this->assertSame(['key', 'label', 'events', 'blocked', 'challenged', 'monitored', 'rate_limited'], array_keys($out['data'][0]));

        // One request: no read of /rules or /waf-rules.
        $body = $this->onlyGraphqlRequest();
        $this->assertStringStartsWith('query CdnSecurityAnalyticsByRule(', $body['query']);
        $this->assertStringContainsString('{ key label displayLabel resolvedRule { kind uuid name type } events blocked challenged monitored rateLimited }', $body['query']);
        $this->assertSame('RULE', $body['variables']['by']);
    }

    public function otherDimensions(): array
    {
        return [
            'ip' => ['ip', '192.0.2.10', '192.0.2.10'],
            'asn keeps the organization' => ['asn', '64496', 'Example Networks'],
            'country' => ['country', 'ES', 'ES'],
            'path' => ['path', '/wp-login.php', '/wp-login.php'],
            'user_agent' => ['user_agent', 'curl/8.14.1', 'curl/8.14.1'],
            'pop' => ['pop', 'BCN01', 'BCN01'],
            'ja4' => ['ja4', 't13d1516h2_8daaf6152771_02713d6af862', 't13d1516h2_8daaf6152771_02713d6af862'],
        ];
    }

    /**
     * For the seven dimensions that are not rule or reason displayLabel is label: the query asks
     * for label alone, so it is the query a server without displayLabel answers (this answer has
     * no displayLabel, as that server gives it).
     *
     * @dataProvider otherDimensions
     */
    public function testSecurityRankingByAnotherDimensionAsksForTheLabelAlone(string $by, string $key, string $label): void
    {
        $row = ['key' => $key, 'label' => $label, 'events' => 3, 'blocked' => 2, 'challenged' => 1, 'monitored' => 0, 'rateLimited' => 0];
        $client = $this->client([new Response(200, [], json_encode(['data' => ['cdnSecurityTop' => [$row]]]))]);
        $out = $client->cdn()->securityAnalytics('z1', $by);
        $this->assertSame(
            [['key' => $key, 'label' => $label, 'events' => 3, 'blocked' => 2, 'challenged' => 1, 'monitored' => 0, 'rate_limited' => 0]],
            $out['data']
        );

        $body = $this->onlyGraphqlRequest();
        $this->assertStringStartsWith('query CdnSecurityAnalytics(', $body['query']);
        $this->assertStringContainsString('{ key label events blocked challenged monitored rateLimited }', $body['query']);
        $this->assertStringNotContainsString('displayLabel', $body['query']);
        $this->assertStringNotContainsString('resolvedRule', $body['query']);
        $this->assertSame(strtoupper($by), $body['variables']['by']);
    }

    /**
     * The summary of the live smoke of 2026-12-15 with status_range=4xx (zone of our own, 7 days):
     * the server wrote the whole rates as integers (0, 100); REST gave 0.0 and 100.0. The period
     * before and the change are floats too, and a change without a period before stays null.
     */
    public function testSummaryRatesAreFloatsAsTheRestRouteGaveThem(): void
    {
        $summary = [
            'totalRequests' => 132, 'totalBandwidth' => 1072237, 'cacheHitRate' => 0, 'errorRate' => 100,
            'cacheHits' => 0, 'cacheMisses' => 33, 'cacheHitBytes' => 0, 'cacheMissBytes' => 17663,
            'cacheByteHitRate' => 0, 'error4xxRate' => 100, 'error5xxRate' => 0, 'from' => 1796721602, 'to' => 1797326372,
            'previous' => ['from' => 1796116832, 'to' => 1796721602, 'totalRequests' => 99, 'totalBandwidth' => 659908, 'cacheHitRate' => 50, 'errorRate' => 0],
            'delta' => ['totalRequestsPct' => 33, 'totalBandwidthPct' => 62.5, 'cacheHitRatePp' => -50, 'errorRatePp' => null],
        ];
        $client = $this->client([new Response(200, [], json_encode(['data' => ['cdnSummary' => $summary]]))]);
        $out = json_decode($client->cdn()->getMetrics('z1', 'summary', ['minutes' => 10080, 'status_range' => '4xx']), true);

        $rates = array_intersect_key($out, array_flip(['cache_hit_rate', 'error_rate', 'cache_byte_hit_rate', 'error_4xx_rate', 'error_5xx_rate']));
        $this->assertSame(
            ['cache_hit_rate' => 0.0, 'error_rate' => 100.0, 'cache_byte_hit_rate' => 0.0, 'error_4xx_rate' => 100.0, 'error_5xx_rate' => 0.0],
            $rates
        );
        $this->assertSame(0, $out['cache_hits']);
        $this->assertSame(50.0, $out['previous']['cache_hit_rate']);
        $this->assertSame(0.0, $out['previous']['error_rate']);
        $this->assertSame(['total_requests_pct' => 33.0, 'total_bandwidth_pct' => 62.5, 'cache_hit_rate_pp' => -50.0, 'error_rate_pp' => null], $out['delta']);
    }

    public function testRequestAndBandwidthSeriesValuesAreFloats(): void
    {
        $series = '{"data":{"cdnRequests":[{"ts":1796116800,"value":1},{"ts":1796117100,"value":0.25}]}}';
        $client = $this->client([new Response(200, [], $series), new Response(200, [], str_replace('cdnRequests', 'cdnBandwidth', $series))]);
        foreach (['requests', 'bandwidth'] as $metric) {
            $out = json_decode($client->cdn()->getMetrics('z1', $metric, ['interval_seconds' => 300]), true);
            $this->assertSame([1.0, 0.25], array_column($out['data'], 'value'), $metric);
        }
    }

    public function testMetricSeriesValuesAreFloats(): void
    {
        $answer = '{"data":{"kubernetesCluster":{"metrics":{"start":1,"end":2,"step":3,"series":[{"name":"nodes_ready","unit":"COUNT","points":[{"ts":1796116800,"value":3},{"ts":1796117100,"value":2.5}]}]}}}}';
        $client = $this->client([new Response(200, [], $answer)]);
        $out = $client->kubernetes()->getMetrics('c1', '1h');
        $this->assertSame([[1796116800, 3.0], [1796117100, 2.5]], $out['metrics']['nodes_ready']);
    }

    /**
     * The usage of the current month of the live smoke of 2026-12-15 (one tier, two of the
     * buckets, names made up): the server wrote the whole figures as integers (0, 5, 20000); REST
     * gave every cost, storage and free tier figure as a float (its response model).
     */
    public function testObjectStorageUsageFiguresAreFloatsAsTheRestRouteGaveThem(): void
    {
        $usage = static function (array $figures): array {
            return array_combine(
                ['storageGibHours', 'storageGibMonth', 'egressBytes', 'cdnBytes', 'classARequests', 'classBRequests', 'classBCdnRequests', 'replicationEgressBytes'],
                $figures
            );
        };
        $tier = 'a1b2c3d4-0000-4000-8000-0000000000a1';
        $answer = ['data' => ['objectStorageUsage' => [
            'period' => '2026-12', 'since' => 1796083200, 'until' => 1797326316, 'metricsAvailable' => true,
            'totalCost' => 1.2447, 'projectedCost' => 2.6818, 'availableMonths' => ['2026-12', '2026-11'],
            'tiers' => [['tier' => ['uuid' => $tier, 'slug' => 'infrequent_access', 'name' => 'Infrequent Access', 'media' => 'hdd']]
                + $usage([302.828922, 0.414834, 123300973429, 5591891, 44968, 22260, 7383, 0])
                + ['cost' => 1.2447, 'projectedCost' => 2.6818, 'freeTier' => [
                    'storageGbMonth' => ['included' => 5, 'used' => 0.414834],
                    'egressGb' => ['included' => 5, 'used' => 5],
                    'requests' => ['included' => 20000, 'used' => 20000],
                ]]],
            'buckets' => [
                ['uuid' => 'a1b2c3d4-0000-4000-8000-00000000b001', 'name' => 'assets-old', 'status' => 'deleted', 'projectId' => null, 'tierUuid' => $tier]
                    + $usage([0, 0, 0, 0, 0, 0, 0, 0]) + ['cost' => 0, 'tags' => []],
                ['uuid' => 'a1b2c3d4-0000-4000-8000-00000000b002', 'name' => 'assets-prod', 'status' => 'active', 'projectId' => '882', 'tierUuid' => $tier]
                    + $usage([12.12838, 0.016614, 13272640883, 5591891, 4083, 9407, 7383, 0]) + ['cost' => 0.1509, 'tags' => []],
            ],
        ]]];
        $client = $this->client([new Response(200, [], json_encode($answer))]);
        $out = $client->objectStorage()->getUsage();

        $this->assertSame(1.2447, $out['total_cost']);
        $this->assertSame(
            ['storage_gb_month' => ['included' => 5.0, 'used' => 0.414834], 'egress_gb' => ['included' => 5.0, 'used' => 5.0], 'requests' => ['included' => 20000.0, 'used' => 20000.0]],
            $out['tiers'][0]['free_tier']
        );
        $this->assertSame(
            ['storage_gib_hours' => 0.0, 'storage_gib_month' => 0.0, 'egress_bytes' => 0, 'cdn_bytes' => 0, 'class_a_requests' => 0,
                'class_b_requests' => 0, 'class_b_cdn_requests' => 0, 'replication_egress_bytes' => 0, 'cost' => 0.0],
            array_diff_key($out['buckets'][0], array_flip(['uuid', 'name', 'status', 'project_id', 'tier_uuid', 'tags']))
        );
        $this->assertSame(0.1509, $out['buckets'][1]['cost']);

        // A month without metrics: the figures are null, as REST gave them.
        $answer['data']['objectStorageUsage']['metricsAvailable'] = false;
        $answer['data']['objectStorageUsage']['totalCost'] = 0;
        $answer['data']['objectStorageUsage']['tiers'][0]['storageGibHours'] = null;
        $answer['data']['objectStorageUsage']['tiers'][0]['freeTier']['egressGb']['used'] = null;
        $client = $this->client([new Response(200, [], json_encode($answer))]);
        $out = $client->objectStorage()->getUsage();
        $this->assertSame(0.0, $out['total_cost']);
        $this->assertNull($out['tiers'][0]['storage_gib_hours']);
        $this->assertNull($out['tiers'][0]['free_tier']['egress_gb']['used']);
    }

    private static function gqlError(array ...$errors): Response
    {
        return new Response(200, [], json_encode(['data' => null, 'errors' => $errors]));
    }

    public function testAnErrorWithoutKnownCodeIs400(): void
    {
        foreach ([[['message' => 'Cannot query field "x"']], [['message' => 'odd', 'extensions' => ['code' => 'SOMETHING_NEW']]]] as $errors) {
            $client = $this->client([self::gqlError(...$errors)]);
            try {
                $client->cdn()->getMetrics('z1', 'top-ips');
                $this->fail('Expected APIError');
            } catch (APIError $e) {
                $this->assertSame(400, $e->getStatusCode());
                $this->assertTrue($e->isBadRequest());
            }
        }
    }

    public function testTheFirstKnownCodeDecidesAndAllMessagesAreKept(): void
    {
        $client = $this->client([self::gqlError(
            ['message' => 'no code'],
            ['message' => 'denied', 'extensions' => ['code' => 'FORBIDDEN']],
            ['message' => 'missing', 'extensions' => ['code' => 'NOT_FOUND']]
        )]);
        try {
            $client->cdn()->getMetrics('z1', 'top-ips');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertSame(403, $e->getStatusCode());
            $this->assertSame('no code; denied; missing', $e->getDetail());
        }
    }

    public function testRateLimitedInTheBodyIsRetriedAfterRetryAfterMs(): void
    {
        $limited = self::gqlError(['message' => 'busy', 'extensions' => ['code' => 'RATE_LIMITED', 'retryAfterMs' => 5]]);
        $client = $this->client([$limited, new Response(200, [], '{"data":{"cdnTopUrls":[]}}')], 2);
        $out = json_decode($client->cdn()->getMetrics('z1', 'top-urls'), true);
        $this->assertSame([], $out['data']);
        $this->assertCount(2, $this->history);
    }

    public function testRateLimitedGivesUpWithRetryAfterWhenRetriesRunOut(): void
    {
        $limited = self::gqlError(['message' => 'budget', 'extensions' => ['code' => 'RATE_LIMITED', 'reason' => 'budget', 'retryAfterMs' => 5]]);
        $client = $this->client([$limited, $limited, $limited], 2);
        try {
            $client->cdn()->getMetrics('z1', 'top-urls');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertTrue($e->isRateLimited());
            $this->assertSame(1, $e->getRetryAfter());
            $this->assertCount(3, $this->history);
        }
    }

    public function testALongRateLimitWaitIsNotRetried(): void
    {
        $limited = self::gqlError(['message' => 'budget', 'extensions' => ['code' => 'RATE_LIMITED', 'retryAfterMs' => 600000]]);
        $client = $this->client([$limited, $limited], 3);
        try {
            $client->cdn()->getMetrics('z1', 'top-urls');
            $this->fail('Expected APIError');
        } catch (APIError $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertSame(600, $e->getRetryAfter());
            $this->assertCount(1, $this->history);
        }
    }
}
