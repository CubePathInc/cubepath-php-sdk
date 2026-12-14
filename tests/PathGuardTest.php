<?php

namespace Cubepath\Tests;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Middleware;
use Cubepath\CubepathClient;

class PathGuardTest extends TestCase
{
    private array $requestHistory = [];

    private function createClient(): CubepathClient
    {
        $this->requestHistory = [];
        $mock = new MockHandler(array_fill(0, 20, new Response(200, [], '[]')));
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->requestHistory));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'base_url' => 'https://api.cubepath.com',
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    public function validPaths(): array
    {
        return [
            'uuid' => ['/cdn/zones/123e4567-e89b-12d3-a456-426614174000'],
            'dotted name' => ['/a/my.bucket'],
            'cidr' => ['/ddos/10.0.0.0/24'],
            'query' => ['/a/b?x=1'],
            'empty query' => ['/a/b?'],
            'encoded slash' => ['/a/b%2Fc'],
            'encoded space' => ['/a/b%20c'],
        ];
    }

    /** @dataProvider validPaths */
    public function testValidPathsAreRequested(string $path): void
    {
        $client = $this->createClient();
        $client->delete($path);
        $this->assertCount(1, $this->requestHistory);
    }

    public function testCidrBuiltByServiceIsRequested(): void
    {
        $client = $this->createClient();
        $client->get('/ddos/' . str_replace('%2F', '/', rawurlencode('10.0.0.0/24')));
        $this->assertCount(1, $this->requestHistory);
    }

    public function invalidPaths(): array
    {
        $paths = [
            '/cdn/zones/../organization',
            '/cdn/zones/%2e%2e/x',
            '/cdn/zones/%2E./x',
            '/cdn/zones/.%2e/x',
            '/cdn/zones/./x',
            '/a/b#c',
            '/a/b%23c',
            '/a\\b',
            '/a%5Cb',
            '/a%5cb',
            '/a b',
            "/a\nb",
            '/a%0Ab',
            '/a%00b',
            '/a%7Fb',
            'a/b',
            '',
        ];
        $out = [];
        foreach ($paths as $p) {
            $out[json_encode($p)] = [$p];
        }
        return $out;
    }

    /** @dataProvider invalidPaths */
    public function testInvalidPathsAreRejectedBeforeAnyRequest(string $path): void
    {
        $client = $this->createClient();
        foreach (['get', 'delete', 'getRaw'] as $method) {
            try {
                $client->$method($path);
                $this->fail("{$method} accepted {$path}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid request path', $e->getMessage());
            }
        }
        $this->assertCount(0, $this->requestHistory);
    }

    public function testWritesAreGuarded(): void
    {
        $client = $this->createClient();
        $calls = [
            fn () => $client->post('/a/../b', []),
            fn () => $client->postOnce('/a/../b', []),
            fn () => $client->put('/a/../b', []),
            fn () => $client->patch('/a/../b', []),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('traversal accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid request path', $e->getMessage());
            }
        }
        $this->assertCount(0, $this->requestHistory);
    }

    public function testAiGatewayUrlsAreGuarded(): void
    {
        $client = $this->createClient();
        $base = $client->getAIGatewayBaseUrl();
        $client->requestWithUrl('GET', $base . '/models');
        $this->assertCount(1, $this->requestHistory);

        $this->expectException(\InvalidArgumentException::class);
        try {
            $client->requestWithUrl('GET', $base . '/models/../x');
        } finally {
            $this->assertCount(1, $this->requestHistory);
        }
    }
}
