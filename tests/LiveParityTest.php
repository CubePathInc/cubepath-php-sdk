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
 * The REST answers of tests/fixtures/live, captured on the live API: given the GraphQL answer of
 * the same call, the SDK must give the REST answer back, the same values with the same types and
 * in the same order, minus what GraphQL does not return (domain, from, to, and for the security
 * ranking retention_days and visitor_data_visible).
 *
 * The GraphQL answers of the security rankings were not captured (the server had no displayLabel
 * yet): they are written from the contract, displayLabel being the label REST gave. Those cases
 * check the SDK's side only, not that the server's displayLabel is the REST label (see the README
 * of the fixtures).
 */
class LiveParityTest extends TestCase
{
    private const DIR = __DIR__ . '/fixtures/live';

    private array $history = [];

    private function client(string $answer): CubepathClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler([new Response(200, [], $answer)]));
        $stack->push(Middleware::history($this->history));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    public function captures(): array
    {
        $rows = [];
        foreach (glob(self::DIR . '/*', GLOB_ONLYDIR) as $dir) {
            $rows[basename($dir)] = [basename($dir)];
        }
        return $rows;
    }

    public function testThereAreCaptures(): void
    {
        $this->assertNotEmpty($this->captures());
    }

    /**
     * @dataProvider captures
     */
    public function testGivesTheLiveRestAnswer(string $id): void
    {
        $request = json_decode((string) file_get_contents(self::DIR . "/{$id}/rest.request.json"), true);
        $rest = json_decode((string) file_get_contents(self::DIR . "/{$id}/rest.response.json"), true);
        $answer = (string) file_get_contents(self::DIR . "/{$id}/graphql.response.json");

        $this->assertSame('GET', $request['method']);
        $this->assertSame(1, preg_match('#^/cdn/zones/([^/]+)/(?:metrics/(.+)|security-analytics)$#', $request['path'], $m));
        $query = $request['query'];

        $client = $this->client($answer);
        if (isset($m[2])) {
            $actual = json_decode($client->cdn()->getMetrics($m[1], $m[2], $query), true);
        } else {
            $actual = $client->cdn()->securityAnalytics($m[1], $query['by'], $query);
        }

        // One request, for the same window.
        $this->assertCount(1, $this->history);
        $variables = json_decode((string) $this->history[0]['request']->getBody(), true)['variables'];
        $this->assertSame($m[1], $variables['zoneUuid']);
        $this->assertSame($query['minutes'], $variables['minutes']);
        if (isset($query['interval_seconds'])) {
            $this->assertSame($query['interval_seconds'], $variables['intervalSeconds']);
        }
        if (isset($query['by'])) {
            $this->assertSame(strtoupper($query['by']), $variables['by']);
        }

        unset($rest['domain'], $rest['from'], $rest['to'], $rest['retention_days'], $rest['visitor_data_visible']);
        $this->assertSame($rest, $actual, "output of {$id}");
    }
}
