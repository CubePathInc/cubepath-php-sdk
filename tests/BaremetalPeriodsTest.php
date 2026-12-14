<?php

namespace Cubepath\Tests;

use Cubepath\CubepathClient;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class BaremetalPeriodsTest extends TestCase
{
    private array $history = [];

    private function client(array $responses): CubepathClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    private function json(array $data): Response
    {
        return new Response(200, [], json_encode($data));
    }

    private function sent(): \Psr\Http\Message\RequestInterface
    {
        return $this->history[0]['request'];
    }

    public function testModelsExposePrices(): void
    {
        $client = $this->client([$this->json(['locations' => [['models' => [[
            'model_name' => 'c1.metal.plus',
            'price' => 100.0,
            'discount_value' => 0.0,
            'discount_type' => 'fixed',
            'prices' => [
                ['period' => 'monthly', 'months' => 1, 'price' => 100.0, 'setup_fee' => 0.0, 'monthly_equivalent' => 100.0, 'discount_percent' => 0],
                ['period' => 'yearly', 'months' => 12, 'price' => 1000.0, 'setup_fee' => 0.0, 'monthly_equivalent' => 83.33, 'discount_percent' => 16.67],
            ],
        ]]]]])]);

        $models = $client->baremetal()->models();
        $prices = $models['locations'][0]['models'][0]['prices'];

        $this->assertCount(2, $prices);
        $this->assertSame('yearly', $prices[1]['period']);
        $this->assertSame(12, $prices[1]['months']);
        $this->assertEquals(1000.0, $prices[1]['price']);
    }

    public function testDeploySendsBillingPeriodAndPaymentMethod(): void
    {
        $client = $this->client([$this->json(['task_id' => 'abc'])]);

        $client->baremetal()->deploy(7, [
            'model_name' => 'm',
            'billing_period' => 'quarterly',
            'payment_method' => 'card',
        ]);

        $body = json_decode((string) $this->sent()->getBody(), true);
        $this->assertSame('/baremetal/deploy/7', $this->sent()->getUri()->getPath());
        $this->assertSame('quarterly', $body['billing_period']);
        $this->assertSame('card', $body['payment_method']);
        $this->assertFalse($this->sent()->hasHeader('Idempotency-Key'));
    }

    public function testBankTransferSendsGivenIdempotencyKey(): void
    {
        $client = $this->client([$this->json(['status' => 'awaiting_payment'])]);

        $client->baremetal()->deploy(7, ['model_name' => 'm', 'payment_method' => 'bank_transfer'], 'my-key-1');

        $this->assertSame('my-key-1', $this->sent()->getHeaderLine('Idempotency-Key'));
        $body = json_decode((string) $this->sent()->getBody(), true);
        $this->assertSame('bank_transfer', $body['payment_method']);
        $this->assertArrayNotHasKey('idempotency_key', $body);
    }

    public function testIdempotencyKeyInParamsGoesToHeaderNotBody(): void
    {
        $client = $this->client([$this->json([])]);

        $client->baremetal()->deploy(7, ['payment_method' => 'bank_transfer', 'idempotency_key' => 'k2']);

        $this->assertSame('k2', $this->sent()->getHeaderLine('Idempotency-Key'));
        $this->assertArrayNotHasKey('idempotency_key', json_decode((string) $this->sent()->getBody(), true));
    }

    public function testBankTransferGeneratesIdempotencyKey(): void
    {
        $client = $this->client([$this->json([]), $this->json([])]);

        $client->baremetal()->deploy(7, ['payment_method' => 'bank_transfer']);
        $client->baremetal()->deploy(7, ['payment_method' => 'bank_transfer']);

        $k1 = $this->history[0]['request']->getHeaderLine('Idempotency-Key');
        $k2 = $this->history[1]['request']->getHeaderLine('Idempotency-Key');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $k1);
        $this->assertNotSame($k1, $k2);
    }

    public function testBankTransferAnswerIsParsed(): void
    {
        $client = $this->client([$this->json([
            'status' => 'awaiting_payment',
            'invoice_number' => 'INV-1',
            'due_date' => '2026-12-17',
            'total' => 300.0,
            'currency' => 'USD',
            'bank_info' => null,
            'task_id' => 't1',
            'billing_period' => 'quarterly',
            'period_months' => 3,
            'period_price' => 300.0,
            'monthly_price' => 100.0,
            'setup_fee' => 0.0,
        ])]);

        $r = $client->baremetal()->deploy(7, ['payment_method' => 'bank_transfer', 'billing_period' => 'quarterly']);

        $this->assertSame('awaiting_payment', $r['status']);
        $this->assertSame('INV-1', $r['invoice_number']);
        $this->assertNull($r['bank_info']);
        $this->assertSame(3, $r['period_months']);
    }
}
