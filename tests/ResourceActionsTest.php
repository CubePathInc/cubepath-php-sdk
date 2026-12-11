<?php

namespace Cubepath\Tests;

use PHPUnit\Framework\TestCase;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Middleware;
use Cubepath\CubepathClient;

class ResourceActionsTest extends TestCase
{
    private const BM_UUID = '3f2a8c10-1b2c-4d3e-8f4a-5b6c7d8e9f01';

    private array $requestHistory = [];

    /**
     * @param int|string[] $responses How many {"detail":"ok"} answers to queue, or the bodies to answer with
     */
    private function createClient($responses): CubepathClient
    {
        $this->requestHistory = [];
        $queue = [];
        if (is_array($responses)) {
            foreach ($responses as $body) {
                $queue[] = new Response(200, [], $body);
            }
        } else {
            for ($i = 0; $i < $responses; $i++) {
                $queue[] = new Response(200, [], '{"detail":"ok"}');
            }
        }
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($this->requestHistory));

        return new CubepathClient('test-token-123', [
            'http_client' => new HttpClient(['handler' => $stack]),
            'max_retries' => 0,
            'rate_limit_per_sec' => 1000,
        ]);
    }

    /**
     * Assert the last request's method, path, query and JSON body.
     */
    private function assertLast(string $method, string $path, $body = null, string $query = ''): void
    {
        $req = end($this->requestHistory)['request'];
        $this->assertEquals($method, $req->getMethod());
        $this->assertEquals($path, $req->getUri()->getPath());
        $this->assertEquals($query, $req->getUri()->getQuery());
        $this->assertEquals($body, json_decode((string) $req->getBody(), true));
    }

    /**
     * The last request must be a POST /graphql; returns its variables and checks the query names the field.
     */
    private function assertGraphql(string $field, array $variables): void
    {
        $req = end($this->requestHistory)['request'];
        $this->assertEquals('POST', $req->getMethod());
        $this->assertEquals('/graphql', $req->getUri()->getPath());
        $body = json_decode((string) $req->getBody(), true);
        $this->assertStringContainsString($field . '(', $body['query']);
        $this->assertEquals($variables, $body['variables']);
    }

    public function testVPSActions(): void
    {
        $client = $this->createClient(9);
        $vps = $client->vps();

        $vps->plans();
        $this->assertLast('GET', '/vps/plans');
        $vps->listAll();
        $this->assertLast('GET', '/vps/');
        $vps->protection(10, true);
        $this->assertLast('POST', '/vps/10/protection', ['enabled' => true]);
        $vps->moveToProject(10, 3);
        $this->assertLast('POST', '/vps/10/move-project', ['project_id' => 3]);
        $vps->addSSHKeys(10, ['5', 6]);
        $this->assertLast('POST', '/vps/10/ssh-keys', [5, 6]);
        $vps->removeSSHKey(10, 5);
        $this->assertLast('DELETE', '/vps/10/ssh-keys/5');
        $vps->attachNetwork(10, 7);
        $this->assertLast('POST', '/vps/10/network', ['network_id' => 7]);
        $vps->detachNetwork(10);
        $this->assertLast('DELETE', '/vps/10/network');
        $vps->vncUrl(10);
        $this->assertLast('POST', '/vps/10/vnc-url');
    }

    public function testVPSBackupsPagination(): void
    {
        $client = $this->createClient(2);

        $client->vps()->backups()->list(10);
        $this->assertLast('GET', '/vps/10/backups', null, 'limit=50&offset=0');
        $client->vps()->backups()->list(10, 5, 10);
        $this->assertLast('GET', '/vps/10/backups', null, 'limit=5&offset=10');
    }

    public function testAvailabilityGroups(): void
    {
        $client = $this->createClient(8);
        $ag = $client->vps()->availabilityGroups();

        $ag->create(['project_id' => 1, 'name' => 'web', 'location_name' => 'eu-bcn-1']);
        $this->assertLast('POST', '/vps/availability-groups/', ['project_id' => 1, 'name' => 'web', 'location_name' => 'eu-bcn-1']);
        $ag->list(1);
        $this->assertLast('GET', '/vps/availability-groups/project/1');
        $ag->list(1, 'eu-bcn-1');
        $this->assertLast('GET', '/vps/availability-groups/project/1', null, 'location_name=eu-bcn-1');
        $ag->get('g1');
        $this->assertLast('GET', '/vps/availability-groups/g1');
        $ag->addVPS('g1', 10);
        $this->assertLast('POST', '/vps/availability-groups/g1/vps/10');
        $ag->removeVPS('g1', 10);
        $this->assertLast('DELETE', '/vps/availability-groups/g1/vps/10');
        $ag->moveToProject('g1', 2);
        $this->assertLast('POST', '/vps/availability-groups/g1/move-project', ['project_id' => 2]);
        $ag->delete('g1');
        $this->assertLast('DELETE', '/vps/availability-groups/g1');
    }

    public function testBaremetalActions(): void
    {
        $client = $this->createClient(10);
        $bm = $client->baremetal();

        $bm->listAll();
        $this->assertLast('GET', '/baremetal/');
        $bm->models();
        $this->assertLast('GET', '/baremetal/models');
        $bm->listOS(self::BM_UUID);
        $this->assertLast('GET', '/baremetal/os/' . self::BM_UUID);
        $bm->kvm(self::BM_UUID);
        $this->assertLast('GET', '/baremetal/' . self::BM_UUID . '/kvm');
        $bm->protection(self::BM_UUID, false);
        $this->assertLast('POST', '/baremetal/' . self::BM_UUID . '/protection', ['enabled' => false]);
        $bm->moveToProject(self::BM_UUID, 3);
        $this->assertLast('POST', '/baremetal/' . self::BM_UUID . '/move-project', ['project_id' => 3]);
        $bm->addSSHKeys(self::BM_UUID, [5]);
        $this->assertLast('POST', '/baremetal/' . self::BM_UUID . '/ssh-keys', [5]);
        $bm->removeSSHKey(self::BM_UUID, 5);
        $this->assertLast('DELETE', '/baremetal/' . self::BM_UUID . '/ssh-keys/5');
        $bm->attachNetwork(self::BM_UUID, 7);
        $this->assertLast('POST', '/baremetal/' . self::BM_UUID . '/network', ['network_id' => 7]);
        $bm->detachNetwork(self::BM_UUID);
        $this->assertLast('DELETE', '/baremetal/' . self::BM_UUID . '/network');
    }

    public function testNetworkBGPPeersAndMove(): void
    {
        $client = $this->createClient(5);
        $net = $client->networks();

        $net->moveToProject(7, 3);
        $this->assertLast('POST', '/networks/7/move-project', ['project_id' => 3]);
        $net->listBGPPeers(7);
        $this->assertLast('GET', '/networks/7/bgp-peers');
        $net->createBGPPeer(7, ['peer_type' => 'vps', 'peer_target' => '10', 'remote_asn' => 65010]);
        $this->assertLast('POST', '/networks/7/bgp-peers', ['peer_type' => 'vps', 'peer_target' => '10', 'remote_asn' => 65010]);
        $net->updateBGPPeer(7, 'p1', ['enabled' => false]);
        $this->assertLast('PATCH', '/networks/7/bgp-peers/p1', ['enabled' => false]);
        $net->deleteBGPPeer(7, 'p1');
        $this->assertLast('DELETE', '/networks/7/bgp-peers/p1');
    }

    public function testCDNPurgeAndTokenAuth(): void
    {
        $client = $this->createClient(5);
        $cdn = $client->cdn();

        $cdn->purgeCache('z1', ['paths' => ['/a.css']]);
        $this->assertLast('POST', '/cdn/zones/z1/purge-cache', ['paths' => ['/a.css']]);
        $cdn->listPurges('z1');
        $this->assertLast('GET', '/cdn/zones/z1/purge-cache');
        $cdn->rotateTokenSecret('z1');
        $this->assertLast('POST', '/cdn/zones/z1/token-auth/rotate-secret');
        $cdn->signURL('z1', '/v.mp4');
        $this->assertLast('POST', '/cdn/zones/z1/token-auth/sign-url', ['path' => '/v.mp4', 'expires_in' => 3600]);
        $cdn->signURL('z1', '/v.mp4', 60, '198.51.100.1');
        $this->assertLast('POST', '/cdn/zones/z1/token-auth/sign-url', ['path' => '/v.mp4', 'expires_in' => 60, 'client_ip' => '198.51.100.1']);
    }

    public function testCDNOriginHttpHealthCheckFieldsPassThrough(): void
    {
        $client = $this->createClient(2);
        $health = [
            'health_check_enabled' => true,
            'health_check_type' => 'http',
            'health_check_path' => '/healthz',
            'health_check_method' => 'HEAD',
            'health_check_expected_status' => '200 204',
            'health_check_interval' => 15,
            'health_check_threshold' => 2,
        ];

        $client->cdn()->createOrigin('z1', array_merge(['name' => 'web', 'address' => 'origin.example.com'], $health));
        $this->assertLast('POST', '/cdn/zones/z1/origins', array_merge(['name' => 'web', 'address' => 'origin.example.com'], $health));
        $client->cdn()->updateOrigin('z1', 'o1', ['health_check_interval' => 30]);
        $this->assertLast('PATCH', '/cdn/zones/z1/origins/o1', ['health_check_interval' => 30]);
    }

    public function testCDNCacheLimitsSecurityAnalyticsAndTopJa4(): void
    {
        $client = $this->createClient([
            '{"detail":"ok"}',
            '{"data":{"cdnSecurityTop":[]}}',
            '{"data":{"cdnSecurityTop":[]}}',
            '{"data":{"cdnSecurityTimeline":[]}}',
            '{"data":{"cdnTopJa4":[]}}',
            '{"detail":"ok"}',
        ]);
        $cdn = $client->cdn();

        $cdn->getCacheLimits('z1');
        $this->assertLast('GET', '/cdn/zones/z1/cache-limits');
        $cdn->securityAnalytics('z1', 'ja4', ['minutes' => 60, 'action' => 'monitored', 'limit' => 10]);
        $this->assertGraphql('cdnSecurityTop', [
            'zoneUuid' => 'z1', 'minutes' => 60, 'by' => 'JA4', 'limit' => 10, 'filter' => ['actions' => ['monitored']],
        ]);
        $cdn->securityAnalytics('z1', 'reason');
        $this->assertGraphql('cdnSecurityTop', ['zoneUuid' => 'z1', 'minutes' => 60, 'by' => 'REASON']);
        $cdn->securityTimeline('z1', ['minutes' => 60, 'bucket' => 300]);
        $this->assertGraphql('cdnSecurityTimeline', ['zoneUuid' => 'z1', 'minutes' => 60, 'bucketSeconds' => 300]);
        $cdn->topJa4('z1', ['minutes' => 30, 'limit' => 5]);
        $this->assertGraphql('cdnTopJa4', ['zoneUuid' => 'z1', 'minutes' => 30, 'limit' => 5]);
        $cdn->updateZone('z1', ['bot_protection' => ['mode' => 'challenge'], 'security' => ['level' => 'medium']]);
        $this->assertLast('PATCH', '/cdn/zones/z1', ['bot_protection' => ['mode' => 'challenge'], 'security' => ['level' => 'medium']]);
    }

    public function testCDNValueListsMatchTheApi(): void
    {
        $this->assertSame(['block', 'challenge', 'allow'], \Cubepath\Services\CDNService::FIREWALL_ACTIONS);
        $this->assertContains('bot_protection', \Cubepath\Services\CDNService::BYPASS_SKIPS);
        $this->assertContains('reputation', \Cubepath\Services\CDNService::BYPASS_SKIPS);
        $this->assertContains('ja4', \Cubepath\Services\CDNService::SECURITY_ANALYTICS_BY);
    }

    public function testCDNMetricsFilters(): void
    {
        $summary = '{"totalRequests":1,"totalBandwidth":2,"cacheHitRate":0.0,"errorRate":0.0,"cacheHits":0,"cacheMisses":0,'
            . '"cacheHitBytes":0,"cacheMissBytes":0,"cacheByteHitRate":0.0,"error4xxRate":0.0,"error5xxRate":0.0,"from":1796117370,"to":1796119170,'
            . '"previous":null,"delta":null}';
        $client = $this->createClient([
            '{"data":{"cdnSummary":' . $summary . '}}',
            '{"data":{"cdnTopUrls":[]}}',
            '{"data":{"cdnTopUrls":[]}}',
        ]);

        $client->cdn()->getMetrics('z1', 'summary');
        $this->assertGraphql('cdnSummary', ['zoneUuid' => 'z1', 'minutes' => 60]);
        $client->cdn()->getMetrics('z1', 'top-urls', ['minutes' => 1440, 'limit' => 5, 'country' => 'es', 'cache_status' => 'miss', 'status_range' => '5xx']);
        $this->assertGraphql('cdnTopUrls', [
            'zoneUuid' => 'z1', 'minutes' => 1440, 'limit' => 5,
            'filter' => ['countries' => ['ES'], 'statusRange' => ['min' => 500, 'max' => 600], 'cacheStatus' => 'MISS'],
        ]);

        // A type the SDK does not know is refused: nothing is sent to a REST route instead.
        $before = count($this->requestHistory);
        try {
            $client->cdn()->getMetrics('z1', 'nope');
            $this->fail('Expected APIError');
        } catch (\Cubepath\APIError $e) {
            $this->assertSame(400, $e->getStatusCode());
        }
        $this->assertCount($before, $this->requestHistory);
    }

    public function testDNSHealthChecks(): void
    {
        $client = $this->createClient(5);
        $dns = $client->dns();

        $dns->listRegions();
        $this->assertLast('GET', '/dns/regions');
        $dns->listHealthChecks('z1');
        $this->assertLast('GET', '/dns/zones/z1/health-checks');
        $dns->getHealthCheck('z1', 'r1');
        $this->assertLast('GET', '/dns/zones/z1/records/r1/health-check');
        $dns->setHealthCheck('z1', 'r1', ['name' => 'web', 'check_type' => 'https', 'path' => '/health']);
        $this->assertLast('PUT', '/dns/zones/z1/records/r1/health-check', ['name' => 'web', 'check_type' => 'https', 'path' => '/health']);
        $dns->deleteHealthCheck('z1', 'r1');
        $this->assertLast('DELETE', '/dns/zones/z1/records/r1/health-check');
    }

    public function testLoadBalancerActions(): void
    {
        $client = $this->createClient(3);
        $lb = $client->loadBalancer();

        $targets = [['target_type' => 'vps', 'target_uuid' => '10', 'port' => 80]];
        $lb->addTargets('lb1', 'l1', $targets);
        $this->assertLast('POST', '/loadbalancer/lb1/listeners/l1/targets/batch', ['targets' => $targets]);
        $lb->protection('lb1', true);
        $this->assertLast('POST', '/loadbalancer/lb1/protection', ['enabled' => true]);
        $lb->moveToProject('lb1', 3);
        $this->assertLast('POST', '/loadbalancer/lb1/move-project', ['project_id' => 3]);
    }

    public function testKubernetesActions(): void
    {
        $client = $this->createClient([
            '{"detail":"ok"}',
            '{"data":{"kubernetesCluster":{"metrics":{"start":1,"end":2,"step":300,"series":[]}}}}',
            '{"data":{"kubernetesCluster":{"nodes":[{"name":"worker-1","allocatable":{"cpuM":2000},"metrics":{"start":1,"end":2,"step":300,"series":[]},"vps":null}]}}}',
        ]);
        $k8s = $client->kubernetes();

        $k8s->protection('c1', true);
        $this->assertLast('POST', '/kubernetes/c1/protection', ['enabled' => true]);
        $k8s->getMetrics('c1');
        $this->assertGraphql('kubernetesCluster', ['uuid' => 'c1', 'range' => 'H1']);
        $k8s->getNodeMetrics('c1', 'worker-1', '24h');
        $this->assertGraphql('kubernetesCluster', ['uuid' => 'c1', 'range' => 'H24']);
    }

    public function testSSHKeyAndProjectUpdate(): void
    {
        $client = $this->createClient(2);

        $client->sshKeys()->update(5, 'laptop');
        $this->assertLast('PUT', '/sshkey/5', ['name' => 'laptop']);
        $client->projects()->update(3, 'prod');
        $this->assertLast('PUT', '/projects/3', ['name' => 'prod']);
    }
}
