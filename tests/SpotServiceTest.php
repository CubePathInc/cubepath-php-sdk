<?php

namespace Cubepath\Tests;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Middleware;
use Cubepath\CubepathClient;
use Cubepath\Services\SpotService;
use Cubepath\Webhooks;

class SpotServiceTest extends TestCase
{
    private array $requestHistory = [];

    private function createClient(array $bodies): CubepathClient
    {
        $this->requestHistory = [];
        $responses = array_map(fn ($b) => new Response(200, [], $b), $bodies);
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->requestHistory));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    private function route(int $i): string
    {
        $r = $this->requestHistory[$i]['request'];
        $q = $r->getUri()->getQuery();
        return $r->getMethod() . ' ' . $r->getUri()->getPath() . ($q ? '?' . $q : '');
    }

    private function body(int $i): array
    {
        return json_decode((string) $this->requestHistory[$i]['request']->getBody(), true);
    }

    public function testVpsSpot(): void
    {
        $notice = [
            'interruption' => [
                'id' => '6f1c2a0e-8b1d-4c63-9e1f-0a5b7d3c9e11',
                'action' => 'delete',
                'notice_at' => '2026-12-10T10:00:00Z',
                'action_at' => '2026-12-10T10:02:00Z',
                'hard_stop_at' => '2026-12-10T10:02:30Z',
            ],
            'interruption_risk' => 'normal',
        ];
        $page = [
            'interruptions' => [[
                'id' => '6f1c2a0e-8b1d-4c63-9e1f-0a5b7d3c9e11', 'vps_id' => 12345, 'vps_name' => 'worker-7',
                'plan_name' => 'gp.small.spot', 'location' => 'Miami', 'project_id' => 7, 'kubernetes' => null,
                'action' => 'delete', 'state' => 'notified', 'notice_at' => '2026-12-10T10:00:00Z',
                'action_at' => '2026-12-10T10:02:00Z', 'hard_stop_at' => '2026-12-10T10:02:30Z', 'completed_at' => null,
            ]],
            'next_before' => null,
        ];
        $client = $this->createClient([json_encode($notice), json_encode($page), json_encode($page)]);

        $spot = $client->vps()->spot(12345);
        $this->assertEquals('delete', $spot['interruption']['action']);
        $this->assertEquals('normal', $spot['interruption_risk']);

        $res = $client->vps()->spotInterruptions(12345, ['state' => 'notified', 'limit' => 10, 'before' => '2026-12-11T00:00:00Z']);
        $this->assertEquals('worker-7', $res['interruptions'][0]['vps_name']);
        $this->assertNull($res['next_before']);
        $client->vps()->spotInterruptions(12345);

        $this->assertEquals('GET /vps/12345/spot', $this->route(0));
        $this->assertEquals(
            'GET /vps/12345/spot/interruptions?state=notified&limit=10&before=2026-12-11T00%3A00%3A00Z',
            $this->route(1)
        );
        $this->assertEquals('GET /vps/12345/spot/interruptions', $this->route(2));
    }

    public function testSpotRoutes(): void
    {
        $rule = ['uuid' => 'r1', 'name' => 'failover', 'destination_uuid' => 'd1', 'events' => ['vps.spot.interrupted'], 'enabled' => true];
        $client = $this->createClient([
            '{"interruptions":[],"next_before":null}',
            json_encode(['generated_at' => '2026-12-10T10:00:00Z', 'window_days' => 30, 'plans' => [[
                'plan_name' => 'gp.small.spot', 'location' => 'Miami', 'available' => true, 'interruptions_30d' => 3,
                'instance_months_30d' => 412.5, 'interruption_rate_30d' => 0.0073, 'interruption_band' => '<5%',
            ]]]),
            '{"interruptions":[],"next_before":null}',
            json_encode([$rule]),
            json_encode($rule),
            json_encode($rule),
            '{"detail":"deleted"}',
        ]);
        $spot = $client->spot();
        $this->assertInstanceOf(SpotService::class, $spot);
        $this->assertSame($spot, $client->spot());

        $spot->listInterruptions(['state' => 'cancelled', 'project_id' => 7, 'vps_id' => 12345, 'since' => '2026-12-01T00:00:00Z', 'limit' => 5]);
        $cap = $spot->capacity(['location' => 'Miami', 'plan_name' => 'gp.small.spot']);
        $this->assertEquals('<5%', $cap['plans'][0]['interruption_band']);
        $spot->listInterruptions();
        $this->assertCount(1, $spot->listEventRules());
        $created = $spot->createEventRule([
            'name' => 'failover',
            'destination_uuid' => 'd1',
            'events' => [SpotService::EVENT_INTERRUPTION_NOTICE, SpotService::EVENT_INTERRUPTED],
            'project_id' => null,
            'enabled' => true,
        ]);
        $this->assertEquals('r1', $created['uuid']);
        $spot->updateEventRule('r1', ['enabled' => false]);
        $spot->deleteEventRule('r1');

        $this->assertEquals(
            'GET /spot/interruptions?state=cancelled&project_id=7&vps_id=12345&since=2026-12-01T00%3A00%3A00Z&limit=5',
            $this->route(0)
        );
        $this->assertEquals('GET /spot/capacity?location=Miami&plan_name=gp.small.spot', $this->route(1));
        $this->assertEquals('GET /spot/interruptions', $this->route(2));
        $this->assertEquals('GET /spot/event-rules', $this->route(3));
        $this->assertEquals('POST /spot/event-rules', $this->route(4));
        $this->assertEquals('PUT /spot/event-rules/r1', $this->route(5));
        $this->assertEquals('DELETE /spot/event-rules/r1', $this->route(6));
        $this->assertEquals(
            ['vps.spot.interruption_notice', 'vps.spot.interrupted'],
            $this->body(4)['events']
        );
        $this->assertArrayHasKey('project_id', $this->body(4));
        $this->assertEquals(['enabled' => false], $this->body(5));
    }

    public function testEventConstantsAndWebhookSignature(): void
    {
        $this->assertEquals('vps.spot.interruption_risk', SpotService::EVENT_INTERRUPTION_RISK);
        $this->assertEquals('vps.spot.interruption_cancelled', SpotService::EVENT_INTERRUPTION_CANCELLED);

        // A spot event is signed like any storage event: same HMAC over timestamp + "." + body.
        $secret = 'whsec_spot';
        $ts = '1790000000';
        $body = '{"id":"evt_6f1c2a0e8b1d4c639e1f0a5b7d3c9e11","type":"vps.spot.interruption_notice","data":{"vps_id":12345}}';
        $sig = hash_hmac('sha256', $ts . '.' . $body, $secret);
        Webhooks::verifyStorageEventSignature($secret, $ts, $body, 'v1=' . $sig, 300, 1790000000);
        $this->expectException(\Cubepath\StorageEventSignatureException::class);
        Webhooks::verifyStorageEventSignature($secret, $ts, $body . ' ', 'v1=' . $sig, 300, 1790000000);
    }

    public function testErrorsPropagateAsApiError(): void
    {
        $this->requestHistory = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(404, [], '{"detail":"not a spot instance","code":"vps.spot.not_spot"}'),
            new Response(400, [], '{"detail":"invalid events"}'),
        ]));
        $client = new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);

        try {
            $client->vps()->spot(1);
            $this->fail('APIError expected');
        } catch (\Cubepath\APIError $e) {
            $this->assertEquals(404, $e->getCode());
        }
        $this->expectException(\Cubepath\APIError::class);
        $client->spot()->createEventRule(['name' => 'x', 'destination_uuid' => 'd', 'events' => ['bad']]);
    }

    public function testRuleUuidIsUrlEncoded(): void
    {
        $client = $this->createClient(['{"uuid":"a/b c"}', '{"detail":"deleted"}']);
        $client->spot()->updateEventRule('a/b c', ['enabled' => true]);
        $client->spot()->deleteEventRule('a/b?c');
        $this->assertEquals('PUT /spot/event-rules/a%2Fb%20c', $this->requestHistory[0]['request']->getMethod() . ' ' . $this->requestHistory[0]['request']->getUri()->getPath());
        $this->assertEquals('/spot/event-rules/a%2Fb%3Fc', $this->requestHistory[1]['request']->getUri()->getPath());
    }
}
