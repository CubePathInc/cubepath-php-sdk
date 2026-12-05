<?php

namespace Cubepath\Tests;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Middleware;
use Cubepath\APIError;
use Cubepath\CubepathClient;

class KubernetesKubeconfigRegenerateTest extends TestCase
{
    private array $requestHistory = [];

    private function createClient(array $responses): CubepathClient
    {
        $this->requestHistory = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requestHistory));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    public function testRegenerateKubeconfigPostsWithoutBody(): void
    {
        $client = $this->createClient([
            new Response(202, [], '{"detail":"Kubeconfig regeneration started","mode":"regenerate","base_generation":3}'),
        ]);

        $r = $client->kubernetes()->regenerateKubeconfig('k1');

        $request = $this->requestHistory[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/kubernetes/k1/kubeconfig/regenerate', $request->getUri()->getPath());
        $this->assertSame('', (string) $request->getBody());
        $this->assertSame('regenerate', $r['mode']);
        $this->assertSame(3, $r['base_generation']);
    }

    public function testClusterDetailCarriesCredential(): void
    {
        $client = $this->createClient([
            new Response(200, [], '{"uuid":"k1","credential":{"generation":4,"issued_at":null,"expires_at":null,"regenerating":false,"revoke_pending":true,"legacy_valid_until":null}}'),
        ]);

        $c = $client->kubernetes()->get('k1');

        $this->assertSame(4, $c['credential']['generation']);
        $this->assertFalse($c['credential']['regenerating']);
    }

    public function testCooldownIsRateLimited(): void
    {
        $client = $this->createClient([new Response(429, [], '{"detail":"Cooldown"}')]);

        try {
            $client->kubernetes()->regenerateKubeconfig('k1');
            $this->fail('expected APIError');
        } catch (APIError $e) {
            $this->assertTrue($e->isRateLimited());
        }
    }

    public function testNeverRetriedWithDefaultMaxRetries(): void
    {
        foreach ([429, 503] as $status) {
            $history = [];
            $stack = HandlerStack::create(new MockHandler([
                new Response($status, [], '{"detail":"x"}'),
                new Response(202, [], '{"detail":"ok","mode":"regenerate","base_generation":1}'),
            ]));
            $stack->push(Middleware::history($history));
            $client = new CubepathClient('test-token-123', [
                'http_client' => new HttpClient(['handler' => $stack]),
                'rate_limit_per_sec' => 1000,
                'retry_wait_min' => 0.001,
                'retry_wait_max' => 0.001,
            ]);

            try {
                $client->kubernetes()->regenerateKubeconfig('k1');
                $this->fail('expected APIError');
            } catch (APIError $e) {
                $this->assertSame($status, $e->getStatusCode());
            }
            $this->assertCount(1, $history);
        }
    }
}
