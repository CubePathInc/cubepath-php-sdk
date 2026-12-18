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

class ManagedDatabaseServiceTest extends TestCase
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

    private function lastRequest(): \GuzzleHttp\Psr7\Request
    {
        return end($this->requestHistory)['request'];
    }

    private function lastBody()
    {
        return json_decode((string) $this->lastRequest()->getBody(), true);
    }

    public function testListPlansWithEngine(): void
    {
        $client = $this->createClient([new Response(200, [], '[{"location_name":"eu-bcn-1","plans":[{"uuid":"p1"}]}]')]);
        $plans = $client->managedDatabases()->listPlans('postgresql');

        $this->assertEquals('/managed-database-plans/', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals('engine=postgresql', $this->lastRequest()->getUri()->getQuery());
        $this->assertEquals('p1', $plans[0]['plans'][0]['uuid']);
    }

    public function testInstanceLifecycle(): void
    {
        $client = $this->createClient([
            new Response(201, [], '{"uuid":"m1","status":"provisioning"}'),
            new Response(200, [], '[{"uuid":"m1"}]'),
            new Response(200, [], '{"uuid":"m1","plan":{"uuid":"p1"}}'),
            new Response(200, [], '{"detail":"Managed database updated successfully"}'),
            new Response(200, [], '{"detail":"Managed database protection enabled"}'),
            new Response(200, [], '{"detail":"Managed database scaling initiated","replicas":3}'),
            new Response(200, [], '{"detail":"Managed database deletion initiated"}'),
        ]);
        $md = $client->managedDatabases();

        $created = $md->create(['project_id' => 1, 'name' => 'db', 'engine' => 'postgresql', 'version' => '17.5.0', 'plan_uuid' => 'p1', 'replicas' => 2]);
        $this->assertEquals('POST', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(2, $this->lastBody()['replicas']);
        $this->assertEquals('provisioning', $created['status']);

        $md->list();
        $this->assertEquals('/managed-databases/', $this->lastRequest()->getUri()->getPath());

        $this->assertEquals('p1', $md->get('m1')['plan']['uuid']);
        $this->assertEquals('/managed-databases/m1', $this->lastRequest()->getUri()->getPath());

        $md->update('m1', ['label' => 'prod']);
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals(['label' => 'prod'], $this->lastBody());

        $md->protection('m1', true);
        $this->assertEquals('/managed-databases/m1/protection', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(['enabled' => true], $this->lastBody());

        $md->scale('m1', ['replicas' => 3]);
        $this->assertEquals('/managed-databases/m1/scale', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(['replicas' => 3], $this->lastBody());

        $md->delete('m1');
        $this->assertEquals('DELETE', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1', $this->lastRequest()->getUri()->getPath());
    }

    public function testCredentialsConfigAndMetrics(): void
    {
        $client = $this->createClient([
            new Response(200, [], '{"host":"h","port":5432,"uri":"postgresql://u:p@h:5432"}'),
            new Response(200, [], '{"detail":"Credentials rotation initiated.","uuid":"m1"}'),
            new Response(200, [], '{"engine":"postgresql","params":{}}'),
            new Response(200, [], '{"detail":"ok","requires_restart":[]}'),
        ]);
        $md = $client->managedDatabases();

        $plain = $md->getCredentials('m1');
        $this->assertEquals(5432, $plain['port']);
        $this->assertNull($plain['schema_registry_url']);
        $this->assertEquals('/managed-databases/m1/credentials', $this->lastRequest()->getUri()->getPath());

        $md->rotateCredentials('m1');
        $this->assertEquals('POST', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1/credentials/rotate', $this->lastRequest()->getUri()->getPath());

        $md->getConfig('m1');
        $this->assertEquals('/managed-databases/m1/config', $this->lastRequest()->getUri()->getPath());

        $md->updateConfig('m1', ['work_mem' => 8192]);
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals(['params' => ['work_mem' => 8192]], $this->lastBody());
    }

    public function testMetricsAreReadOverGraphql(): void
    {
        $answer = '{"data":{"managedDatabase":{"metrics":{"start":1,"end":2,"step":30,"series":['
            . '{"name":"up","unit":"RATIO","points":[]},{"name":"cpu","unit":"RATIO","points":[{"ts":1,"value":0.5}]}]}}}}';
        $client = $this->createClient([new Response(200, [], $answer), new Response(200, [], $answer)]);
        $md = $client->managedDatabases();

        $out = $md->getMetrics('m1');
        $this->assertSame(['start' => 1, 'end' => 2, 'step' => 30, 'metrics' => ['up' => [], 'cpu' => [[1, 0.5]]]], $out);
        $this->assertEquals('POST', $this->lastRequest()->getMethod());
        $this->assertEquals('/graphql', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(['uuid' => 'm1', 'range' => 'H1'], $this->lastBody()['variables']);

        $md->getMetrics('m1', ['cpu', 'memory'], '7d');
        $this->assertEquals(['uuid' => 'm1', 'range' => 'D7', 'metrics' => ['cpu', 'memory']], $this->lastBody()['variables']);
    }

    public function testMetricsOfAnUnknownInstanceAndErrors(): void
    {
        $client = $this->createClient([
            new Response(200, [], '{"data":{"managedDatabase":null}}'),
            new Response(200, [], '{"data":null,"errors":[{"message":"Metric \'x\' is not supported.","extensions":{"code":"BAD_USER_INPUT"}}]}'),
            new Response(200, [], '{"data":null,"errors":[{"message":"down","extensions":{"code":"METRICS_UNAVAILABLE"}}]}'),
        ]);
        $md = $client->managedDatabases();
        foreach ([[[], 404], [['x'], 400], [[], 503]] as [$names, $status]) {
            try {
                $md->getMetrics('m1', $names);
                $this->fail('expected an APIError');
            } catch (APIError $e) {
                $this->assertSame($status, $e->getStatusCode());
            }
        }
    }

    public function testDatabasesAndUsers(): void
    {
        $client = $this->createClient([
            new Response(201, [], '{"uuid":"d1","status":"pending"}'),
            new Response(200, [], '[{"uuid":"d1","name":"app"}]'),
            new Response(200, [], '{"detail":"deleted"}'),
            new Response(201, [], '{"uuid":"u1","password":"generated"}'),
            new Response(201, [], '{"uuid":"u2","password":"mine-long-enough"}'),
            new Response(200, [], '[{"uuid":"u1","username":"app"}]'),
            new Response(200, [], '{"detail":"deleted"}'),
        ]);
        $md = $client->managedDatabases();

        $md->createDatabase('m1', 'app');
        $this->assertEquals('/managed-databases/m1/databases', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(['name' => 'app'], $this->lastBody());
        $this->assertEquals('app', $md->listDatabases('m1')[0]['name']);
        $md->deleteDatabase('m1', 'd1');
        $this->assertEquals('DELETE', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1/databases/d1', $this->lastRequest()->getUri()->getPath());

        $this->assertEquals('generated', $md->createUser('m1', 'app')['password']);
        $this->assertEquals(['username' => 'app'], $this->lastBody());
        $md->createUser('m1', 'other', 'mine-long-enough');
        $this->assertEquals(['username' => 'other', 'password' => 'mine-long-enough'], $this->lastBody());
        $this->assertArrayNotHasKey('password', $md->listUsers('m1')[0]);
        $md->deleteUser('m1', 'u1');
        $this->assertEquals('/managed-databases/m1/users/u1', $this->lastRequest()->getUri()->getPath());
    }

    public function testEnginesBackupAndRestore(): void
    {
        $client = $this->createClient([
            new Response(200, [], '[{"engine":"kafka","model":"leaderless","node_counts":[1,3],"features":{"topics":true,"user_levels":null}}]'),
            new Response(200, [], '{"detail":"ok","uuid":"m1"}'),
            new Response(201, [], '{"uuid":"m2","status":"provisioning"}'),
            new Response(200, [], '{"detail":"ok","uuid":"m1","replicas":1}'),
            new Response(200, [], '{"detail":"ok"}'),
            new Response(200, [], '{"detail":"ok"}'),
            new Response(201, [], '{"uuid":"m3","status":"provisioning"}'),
        ]);
        $md = $client->managedDatabases();

        $engines = $md->listEngines();
        $this->assertEquals('/managed-databases/engines', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals('leaderless', $engines[0]['model']);
        $this->assertNull($engines[0]['features']['user_levels']);

        $md->backup('m1');
        $this->assertEquals('POST', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1/backups', $this->lastRequest()->getUri()->getPath());

        $restored = $md->restore('m1', ['name' => 'copy', 'restore_to_time' => '2026-12-01T10:00:00', 'restore_topics' => ['a', 'b']]);
        $this->assertEquals('/managed-databases/m1/restore', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(['name' => 'copy', 'restore_to_time' => '2026-12-01T10:00:00', 'restore_topics' => ['a', 'b']], $this->lastBody());
        $this->assertEquals('m2', $restored['uuid']);

        $md->scale('m1', ['replicas' => 1, 'confirm_data_redundancy_loss' => true]);
        $this->assertEquals(['replicas' => 1, 'confirm_data_redundancy_loss' => true], $this->lastBody());

        $md->update('m1', ['allowed_cidrs' => null]);
        $this->assertEquals('{"allowed_cidrs":null}', (string) $this->lastRequest()->getBody());
        $md->update('m1', ['allowed_cidr_lists' => ['l1']]);
        $this->assertEquals('{"allowed_cidr_lists":["l1"]}', (string) $this->lastRequest()->getBody());

        $md->create(['project_id' => 1, 'name' => 'events', 'engine' => 'kafka', 'version' => '4.0', 'plan_uuid' => 'p1', 'replicas' => 1, 'backup' => ['retention_days' => 7], 'allowed_cidrs' => ['203.0.113.0/24']]);
        $this->assertEquals(['203.0.113.0/24'], $this->lastBody()['allowed_cidrs']);
        $this->assertEquals(['retention_days' => 7], $this->lastBody()['backup']);
    }

    public function testCredentialsEndpointsAndUserAccess(): void
    {
        $client = $this->createClient([
            new Response(200, [], '{"host":"k1.example","read_host":null,"port":9093,"uri":"k1.example:9093","endpoints":[{"name":"bootstrap","role":"bootstrap","protocol":"kafka","host":"k1.example","port":9093,"tls":true},{"name":"schema-registry","role":"schema_registry","protocol":"https","host":"k1.example","port":8081,"tls":true}],"connection_options":{"sasl_mechanism":"SCRAM-SHA-512"}}'),
            new Response(201, [], '{"uuid":"u1","password":"generated"}'),
            new Response(200, [], '{"detail":"ok","uuid":"u1","username":"ro","status":"pending","notice":null}'),
            new Response(200, [], '{"detail":"ok","uuid":"u1","username":"ro","status":"pending"}'),
        ]);
        $md = $client->managedDatabases();

        $creds = $md->getCredentials('m1');
        $this->assertNull($creds['read_host']);
        $this->assertEquals('bootstrap', $creds['endpoints'][0]['role']);
        $this->assertEquals('SCRAM-SHA-512', $creds['connection_options']['sasl_mechanism']);
        $this->assertSame('https://k1.example:8081', $creds['schema_registry_url']);

        $md->createUser('m1', 'ro', null, 'read', ['a']);
        $this->assertEquals(['username' => 'ro', 'access_level' => 'read', 'database_scope' => ['a']], $this->lastBody());

        $md->updateUser('m1', 'u1', ['access_level' => 'admin', 'database_scope' => ['x']]);
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1/users/u1', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals(['access_level' => 'admin', 'database_scope' => ['x']], $this->lastBody());

        $md->updateUser('m1', 'u1', ['database_scope' => null]);
        $this->assertEquals('{"database_scope":null}', (string) $this->lastRequest()->getBody());
    }

    public function testTopicsAndACLs(): void
    {
        $client = $this->createClient([
            new Response(200, [], '[{"uuid":"t1","name":"orders","retention_ms":null,"source":"external"}]'),
            new Response(201, [], '{"uuid":"t2","name":"logs","status":"pending"}'),
            new Response(200, [], '{"uuid":"t2","status":"pending"}'),
            new Response(200, [], '{"uuid":"t2","status":"deleting"}'),
            new Response(200, [], '[{"uuid":"a1","topic_pattern":"*","group_pattern":null}]'),
            new Response(201, [], '{"uuid":"a2","status":"pending"}'),
            new Response(200, [], '{"detail":"ok"}'),
        ]);
        $md = $client->managedDatabases();

        $topics = $md->listTopics('m1');
        $this->assertEquals('/managed-databases/m1/topics', $this->lastRequest()->getUri()->getPath());
        $this->assertNull($topics[0]['retention_ms']);

        $md->createTopic('m1', ['name' => 'logs', 'partitions' => 3, 'retention_ms' => 3600000]);
        $this->assertEquals('POST', $this->lastRequest()->getMethod());
        $this->assertEquals(['name' => 'logs', 'partitions' => 3, 'retention_ms' => 3600000], $this->lastBody());

        $md->updateTopic('m1', 't2', ['partitions' => 6, 'retention_ms' => null]);
        $this->assertEquals('PATCH', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1/topics/t2', $this->lastRequest()->getUri()->getPath());
        $this->assertEquals('{"partitions":6,"retention_ms":null}', (string) $this->lastRequest()->getBody());

        $this->assertEquals('deleting', $md->deleteTopic('m1', 't2')['status']);
        $this->assertEquals('DELETE', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1/topics/t2', $this->lastRequest()->getUri()->getPath());

        $acls = $md->listACLs('m1');
        $this->assertEquals('/managed-databases/m1/acls', $this->lastRequest()->getUri()->getPath());
        $this->assertNull($acls[0]['group_pattern']);

        $rule = ['user_uuid' => 'u1', 'role' => 'consumer', 'topic_pattern_type' => 'prefixed', 'topic_pattern' => 'orders', 'group_pattern_type' => 'literal', 'group_pattern' => 'g'];
        $md->createACL('m1', $rule);
        $this->assertEquals('POST', $this->lastRequest()->getMethod());
        $this->assertEquals($rule, $this->lastBody());

        $md->deleteACL('m1', 'a2');
        $this->assertEquals('DELETE', $this->lastRequest()->getMethod());
        $this->assertEquals('/managed-databases/m1/acls/a2', $this->lastRequest()->getUri()->getPath());
    }

    public function testRestoreReportOfARestoredInstance(): void
    {
        $report = [
            'summary' => '1 topic restored, 1 gap',
            'topics' => [[
                'name' => 'orders',
                'records' => 1200,
                'retention_ms_original' => 3600000,
                'retention_ms_final' => 86400000,
                'retention_extended' => true,
                'gaps' => [['partition' => 0, 'from_offset' => 10, 'to_offset' => 20]],
            ]],
            'warnings' => ['a gap in orders'],
        ];
        $client = $this->createClient([
            new Response(200, [], json_encode(['uuid' => 'm2', 'engine' => 'kafka', 'restore_report' => $report])),
            new Response(200, [], '{"uuid":"m1","engine":"kafka","restore_report":null}'),
        ]);
        $md = $client->managedDatabases();

        $restored = $md->get('m2');
        $this->assertSame('1 topic restored, 1 gap', $restored['restore_report']['summary']);
        $this->assertSame(86400000, $restored['restore_report']['topics'][0]['retention_ms_final']);
        $this->assertTrue($restored['restore_report']['topics'][0]['retention_extended']);
        $this->assertSame(20, $restored['restore_report']['topics'][0]['gaps'][0]['to_offset']);
        $this->assertNull($md->get('m1')['restore_report']);
    }
}
