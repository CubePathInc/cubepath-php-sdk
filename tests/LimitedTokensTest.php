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

class LimitedTokensTest extends TestCase
{
    private array $history = [];

    private function client(array $responses): CubepathClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new CubepathClient('tok', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'base_url' => 'https://api.cubepath.com',
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    private const LIMITED = ['X-CubePath-Limited' => 'projects'];

    public function testLimitedIsNotedOnAnErrorAndKept(): void
    {
        $c = $this->client([new Response(403, self::LIMITED, '{"detail":"no"}'), new Response(200, [], '[]')]);
        $this->assertFalse($c->isLimited());
        try {
            $c->floatingIPs()->list();
            $this->fail('expected a 403');
        } catch (APIError $e) {
            $this->assertTrue($e->isForbidden());
            $this->assertFalse($e->isNotFound());
        }
        $this->assertTrue($c->isLimited());
        $c->projects()->list();
        $this->assertTrue($c->isLimited());
    }

    public function testNotLimitedWithoutTheHeader(): void
    {
        $c = $this->client([new Response(200, [], '[]')]);
        $c->projects()->list();
        $this->assertFalse($c->isLimited());
    }

    /** @dataProvider limitedFlag */
    public function testGetNotFoundIsATyped404(bool $limited): void
    {
        $headers = $limited ? self::LIMITED : [];
        $c = $this->client([
            new Response(200, $headers, '[]'),
            new Response(200, $headers, '[]'),
            new Response(200, $headers, '[]'),
            new Response(200, $headers, '[]'),
        ]);
        $c->projects()->list();
        $calls = [
            fn () => $c->vps()->get(7),
            fn () => $c->projects()->get(7),
            fn () => $c->baremetal()->get('6f1c2a0e-8b1d-4c63-9e1f-0a5b7d3c9e11'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('expected a 404');
            } catch (APIError $e) {
                $this->assertTrue($e->isNotFound());
                $this->assertInstanceOf(\RuntimeException::class, $e);
                $this->assertSame($limited, strpos($e->getDetail(), 'outside the projects') !== false);
            }
        }
    }

    public function limitedFlag(): array
    {
        return ['plain token' => [false], 'limited token' => [true]];
    }

    public function testAccountMeReadsTheProjectAccess(): void
    {
        $body = json_encode([
            'id' => 3,
            'role' => 'collaborator',
            'project_access' => [
                'mode' => 'selected',
                'projects' => [['id' => 5, 'name' => 'web', 'role' => 'editor']],
                'token_limited' => true,
            ],
        ]);
        $c = $this->client([new Response(200, self::LIMITED, $body)]);
        $me = $c->account()->me();
        $this->assertSame('GET', $this->history[0]['request']->getMethod());
        $this->assertSame('/account/me', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame('selected', $me['project_access']['mode']);
        $this->assertTrue($me['project_access']['token_limited']);
        $this->assertTrue($c->isLimited());
    }
}
