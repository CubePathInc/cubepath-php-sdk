<?php

namespace Cubepath\Tests;

use Cubepath\CubepathClient;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Contract tests: for each route of tests/fixtures/restshape the SDK method, called with the REST
 * inputs of the fixture, must send the GraphQL query and variables of the fixture and, given the
 * GraphQL answer of the fixture, return what the REST route answered.
 *
 * The REST keys that GraphQL cannot give (see the README, "GraphQL transport") are listed in
 * OMITTED and are the only ones allowed to differ.
 */
class RestShapeContractTest extends TestCase
{
    private const DIR = __DIR__ . '/fixtures/restshape';

    /** Top level REST keys the GraphQL transport does not return, per route. */
    private const OMITTED = [
        'cdn-metrics-summary' => ['domain'],
        'cdn-security-analytics' => ['domain', 'retention_days', 'visitor_data_visible'],
        'cdn-security-analytics-rule' => ['domain', 'retention_days', 'visitor_data_visible'],
        'cdn-security-timeline' => [],
        'ddos-traffic-capture' => [],
        'ddos-traffic-stats' => [],
        'kubernetes-metrics' => [],
        'kubernetes-node-metrics' => [],
        'managed-database-metrics' => [],
        'object-storage-event-deliveries' => [],
        'object-storage-usage' => [],
    ];

    private array $history = [];

    private function client(array $bodies): CubepathClient
    {
        $this->history = [];
        $queue = array_map(function ($b) {
            return new Response(200, [], $b);
        }, $bodies);
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->history));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    private static function read(string $id, string $file): string
    {
        return (string) file_get_contents(self::DIR . "/{$id}/{$file}");
    }

    private static function json(string $id, string $file): array
    {
        return json_decode(self::read($id, $file), true);
    }

    private static function squash(string $text): string
    {
        return preg_replace('/\s+/', '', $text);
    }

    public function routes(): array
    {
        $index = json_decode((string) file_get_contents(self::DIR . '/index.json'), true);
        $rows = [];
        foreach ($index['routes'] as $route) {
            $rows[$route['id']] = [$route['id']];
        }
        return $rows;
    }

    public function testEveryRouteOfTheIndexIsCovered(): void
    {
        $this->assertNotEmpty($this->routes());
        foreach (array_keys($this->routes()) as $id) {
            $this->assertDirectoryExists(self::DIR . '/' . $id);
        }
    }

    /**
     * @dataProvider routes
     */
    public function testRouteGivesTheRestShape(string $id): void
    {
        $request = self::json($id, 'rest.request.json');
        $rest = self::json($id, 'rest.response.json');
        $answer = self::read($id, 'graphql.response.json');
        $expectedQuery = self::read($id, 'graphql.query.graphql');
        $sent = [$answer];

        if ($id === 'kubernetes-node-metrics') {
            // The fixture does not select allocatable; its numbers assume 2000 millicores (derived_numbers).
            $doc = json_decode($answer, true);
            $doc['data']['kubernetesCluster']['nodes'][0]['allocatable'] = ['cpuM' => 2000];
            $sent = [json_encode($doc)];
            $expectedQuery = str_replace('name metrics(', 'name allocatable { cpuM } metrics(', preg_replace('/\s+/', ' ', $expectedQuery));
        }
        if ($id === 'object-storage-event-deliveries') {
            $sent[] = '[{"uuid":"a1b2c3d4-0000-4000-8000-00000000b001","name":"assets-prod"}]';
        }

        $client = $this->client($sent);
        $actual = $this->call($client, $id, $request);

        // Exactly the requests answered above: no other read (the security ranking by rule names
        // its rules from displayLabel, with no read of the rules of the zone).
        $this->assertCount(count($sent), $this->history, "requests of {$id}");

        // One GraphQL POST with the query and variables of the fixture, token and client headers.
        $graphql = $this->history[0]['request'];
        $this->assertSame('POST', $graphql->getMethod());
        $this->assertSame('/graphql', $graphql->getUri()->getPath());
        $this->assertSame('Bearer test-token-123', $graphql->getHeaderLine('Authorization'));
        $this->assertStringStartsWith('cubepath-php-sdk/', $graphql->getHeaderLine('X-CubePath-Client'));
        $this->assertStringStartsWith('cubepath-sdk-php/', $graphql->getHeaderLine('User-Agent'));
        $body = json_decode((string) $graphql->getBody(), true);
        $this->assertSame(self::squash($expectedQuery), self::squash($body['query']), "query of {$id}");
        $this->assertEquals(self::json($id, 'graphql.variables.json'), $body['variables'], "variables of {$id}");

        // Same output as REST, minus what GraphQL cannot give.
        $omitted = self::OMITTED[$id] ?? ['domain', 'from', 'to'];
        if (array_keys($rest) !== range(0, count($rest) - 1)) {
            foreach ($omitted as $key) {
                unset($rest[$key]);
            }
        }
        $this->assertEquals($rest, $actual, "output of {$id}");
        if (array_keys($rest) !== range(0, count($rest) - 1)) {
            $this->assertSame(array_keys($rest), array_keys($actual), "key order of {$id}");
        }
    }

    private function call(CubepathClient $client, string $id, array $request): array
    {
        $path = $request['path'];
        $query = $request['query'] ?? [];
        $body = $request['body'] ?? [];

        if (strpos($id, 'cdn-metrics-') === 0) {
            preg_match('#/cdn/zones/([^/]+)/metrics/(.+)$#', $path, $m);
            return json_decode($client->cdn()->getMetrics($m[1], $m[2], $query), true);
        }
        switch ($id) {
            case 'cdn-security-analytics':
            case 'cdn-security-analytics-rule':
                preg_match('#/cdn/zones/([^/]+)/#', $path, $m);
                return $client->cdn()->securityAnalytics($m[1], $query['by'], $query);
            case 'cdn-security-timeline':
                preg_match('#/cdn/zones/([^/]+)/#', $path, $m);
                return $client->cdn()->securityTimeline($m[1], $query);
            case 'ddos-traffic-capture':
                return $client->ddosMitigation()->queryTrafficCapture($body);
            case 'ddos-traffic-stats':
                return $client->ddosMitigation()->getTrafficStats($body);
            case 'kubernetes-metrics':
                preg_match('#^/kubernetes/([^/]+)/metrics$#', $path, $m);
                return $client->kubernetes()->getMetrics($m[1], $query['time_range']);
            case 'kubernetes-node-metrics':
                preg_match('#^/kubernetes/([^/]+)/nodes/([^/]+)/metrics$#', $path, $m);
                return $client->kubernetes()->getNodeMetrics($m[1], $m[2], $query['time_range']);
            case 'managed-database-metrics':
                preg_match('#^/managed-databases/([^/]+)/metrics$#', $path, $m);
                return $client->managedDatabases()->getMetrics($m[1], explode(',', $query['metrics']), $query['time_range']);
            case 'object-storage-event-deliveries':
                preg_match('#/event-destinations/([^/]+)/deliveries$#', $path, $m);
                return $client->objectStorage()->listEventDeliveries($m[1], $query);
            case 'object-storage-usage':
                return $client->objectStorage()->getUsage($query);
        }
        $this->fail("no call for {$id}");
    }

    public function testNoRestRequestWhenTheRouteMoved(): void
    {
        $client = $this->client(['{"data":{"cdnTopUrls":[]}}']);
        $client->cdn()->getMetrics('z1', 'top-urls');
        $this->assertCount(1, $this->history);
        $this->assertSame('/graphql', $this->history[0]['request']->getUri()->getPath());
    }
}
