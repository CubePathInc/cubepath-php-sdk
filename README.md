# CubePath PHP SDK

Official PHP SDK for the [CubePath](https://cubepath.com) Cloud API.

[![CI](https://github.com/CubePathInc/cubepath-php-sdk/actions/workflows/ci.yml/badge.svg)](https://github.com/CubePathInc/cubepath-php-sdk/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/cubepath/cubepath-php-sdk)](https://packagist.org/packages/cubepath/cubepath-php-sdk)

## Installation

```bash
composer require cubepath/cubepath-php-sdk
```

## Quick Start

```php
use Cubepath\CubepathClient;

$client = new CubepathClient('your-api-key');

// List all projects
$projects = $client->projects()->list();
```

## Authentication

All API requests require a Bearer token. Pass your API key when creating the client:

```php
$client = new CubepathClient('your-api-key');
```

## Configuration

| Option | Default | Description |
|--------|---------|-------------|
| `base_url` | `https://api.cubepath.com` | API base URL |
| `ai_gateway_base_url` | `https://ai-gateway.cubepath.com` | AI Gateway base URL |
| `user_agent` | `cubepath-sdk-php/<version>` | Custom User-Agent header |
| `max_retries` | `3` | Maximum retry attempts on 429/5xx |
| `retry_wait_min` | `1.0` | Minimum retry wait (seconds) |
| `retry_wait_max` | `30.0` | Maximum retry wait (seconds) |
| `rate_limit_per_sec` | `10` | Max requests per second |
| `timeout` | `30` | Request timeout (seconds) |
| `http_client` | auto | Custom Guzzle HTTP client |

```php
$client = new CubepathClient('your-api-key', [
    'max_retries' => 5,
    'timeout' => 60,
]);
```

The client automatically retries on `429` (rate limited) and `5xx` (server error) responses with exponential backoff and jitter.

## Services

### Projects

```php
// Create a project
$project = $client->projects()->create('my-project', 'Production workloads');

// List projects
$projects = $client->projects()->list();

// Rename a project
$client->projects()->update($projectId, 'production');

// Delete a project
$client->projects()->delete($projectId);
```

### SSH Keys

```php
// Add an SSH key
$key = $client->sshKeys()->create('my-key', 'ssh-ed25519 AAAA...');

// List SSH keys
$keys = $client->sshKeys()->list();

// Rename an SSH key
$client->sshKeys()->update($key['id'], 'work-laptop');
```

### VPS

```php
// Create a VPS
$task = $client->vps()->create($projectId, [
    'name' => 'web-server',
    'plan_name' => 'gp.small',
    'template_name' => 'debian-12',
    'location_name' => 'us-mia-1',
    'ssh_key_ids' => [12],
    'enable_backups' => true,
]);

// Power actions
$client->vps()->power($vpsId, 'reboot');

// Resize
$client->vps()->resize($vpsId, 'gp.pro');

// Reinstall
$client->vps()->reinstall($vpsId, 'debian-12');

// Plans per location, and every VPS as a flat list
$plans = $client->vps()->plans();
$servers = $client->vps()->listAll();

// Delete protection and moving to another project
$client->vps()->protection($vpsId, true);
$client->vps()->moveToProject($vpsId, $otherProjectId);

// SSH keys and private network of a running VPS
$client->vps()->addSSHKeys($vpsId, [12, 13]);
$client->vps()->removeSSHKey($vpsId, 13);
$client->vps()->attachNetwork($vpsId, $networkId);
$client->vps()->detachNetwork($vpsId);

// Console session; use the console from the CubePath panel (my.cubepath.com)
$console = $client->vps()->vncUrl($vpsId);

// Destroy
$client->vps()->destroy($vpsId, true); // release floating IPs
```

#### Availability Groups

VPS in the same availability group run on different hosts.

```php
$groups = $client->vps()->availabilityGroups();

$group = $groups->create([
    'project_id' => $projectId,
    'name' => 'web',
    'location_name' => 'eu-bcn-1',
]);
$groups->addVPS($group['uuid'], $vpsId);
$detail = $groups->get($group['uuid']);
$all = $groups->list($projectId, 'eu-bcn-1');

$groups->removeVPS($group['uuid'], $vpsId);
$groups->delete($group['uuid']);
```

#### VPS Backups

```php
// List backups (limit 50, offset 0 by default)
$backups = $client->vps()->backups()->list($vpsId);
$next = $client->vps()->backups()->list($vpsId, 50, 50);

// Create a backup
$client->vps()->backups()->create($vpsId, 'Before upgrade');

// Restore a backup
$client->vps()->backups()->restore($vpsId, $backupId);

// Configure backup settings
$client->vps()->backups()->updateSettings($vpsId, [
    'enabled' => true,
    'schedule_hour' => 3,
    'retention_days' => 7,
    'max_backups' => 5,
]);
```

#### VPS ISOs

```php
// List available ISOs
$isos = $client->vps()->isos()->list($vpsId);

// Mount an ISO
$client->vps()->isos()->mount($vpsId, 'iso-id');

// Unmount
$client->vps()->isos()->unmount($vpsId);
```

### Spot instances

Spot servers use plans whose `spot` flag is true (`$client->vps()->plans()`), and a VPS carries a
`spot` block in its listing. A spot server is deleted with a short notice: read it, copy what you
need and move your workload before `action_at`.

```php
$spot = $client->vps()->spot($vpsId);          // interruption (or null) and interruption_risk
$history = $client->vps()->spotInterruptions($vpsId, ['state' => 'completed', 'limit' => 20]);

$all = $client->spot()->listInterruptions(['project_id' => 7, 'since' => '2026-12-01T00:00:00Z']);
$capacity = $client->spot()->capacity(['location' => 'us-mia-1']); // 30 day interruption rate per plan

// Receive the events on a signed webhook (event destinations are the Object Storage ones)
$destination = $client->objectStorage()->createEventDestination([
    'name' => 'spot-hook', 'type' => 'webhook', 'url' => 'https://example.com/spot',
]);
$client->spot()->createEventRule([
    'name' => 'failover',
    'destination_uuid' => $destination['destination']['uuid'],
    'events' => ['vps.spot.interruption_notice', 'vps.spot.interrupted'],
]);
$rules = $client->spot()->listEventRules();
$client->spot()->updateEventRule($ruleUuid, ['enabled' => false]);
$client->spot()->deleteEventRule($ruleUuid);
```

Events: `vps.spot.interruption_notice`, `vps.spot.interrupted`, `vps.spot.interruption_risk` and
`vps.spot.interruption_cancelled`. The signature is the same as for Object Storage events, so the
receiver verifies it with `Webhooks::verifyStorageEventSignature()`:

```php
use Cubepath\StorageEventSignatureException;
use Cubepath\Webhooks;

$body = file_get_contents('php://input');
try {
    Webhooks::verifyStorageEventSignature(
        $secret,
        $_SERVER['HTTP_CUBEPATH_TIMESTAMP'] ?? '',
        $body,
        $_SERVER['HTTP_CUBEPATH_SIGNATURE'] ?? ''
    );
} catch (StorageEventSignatureException $e) {
    http_response_code(401);
    exit;
}
$event = json_decode($body, true);
if ($event['type'] === 'vps.spot.interruption_notice') {
    // Delivery is at least once: de-duplicate on $event['id'] (evt_...).
    // If $event['data']['kubernetes'] is not null the node is removed right away:
    // action_at is only nominal there, do not wait for it.
    $deadline = $event['data']['interruption']['action_at'];
    // drain the server before $deadline
}
http_response_code(204);
```

### Baremetal

A server is named by its uuid: the `id` of a server is its uuid, and `uuid` carries the same value. Every
method below takes the uuid; anything else, a server number included, throws `InvalidArgumentException`
(`Baremetal reference must be a uuid`) before a request is sent. The fields that name a server inside
other objects (route next hop, BGP peer, load balancer target, alert target, floating IP assignment) take
the uuid too when their type is `baremetal`.

**Breaking change (unreleased):** the API no longer knows server numbers. Code that passed a number, or
that read `id` as a number, has to use the uuid shown in the dashboard and returned in `id`.

```php
// $baremetalId is the server uuid, for example '3f2a8c10-1b2c-4d3e-8f4a-5b6c7d8e9f01'
$server = $client->baremetal()->get($baremetalId);

// Deploy a bare metal server
$task = $client->baremetal()->deploy($projectId, [
    'model_name' => 'c1.metal.plus',
    'location_name' => 'us-hou-1',
    'hostname' => 'db-primary',
    'password' => 'secure-password',
    'ssh_key_ids' => [12],
    'os_name' => 'debian-12',
    'billing_period' => 'quarterly', // monthly (default), quarterly, semiannually, yearly
]);

// Pay by bank transfer: nothing is charged, an unpaid invoice due in 3 days is created and the
// server is delivered once the transfer is received. Idempotency-Key is sent for you (a random
// UUID, or pass your own as the third argument); a retry with the same key returns the same order.
$order = $client->baremetal()->deploy($projectId, [
    'model_name' => 'c1.metal.plus',
    'location_name' => 'us-hou-1',
    'hostname' => 'db-primary',
    'password' => 'secure-password',
    'billing_period' => 'yearly',
    'payment_method' => 'bank_transfer',
], 'order-2026-0001');
// $order['status'] === 'awaiting_payment'; also invoice_number, due_date, total, currency,
// bank_info (may be null), task_id, period_months, setup_fee, period_price, monthly_price, ...

// Prices per billing period: each model has prices[] of {period, months, price, setup_fee,
// monthly_equivalent, discount_percent}. price is the total of the whole period. A period is
// sold only if its row exists. discount_value / discount_type are deprecated (0.0 / "fixed").
$models = $client->baremetal()->models();

// Power actions
$client->baremetal()->power($baremetalId, 'reboot');

// Rescue mode
$rescue = $client->baremetal()->rescue($baremetalId);
echo $rescue['username'] . ' ' . $rescue['password'];

// BMC sensors (temperatures in CELSIUS, fans in RPM; last_seen is the last BMC poll)
$sensors = $client->baremetal()->bmcSensors($baremetalId);

// Reinstall progress (the server status is 'deploying' while it runs) and cancel
$status = $client->baremetal()->reinstallStatus($baremetalId);
$client->baremetal()->cancelReinstall($baremetalId);

// IPMI session, or KVM access on servers with has_kvm
$session = $client->baremetal()->ipmiSession($baremetalId);
$kvm = $client->baremetal()->kvm($baremetalId);

// Models to deploy, OS options of a server, and every server as a flat list
$models = $client->baremetal()->models();
$osOptions = $client->baremetal()->listOS($baremetalId);
$servers = $client->baremetal()->listAll();

// Protection, project, SSH keys and private network
$client->baremetal()->protection($baremetalId, true);
$client->baremetal()->moveToProject($baremetalId, $otherProjectId);
$client->baremetal()->addSSHKeys($baremetalId, [12]);
$client->baremetal()->removeSSHKey($baremetalId, 12);
$client->baremetal()->attachNetwork($baremetalId, $networkId);
$client->baremetal()->detachNetwork($baremetalId);
```

### Networks

```php
// Create a private network
$network = $client->networks()->create([
    'name' => 'internal',
    'location_name' => 'us-mia-1',
    'ip_range' => '10.0.0.0',
    'prefix' => 24,
    'project_id' => $projectId,
]);

// Update a network
$client->networks()->update($networkId, ['label' => 'production']);

// Move it to another project
$client->networks()->moveToProject($networkId, $otherProjectId);

// BGP peers: a VPS, baremetal server or IP of the network announcing routes.
// For a baremetal server, peer_target is the server uuid
$client->networks()->createBGPPeer($networkId, [
    'peer_type' => 'vps',
    'peer_target' => (string) $vpsId,
    'remote_asn' => 65010,
]);
$peers = $client->networks()->listBGPPeers($networkId); // with session state and received prefixes
$client->networks()->updateBGPPeer($networkId, $peers[0]['id'], ['enabled' => false]);
$client->networks()->deleteBGPPeer($networkId, $peers[0]['id']);
```

### Floating IPs

```php
// Acquire a floating IP
$ip = $client->floatingIPs()->acquire('ipv4', 'us-mia-1');

// Assign to a VPS, or to a baremetal server (by uuid)
$client->floatingIPs()->assign('vps', $vpsId, $ip['address']);
$client->floatingIPs()->assign('baremetal', $baremetalId, $ip['address']);

// Configure reverse DNS
$client->floatingIPs()->configureReverseDNS($ip['address'], 'web.example.com');

// Unassign and release
$client->floatingIPs()->unassign($ip['address']);
$client->floatingIPs()->release($ip['address']);
```

### Firewall

```php
// Create a firewall group
$group = $client->firewall()->create([
    'project_id' => $projectId,
    'name' => 'web-rules',
    'enabled' => true,
    'rules' => [
        ['direction' => 'in', 'protocol' => 'tcp', 'port' => '443', 'source' => '0.0.0.0/0'],
        ['direction' => 'in', 'protocol' => 'tcp', 'port' => '80', 'source' => '0.0.0.0/0'],
    ],
]);

// Copy it, with its rules, into another project of the organization. Both keys are optional:
// without project_id the copy stays in the same project, without name it keeps the source name
// in another project when it is free there and otherwise gets " (copy)" added.
$staging = $client->firewall()->clone($group['id'], ['project_id' => $stagingProjectId]);

// Replace the groups of a VPS (at most 10, in priority order; [] removes them all)
$client->firewall()->assignToVPS($vpsId, [$group['id']]);
```

### DNS

```php
// Create a DNS zone
$zone = $client->dns()->createZone(['domain' => 'example.com']);

// Add records
$client->dns()->createRecord($zone['uuid'], [
    'name' => 'www',
    'record_type' => 'A',
    'content' => '203.0.113.10',
    'ttl' => 300,
]);

$client->dns()->createRecord($zone['uuid'], [
    'name' => 'mail',
    'record_type' => 'MX',
    'content' => 'mail.example.com',
    'ttl' => 3600,
    'priority' => 10,
]);

// Verify zone delegation
$verification = $client->dns()->verifyZone($zone['uuid']);

// SOA
$soa = $client->dns()->getSOA($zone['uuid']);
$client->dns()->updateSOA($zone['uuid'], ['refresh' => 7200]);

// Health check of a record, for automatic failover (billed add-on)
$client->dns()->setHealthCheck($zone['uuid'], $recordUuid, [
    'name' => 'web',
    'check_type' => 'https', // http, https, tcp or ping
    'path' => '/health',
]);
$checks = $client->dns()->listHealthChecks($zone['uuid']);
$client->dns()->deleteHealthCheck($zone['uuid'], $recordUuid);

// GeoDNS regions
$regions = $client->dns()->listRegions();
```

### Load Balancer

```php
// Create a load balancer
$lb = $client->loadBalancer()->create([
    'name' => 'web-lb',
    'plan_name' => 'lb.small',
    'location_name' => 'eu-bcn-1',
]);

// Add a listener
$listener = $client->loadBalancer()->createListener($lb['uuid'], [
    'name' => 'https',
    'protocol' => 'tcp',
    'source_port' => 443,
    'target_port' => 443,
    'algorithm' => 'round_robin',
    'sticky_sessions' => false,
]);

// Add targets
$client->loadBalancer()->addTarget($lb['uuid'], $listener['uuid'], [
    'target_type' => 'vps',
    'target_uuid' => $vpsId,
    'weight' => 100,
]);

// Configure health checks
$client->loadBalancer()->configureHealthCheck($lb['uuid'], $listener['uuid'], [
    'protocol' => 'http',
    'path' => '/health',
    'interval_seconds' => 10,
    'timeout_seconds' => 5,
    'healthy_threshold' => 3,
    'unhealthy_threshold' => 3,
]);

// Add several targets at once
$client->loadBalancer()->addTargets($lb['uuid'], $listener['uuid'], [
    ['target_type' => 'vps', 'target_uuid' => (string) $vpsA],
    ['target_type' => 'vps', 'target_uuid' => (string) $vpsB],
]);

// Delete protection and moving to another project
$client->loadBalancer()->protection($lb['uuid'], true);
$client->loadBalancer()->moveToProject($lb['uuid'], $otherProjectId);
```

### CDN

```php
// Create a CDN zone
$zone = $client->cdn()->createZone([
    'name' => 'my-cdn',
    'plan_name' => 'cdn.starter',
]);

// Add an origin
$client->cdn()->createOrigin($zone['uuid'], [
    'name' => 'primary',
    'address' => 'origin.example.com',
    'port' => 443,
    'protocol' => 'https',
    'weight' => 100,
    'priority' => 1,
    'is_backup' => false,
    'health_check_enabled' => true,
    'health_check_path' => '/health',
    'verify_ssl' => true,
    'enabled' => true,
]);

// Origin with an HTTP health check (the default type is "tcp"; "http" needs health_check_enabled)
$origin = $client->cdn()->createOrigin($zone['uuid'], [
    'name' => 'web',
    'address' => 'origin.example.com',
    'health_check_enabled' => true,
    'health_check_type' => 'http',        // "tcp" (default) or "http"
    'health_check_path' => '/healthz',    // only used with "http", default "/"
    'health_check_method' => 'HEAD',      // "GET" (default) or "HEAD"
    'health_check_expected_status' => '200 204', // default "2xx 3xx"; 1-8 statuses or classes like "2xx"
    'health_check_interval' => 15,        // seconds, 5-300, default 10
    'health_check_threshold' => 2,        // 1-10, default 3
]);

// Fields left out of an update stay unchanged
$client->cdn()->updateOrigin($zone['uuid'], $origin['uuid'], ['health_check_interval' => 30]);

// Origins also report health_status (healthy, unhealthy or unknown; unknown means no data yet, or not checked
// when no origin of the zone has health_check_enabled), health_detail (why it is down, or null) and
// health_changed_at (ISO 8601 UTC, or null)

// Create a WAF rule
$client->cdn()->createWAFRule($zone['uuid'], [
    'name' => 'block-scanners',
    'rule_type' => 'block',
    'priority' => 1,
    'action_config' => ['action' => 'block'],
    'match_conditions' => ['user_agent' => '*scanner*'],
    'enabled' => true,
]);

// Get metrics: summary, requests, bandwidth, cache, status-codes, top-urls, top-countries,
// top-asn, top-user-agents, blocked, pops, file-extensions or top-ja4 (raw JSON; read through
// GraphQL, see "GraphQL transport")
$metrics = $client->cdn()->getMetrics($zone['uuid'], 'bandwidth', [
    'minutes' => 60,
    'country' => 'ES', // optional filters: country, asn, status_range, status, cache_status,
                       // device_type, path_prefix
]);

// Purge cached files (or ['everything' => true]) and follow the purge
$purge = $client->cdn()->purgeCache($zone['uuid'], ['paths' => ['/css/app.css']]);
$purges = $client->cdn()->listPurges($zone['uuid']);

// Token authentication: sign a URL, or rotate the secret
$signed = $client->cdn()->signURL($zone['uuid'], '/videos/intro.mp4', 3600);
echo $signed['signed_url'];
$client->cdn()->rotateTokenSecret($zone['uuid']);

// Cache limits are set by the CubePath team and are read only for you (null means no limit).
// The zone detail carries them in $zone['cache_limits']; getCacheLimits() adds how much you use.
$limits = $client->cdn()->getCacheLimits($zone['uuid']);
echo $limits['max_object_bytes'], $limits['cache_rules']['used'], $limits['purge']['used_last_hour'];

// Bot protection (off, log, challenge, block) and security level (off, low, medium, high).
// $zone['bot_protection']['available'] and $zone['security']['available'] say whether the platform lets you use them.
$client->cdn()->updateZone($zone['uuid'], [
    'bot_protection' => ['mode' => 'challenge', 'ai_crawlers' => 'block'],
    'security' => ['level' => 'medium'],
]);

// Firewall rules take an action: block (default), challenge or allow (not for firewall_ua)
$client->cdn()->createWAFRule($zone['uuid'], [
    'name' => 'challenge-hosting',
    'rule_type' => 'firewall_asn',
    'priority' => 10,
    'action_config' => ['action' => 'challenge', 'block_asns' => [14061]],
    'enabled' => true,
]);
// A bypass rule can skip "bot_protection" and "reputation". Rate limits count "by" ip, ip_path, net, asn,
// country, ja4, header, cookie or query, and match_conditions accept ['ja4' => ['t13d1516h2_8daaf6152771_02713d6af862']].

// Security events ranked by reason, rule, ip, asn, country, path, user_agent, pop or ja4. Each row has the
// key and a readable label: by rule the name of the rule ("Block scanners", "Bot protection: browser signals")
$top = $client->cdn()->securityAnalytics($zone['uuid'], 'reason', ['minutes' => 1440, 'action' => 'monitored']);
$timeline = $client->cdn()->securityTimeline($zone['uuid'], ['minutes' => 60]);
$ja4 = $client->cdn()->topJa4($zone['uuid'], ['minutes' => 60, 'limit' => 10]);
```

### Kubernetes

```php
// Create a cluster
$cluster = $client->kubernetes()->create([
    'project_id' => $projectId,
    'name' => 'production',
    'location_name' => 'us-mia-1',
    'ha_control_plane' => true,
    'node_pools' => [
        ['name' => 'workers', 'plan' => 'gp.small', 'count' => 3],
    ],
]);

// Get kubeconfig
$kubeconfig = $client->kubernetes()->getKubeconfig($cluster['uuid']);

// Regenerate the kubeconfig (scope kubernetes:write).
// WARNING: this issues a new client certificate and revokes the previous one within
// seconds. Every tool still using the old kubeconfig stops working, and a security
// email is sent. Download the new one with getKubeconfig() afterwards.
$started = $client->kubernetes()->regenerateKubeconfig($cluster['uuid']);
// ['detail' => ..., 'mode' => 'init'|'regenerate', 'base_generation' => int]

// It returns once the task is queued. Poll the cluster until credential.regenerating
// is false: generation > base_generation means done; equal means it failed.
do {
    sleep(3);
    $credential = $client->kubernetes()->get($cluster['uuid'])['credential'] ?? [];
} while (!empty($credential['regenerating']));
$ok = ($credential['generation'] ?? 0) > $started['base_generation'];
// Errors: 400 cluster not active/degraded, 409 another task running or a failed
// regeneration still retrying, 429 10-minute cooldown (APIError).
// This call is never retried automatically (whatever max_retries is): it is sent exactly once.

// List versions and plans
$versions = $client->kubernetes()->listVersions();
$plans = $client->kubernetes()->listPlans();

// Add a node pool
$pool = $client->kubernetes()->createNodePool($cluster['uuid'], [
    'name' => 'gpu-pool',
    'plan' => 'gp.pro',
    'count' => 2,
    'auto_scale' => true,
    'labels' => ['workload' => 'ml'],
]);

// Scale up
$client->kubernetes()->addNodes($cluster['uuid'], $pool['uuid'], 2);

// Install an addon
$client->kubernetes()->installAddon($cluster['uuid'], 'cert-manager');

// Cluster and node metrics (1h by default: 1h, 3h, 6h, 12h, 24h, 3d, 7d, 30d)
$metrics = $client->kubernetes()->getMetrics($cluster['uuid'], '24h');
$nodeMetrics = $client->kubernetes()->getNodeMetrics($cluster['uuid'], $nodeName);

// Delete protection
$client->kubernetes()->protection($cluster['uuid'], true);
```

### NAT Gateway

```php
// List available plans
$plans = $client->natGateway()->listPlans();

// Create a NAT gateway on a private network
$nat = $client->natGateway()->create([
    'name' => 'egress-nat',
    'plan_name' => 'nat.small',
    'network_id' => $networkId,
    'project_id' => $projectId,
]);

// Get details
$nat = $client->natGateway()->get($nat['uuid']);

// Resize to a larger plan
$client->natGateway()->resize($nat['uuid'], 'nat.medium');

// Move to another project
$client->natGateway()->moveToProject($nat['uuid'], $newProjectId);

// Enable delete protection
$client->natGateway()->protection($nat['uuid'], true);

// Traffic metrics (H1 by default: H1, H3, H6, H12, H24, D3, D7, D30) and month-to-date usage
$metrics = $client->natGateway()->getMetrics($nat['uuid'], 'H24');
$bandwidth = $client->natGateway()->getBandwidthUsage($nat['uuid']);

// Delete
$client->natGateway()->delete($nat['uuid']);
```

### Object Storage

S3 compatible buckets. Buckets and access keys are created asynchronously: they start as
`pending` and are `active` a few seconds later.

```php
$os = $client->objectStorage();

$tiers = $os->listTiers();

$bucket = $os->createBucket([
    'name' => 'my-backups',
    'tier' => 'infrequent_access',
    'tags' => ['env' => 'prod', 'team' => 'data'], // optional labels
]);
$detail = $os->getBucket($bucket['uuid']); // poll until $detail['status'] === 'active'

// The secret is only returned here
$key = $os->createKey([
    'name' => 'backup-job',
    'tier' => 'infrequent_access',
    'permission' => 'read_write', // or 'read_only'
    'bucket_uuids' => [$bucket['uuid']], // omit for every bucket of the project
]);
echo $key['access_key_id'], ' ', $key['secret_access_key'], ' ', $key['endpoint'];

$os->updateBucket($bucket['uuid'], ['versioning' => 'enabled', 'protected' => true]);

// Tags: replaces every tag ([] removes them all); filter with "key" or "key=value", all must match
$os->updateBucket($bucket['uuid'], ['tags' => ['env' => 'staging']]);
$prod = $os->listBuckets(['tags' => ['env=prod', 'team']]);
$usage = $os->getUsage(['period' => '2026-09']);

// Charts of one bucket (GraphQL): stored size and objects, traffic and responses per step
// over H1, H3, H6, H12, H24 (default), D3, D7 or D30
$metrics = $os->bucketMetrics($bucket['uuid'], 'D7');

// Edit a key in place (same access key id and secret); send only what changes. The expiration,
// tier and project are fixed at creation. 'all_buckets' => true means every bucket of the project,
// future ones included, and cannot be combined with 'bucket_uuids'
$os->updateKey($key['uuid'], ['name' => 'backup-job-2', 'permission' => 'read_only', 'bypass_governance' => false]);
$os->updateKey($key['uuid'], ['bucket_uuids' => [$bucket['uuid']]]);
$os->updateKey($key['uuid'], ['all_buckets' => true]);

$os->deleteKey($key['uuid']);
$os->deleteBucket($bucket['uuid'], true); // true purges the content first
```

Lifecycle rules delete objects in the background, permanently. `putBucketLifecycle()` replaces
every rule and is applied asynchronously (seconds, up to about 12 minutes after a previous change of
the same bucket); objects go within 48 hours of their due date. In a versioned bucket an
expiration only adds a delete marker: add a noncurrent version rule to free space.

```php
$change = $os->putBucketLifecycle($bucket['uuid'], [
    ['id' => 'logs-30d', 'enabled' => true, 'filter' => ['prefix' => 'logs/'], 'expiration' => ['days' => 30]],
    ['id' => 'old-versions', 'enabled' => true, 'noncurrent_version_expiration' => ['noncurrent_days' => 30]],
]);
$lifecycle = $os->getBucketLifecycle($bucket['uuid']); // applied when applied_generation >= generation
$os->deleteBucketLifecycle($bucket['uuid']);
```

#### Object Lock

Object Lock (WORM) keeps object versions from being deleted or overwritten until their
retention date. It can only be enabled when the bucket is created, never later; the bucket
always keeps versioning enabled and is created with deletion protection on.

- `governance`: keys created with `bypass_governance` can still delete a version early (sending
  `x-amz-bypass-governance-retention: true`).
- `compliance`: nobody can delete a version or shorten its retention before the date, CubePath
  included. Only organizations that support enabled for it can use it.

```php
$vault = $os->createBucket([
    'name' => 'veeam-repo',
    'tier' => 'infrequent_access',
    'object_lock' => true, // implies versioning
    'object_lock_default' => ['mode' => 'governance', 'days' => 30], // or 'years' => N
    'accept_object_lock_terms' => true,
]);
var_dump($vault['object_lock']['enabled']);

// Change the default retention (a compliance rule can only be kept or lengthened); the last
// argument accepts the terms, needed when the rule turns compliance on or gets longer
$os->setBucketObjectLock($vault['uuid'], ['mode' => 'governance', 'years' => 1], true);
$os->setBucketObjectLock($vault['uuid'], null); // remove it

// A key that may delete governance versions early (read_write only)
$os->createKey(['name' => 'veeam', 'tier' => 'infrequent_access', 'permission' => 'read_write', 'bypass_governance' => true]);

// Delete: disable protection first. The third argument (with force) also purges governance
// versions. Versions under compliance or a legal hold are kept: the bucket stays with
// locked_content_kept set and keeps being billed until their retention ends.
$os->deleteBucket($vault['uuid'], true, true);
```

#### Replication

A replication copies the new object versions of a source bucket, asynchronously, to one
destination: another CubePath bucket of the same tier, or an external S3 compatible bucket (AWS S3,
Wasabi or another provider) over HTTPS on port 443. Versioning must be enabled on the source (and
on a CubePath destination), and a bucket with Object Lock cannot be a source. A CubePath
destination lives in the same storage cluster, so it is not a disaster recovery copy: use an
external destination for an off site copy. Replication to an external destination is billed as
egress of the source bucket.

```php
// To another bucket of the organization
$repl = $os->createReplication([
    'source_bucket_uuid' => $bucket['uuid'],
    'destination' => ['type' => 'cubepath', 'bucket_uuid' => $backup['uuid']],
    'prefix' => 'img/', // optional; or 'tags' => [['key' => 'backup', 'value' => 'yes']]
]);

// To an external bucket; the secret is never returned
$os->createReplication([
    'source_bucket_uuid' => $bucket['uuid'],
    'destination' => [
        'type' => 'external', 'provider' => 'aws', 'endpoint' => 's3.eu-west-1.amazonaws.com',
        'region' => 'eu-west-1', 'bucket' => 'acme-backup',
        'access_key_id' => getenv('AWS_ACCESS_KEY_ID'), 'secret_access_key' => getenv('AWS_SECRET_ACCESS_KEY'),
    ],
]);

$detail = $os->getReplication($repl['uuid']); // status, health, backfill and metrics
$outgoing = $os->listReplications(['direction' => 'outgoing']);
$os->updateReplication($repl['uuid'], ['enabled' => false]); // pause; true resumes
$os->updateReplication($repl['uuid'], ['prefix' => null]);   // null removes the filter
$os->resyncReplication($repl['uuid'], 7);                    // existing objects older than 7 days; null for all
$os->deleteReplication($repl['uuid']);                       // the replicated data stays
```

To replicate into a bucket of another organization, its owner creates a grant (one use, 1 to 30
days, 7 by default) and shares the token, which is only returned once:

```php
// Owner of the destination bucket
$grant = $os->createReplicationGrant($backup['uuid'], 'for Acme', 7);
echo $grant['token']; // cprg_...
$os->listReplicationGrants($backup['uuid']);
$os->deleteReplicationGrant($grant['uuid']); // revoke it while unused
$os->revokeReplication($incomingUuid);       // stop an incoming replication

// Owner of the source bucket
$os->createReplication([
    'source_bucket_uuid' => $bucket['uuid'],
    'destination' => ['type' => 'cubepath', 'bucket_uuid' => $backupUuid, 'grant_token' => $token],
]);
```

#### Encryption at rest

Every bucket stores its objects encrypted with AES-256 (SSE-S3); there is nothing to configure.
`encryption` on a bucket is `null` until the bucket default is applied, then `algorithm` is
`AES256` and `scope` is `all_objects`, or `new_objects` while objects uploaded before the default
may still be stored unencrypted (they are re-encrypted in the background). SSE-KMS is not
available; SSE-C (your own key in each request) works through any S3 client.

```php
$bucket = $os->getBucket($uuid);
echo $bucket['encryption']['scope'] ?? 'not applied yet';
```

Serve a bucket publicly through the CDN by adding it as an origin of a CDN zone (deleting the
origin stops serving it):

```php
$origin = $client->cdn()->createBucketOrigin($zoneUuid, $bucket['uuid'], 'assets');
```

#### Event Notifications

Send bucket events (`object.created`, `object.removed`, `object.tagging`) to a signed webhook
or to a Cloud Alerts channel. A destination belongs to the organization; a rule on a bucket picks
the events, an optional key prefix and suffix, and the destination. The signing secret is only
returned by `createEventDestination()` and `rotateEventDestinationSecret()`: store it then.
After a rotation the previous secret keeps signing for 24 hours.

```php
$created = $client->objectStorage()->createEventDestination([
    'name' => 'uploads-hook',
    'type' => 'webhook',
    'url'  => 'https://example.com/hooks/storage', // or 'type' => 'notificator', 'notificator_id' => $channelId
]);
$secret = $created['signing_secret']; // whsec_..., shown only now

$rule = $client->objectStorage()->createEventRule($bucket['uuid'], [
    'name'             => 'new-uploads',
    'destination_uuid' => $created['destination']['uuid'],
    'events'           => ['object.created'],
    'prefix'           => 'incoming/',
]); // status "pending" until applied, then "active"

$client->objectStorage()->testEventDestination($created['destination']['uuid']); // sends a cubepath.ping
$page = $client->objectStorage()->listEventDeliveries($created['destination']['uuid'], ['status' => 'failed']);
// Older page: ['before' => $page['next_before']] while next_before is not null (unix milliseconds).

// Manage them: pause a rule, rotate the secret, delete (a destination only once it has no rules)
$rules = $client->objectStorage()->listEventRules($bucket['uuid']);
$client->objectStorage()->updateEventRule($bucket['uuid'], $rule['uuid'], ['enabled' => false]);
$newSecret = $client->objectStorage()->rotateEventDestinationSecret($created['destination']['uuid'])['signing_secret'];
$client->objectStorage()->deleteEventRule($bucket['uuid'], $rule['uuid']);
$destinations = $client->objectStorage()->listEventDestinations();
$client->objectStorage()->deleteEventDestination($created['destination']['uuid']);
```

Verify every webhook delivery before trusting it, against the raw body. `CubePath-Signature`
holds one or more `v1=<hex>` values (`v1=<new>, v1=<previous>` for 24 hours after a rotation), each the HMAC-SHA256 of `CubePath-Timestamp + "." + body`;
`Webhooks::verifyStorageEventSignature()` compares them in constant time and rejects timestamps
more than 5 minutes away:

```php
use Cubepath\StorageEventSignatureException;
use Cubepath\Webhooks;

try {
    Webhooks::verifyStorageEventSignature(
        $secret,
        $_SERVER['HTTP_CUBEPATH_TIMESTAMP'] ?? '',
        file_get_contents('php://input'),
        $_SERVER['HTTP_CUBEPATH_SIGNATURE'] ?? ''
    );
} catch (StorageEventSignatureException $e) {
    http_response_code(401);
    exit;
}
// Deliveries are at least once: deduplicate by the CubePath-Event-Id header.
http_response_code(204);
```

#### Presigned URLs

This SDK talks to the CubePath API, not to S3. To share one object for a while, sign a
presigned GET URL with the official S3 SDK and one of your access keys: endpoint
`https://eu.cubestorage.io`, region `eu`, path style, SigV4. A URL lasts at most 24 hours
(86400 seconds), the file is always downloaded as an attachment (do not set
`ResponseContentDisposition` or any other `response-*` override: they are refused) and every
download counts as egress of the bucket. Deleting the access key that signed a URL cuts it
before it expires. From a terminal, `cubecli s3 presign <bucket>/<key> --expires 6h` does the
same.

```php
use Aws\S3\S3Client;

$s3 = new S3Client([
    'version' => 'latest',
    'region' => 'eu',
    'endpoint' => 'https://eu.cubestorage.io',
    'use_path_style_endpoint' => true,
    'credentials' => ['key' => $key['access_key_id'], 'secret' => $key['secret_access_key']],
]);
$command = $s3->getCommand('GetObject', ['Bucket' => 'my-backups', 'Key' => 'reports/2026-09.pdf']);
$url = (string) $s3->createPresignedRequest($command, '+24 hours')->getUri();
```

### Managed Databases

MySQL, PostgreSQL, Valkey, ClickHouse and Apache Kafka. The plan decides the location. Creating, scaling,
reconfiguring, rotating credentials and deleting run in the background: poll `get()` until the
status is `active` again.

```php
$md = $client->managedDatabases();

// Plans per location (cpu, memory and storage per node; price per node per hour)
$plans = $md->listPlans('postgresql');

$db = $md->create([
    'project_id' => $projectId,
    'name' => 'orders',
    'engine' => 'postgresql', // mysql, postgresql, valkey, clickhouse or kafka (see listEngines())
    'version' => '17.5.0',
    'plan_uuid' => $plans[0]['plans'][0]['uuid'],
    'replicas' => 2,          // see node_counts of the engine
]);
$detail = $md->get($db['uuid']); // poll until $detail['status'] === 'active'

$creds = $md->getCredentials($db['uuid']); // host, port, username, password, uri

// Logical databases and users (the user password is only returned here)
$md->createDatabase($db['uuid'], 'app');
$user = $md->createUser($db['uuid'], 'app_user');
echo $user['password'];

// Tuning, scaling, protection, metrics
$config = $md->getConfig($db['uuid']);
$md->updateConfig($db['uuid'], ['max_connections' => 200]);
$md->scale($db['uuid'], ['replicas' => 3]);
$md->rotateCredentials($db['uuid']);
$md->protection($db['uuid'], true);
$metrics = $md->getMetrics($db['uuid'], ['cpu', 'memory'], '24h'); // over GraphQL, see "GraphQL transport"

$md->delete($db['uuid']);

// What each engine offers: versions, node counts, endpoints, features
$engines = $md->listEngines();

// ClickHouse: users take an access level and the databases they reach (the other engines refuse database_scope)
$md->createUser($db['uuid'], 'ro', null, 'read', ['app']);
$md->updateUser($db['uuid'], $user['uuid'], ['access_level' => 'write', 'database_scope' => null]);

// Apache Kafka: the credentials also carry schema_registry_url, the https address of its Schema Registry (same user and password, HTTP Basic)
$schemaRegistryUrl = $md->getCredentials($db['uuid'])['schema_registry_url'];

// Apache Kafka: topics and ACL rules (a new user has access to nothing until it gets a rule)
$topic = $md->createTopic($db['uuid'], ['name' => 'orders', 'partitions' => 3]);
$md->createACL($db['uuid'], [
    'user_uuid' => $user['uuid'],
    'role' => 'producer_consumer',
    'topic_pattern_type' => 'prefixed',
    'topic_pattern' => 'orders',
]);
$md->scale($db['uuid'], ['replicas' => 1, 'confirm_data_redundancy_loss' => true]); // from 3 servers to 1

// Allowed networks (null opens the database to any address), on-demand backup and restore
$md->update($db['uuid'], ['allowed_cidrs' => ['203.0.113.0/24']]);
// ... and/or your own Managed Lists of kind ip (at most 10); the firewall applies the union
$md->update($db['uuid'], ['allowed_cidr_lists' => ['<list uuid>']]);
$fw = $md->get($db['uuid']);
// $fw['allowed_cidrs'] (typed), $fw['allowed_cidr_lists'] (list UUIDs), $fw['allowed_cidrs_effective'] (applied)
$md->backup($db['uuid']);
$copy = $md->restore($db['uuid'], ['name' => 'orders-copy', 'restore_topics' => ['orders']]);
// Once the restore has finished, the new instance carries the gaps of the backup and the final retention of each topic
$report = $md->get($copy['uuid'])['restore_report'];
foreach ($report['topics'] ?? [] as $t) {
    echo $t['name'], ' ', $t['retention_ms_final'], ' ', count($t['gaps']), "\n";
}
```

### DDoS Mitigation

Protection profiles, filtering rules and traffic captures work on IPs with Premium protection.
A network is a single IP or a CIDR such as `203.0.113.0/24`.

```php
$ddos = $client->ddosMitigation();

$ips = $ddos->listIPs(['has_profile' => false]);

// Protection profile (a CIDR sets every IP in it)
$profile = $ddos->getProfile('203.0.113.10');
$ddos->updateProfile('203.0.113.10', ['udp_validation_level' => 1, 'udp_src_pps' => 500, 'country_mode' => 1]);
// udp_validation_level: 0 off, 1 per-source UDP limit that acts only while the IP is under a UDP
// attack (above udp_threshold_pps), 2 strict (also learns the usual sources and drops the first
// packets of unknown ones under attack). Level 2 needs Always-On mitigation: getProfile() returns
// the read-only udp_validation_level_2_allowed. Both levels need udp_threshold_pps > 0.
// udp_src_pps is 100..65534 and not above udp_threshold_pps; 0 or empty = udp_threshold_pps / 4
// (minimum 100). When udp_src_pps is left out of an update, its stored value is kept.
$ddos->updateProfile('203.0.113.10', ['udp_validation_level' => 2]); // Always-On only
$ddos->setProfileCountries('203.0.113.10', ['CN', 'RU']); // with country_mode 1 (block list)
$ddos->deleteProfile('203.0.113.10'); // back to the defaults

// Filtering rules: protocol 6 = TCP, action 0 = DROP
$ddos->createFirewallRule(['network' => '203.0.113.10', 'protocol' => 6, 'dst_port' => 23, 'action' => 0]);
$rules = $ddos->listFirewallRules('203.0.113.10');
$ddos->deleteFirewallRule($rules['rules'][0]['id']);

// Prefix lists
$ddos->createPrefixList('office', 'HQ ranges');
$lists = $ddos->listPrefixLists();
$ddos->addPrefixListEntry($listUuid, '198.51.100.0/24');
$ddos->setProfilePrefixLists('203.0.113.10', [$listUuid]);

// Packet captures and PASS/DROP statistics
$stats = $ddos->getTrafficStats([
    'start_time' => '2026-09-30T10:00:00Z',
    'end_time' => '2026-09-30T11:00:00Z',
    'interval' => '5m',
]);
```

### Cloud Alerts

Notify a channel (email, Slack, Discord, PagerDuty, Squadcast, Teams, Telegram or a signed webhook) when a signal of a resource (a VPS, baremetal server,
Kubernetes cluster, load balancer, NAT gateway, CDN zone, Object Storage bucket...) crosses a
threshold, or when the resource gets into a bad state. `catalog()` lists what can be watched.

```php
$alerts = $client->cloudAlerts();

$channel = $alerts->createNotificator([
    'name' => 'ops',
    'type' => 'slack', // email, slack, discord, pagerduty, squadcast, signed_webhook, teams or telegram
    'config' => ['webhook_url' => 'https://hooks.slack.com/services/...'],
]);

$alert = $alerts->create([
    'project_id' => $projectId,
    'name' => 'High CPU',
    'target_type' => 'vps',      // a type of the catalog: vps, baremetal, kubernetes_cluster, load_balancer...
    'target_id' => (string) $vpsId,
    'metric_type' => 'cpu',      // a key of the catalog for the target type
    'operator' => 'gt',          // gt, lt, gte, lte or eq (not for a state signal)
    'threshold' => 90,
    'duration_seconds' => 300,
    'actions' => [['action_type' => 'notify', 'notificator_id' => $channel['id']]],
]);

// Monthly Object Storage budget: notifies once when 50 USD have been billed this month and
// resets on the 1st (UTC). Only gt and gte; duration and cooldown are ignored.
$budget = $alerts->create([
    'project_id' => $projectId,
    'name' => 'Object Storage budget',
    'target_type' => 'organization',
    'target_id' => (string) $organizationId,
    'metric_type' => 'storage_cost_month', // or storage_egress_gb_month
    'operator' => 'gte',
    'threshold' => 50,
    'actions' => [['action_type' => 'notify', 'notificator_id' => $channel['id']]],
]);

// Bucket size above 500 GiB (create it in the bucket's project). Buckets also support
// storage_egress_gb_month, storage_error_rate_5xx and storage_error_rate_403.
$bucketAlert = $alerts->create([
    'project_id' => $bucket['project_id'],
    'name' => 'Assets bucket size',
    'target_type' => 'object_storage_bucket',
    'target_id' => $bucket['uuid'],
    'metric_type' => 'storage_size_gb',
    'operator' => 'gt',
    'threshold' => 500,
    'actions' => [['action_type' => 'notify', 'notificator_id' => $channel['id']]],
]);

// A state signal has a fixed condition: no operator and no threshold.
$memory = $alerts->create([
    'project_id' => $projectId,
    'name' => 'Node memory pressure',
    'target_type' => 'kubernetes_cluster',
    'target_id' => $clusterUuid,
    'metric_type' => 'node_memory_pressure',
    'actions' => [['action_type' => 'notify', 'notificator_id' => $channel['id']]],
]);

$catalog = $alerts->catalog(); // targets, signals, units and ranges

$alerts->update($alert['id'], ['status' => 'disabled']);
$events = $alerts->history($alert['id']);

$alerts->delete($alert['id']);
// Settings of the other types go in config (the API stores the secret ones encrypted and returns
// them masked): pagerduty routing_key and region, squadcast, teams and signed_webhook
// webhook_url, telegram bot_token and chat_id.
$types = $alerts->listNotificatorTypes(); // the types and the settings of each one
// New signing secret of a signed_webhook channel (the old one works for 24 hours):
$rotation = $alerts->rotateNotificatorSecret($channel['id']);

$alerts->deleteNotificator($channel['id']);
```

### Video Transcoder

Read a video from a URL or an S3 compatible bucket and write the outputs to an S3 compatible
bucket. Jobs run in the background: poll `getJob()` or pass a `webhook_url`.

```php
$tc = $client->transcoder();

$job = $tc->createJob([
    'input' => ['source' => 'url', 'url' => 'https://example.com/video.mp4'],
    'output' => ['s3' => [
        'endpoint' => 'https://s3.example.com',
        'bucket' => 'media',
        'path' => 'out/',
        'access_key' => '...',
        'secret_key' => '...',
    ]],
    'outputs' => [['type' => 'hls'], ['type' => 'thumbnails']],
]);

$job = $tc->getJob($job['uuid']); // queued, analyzing, encoding, finalizing, completed, failed, canceled
$files = $tc->getJobOutputs($job['uuid']);

// Pages of up to 500 jobs, newest first
$page = $tc->listJobs(['limit' => 100, 'offset' => 0]);

$tc->cancelJob($job['uuid']);
```

### Pricing

```php
// Get all pricing information
$pricing = $client->pricing()->get();
```

### DDoS Attacks

```php
// List DDoS attacks, with the breakdown and traffic of one
$attacks = $client->ddos()->listAttacks();
$details = $client->ddos()->getAttackDetails($attackId);
$graph = $client->ddos()->getAttackTrafficGraph($attackId);
```

### AI Gateway

```php
// List available models
$models = $client->aiGateway()->listModels();

// Chat completion
$response = $client->aiGateway()->chatCompletion([
    'model' => 'openai/gpt-4o',
    'messages' => [
        ['role' => 'user', 'content' => 'Hello!'],
    ],
]);
echo $response['choices'][0]['message']['content'];
```

## GraphQL transport

These methods read through the public GraphQL API (`POST /graphql`) instead of the REST routes they used to call. Names, arguments and return values are the same; the request goes through the same HTTP client, token, retries and headers as every other call, and every request (REST and GraphQL) carries `X-CubePath-Client: cubepath-php-sdk/<version>` and the `cubepath-sdk-php/<version>` user agent.

| Method | GraphQL field |
|---|---|
| `cdn()->getMetrics()`, `cdn()->topJa4()` | `cdnSummary`, `cdnRequests`, `cdnBandwidth`, `cdnBandwidthByRegion`, `cdnCache`, `cdnStatusCodes`, `cdnStatusSeries`, `cdnTopUrls`, `cdnTopCountries`, `cdnTopAsns`, `cdnTopUserAgents`, `cdnTopJa4`, `cdnTopIps`, `cdnTopReferers`, `cdnTopCachedUrls`, `cdnTopUncachedUrls`, `cdnBlocked`, `cdnPops`, `cdnFileExtensions`, `cdnLatency`, `cdnLatencySeries`, `cdnOriginSummary`, `cdnOriginServers`, `cdnOriginSeries`, `cdnWafSummary` with `cdnWafRules`, `cdnWafPaths` and `cdnWafCountries` (type `waf`), `cdnWafEvents` (type `waf/events`) |
| `cdn()->securityAnalytics()`, `cdn()->securityTimeline()` | `cdnSecurityTop`, `cdnSecurityTimeline` |
| `ddosMitigation()->queryTrafficCapture()`, `getTrafficStats()` | `ddosTrafficCapture`, `ddosTrafficStats` |
| `kubernetes()->getMetrics()`, `getNodeMetrics()` | `kubernetesCluster { metrics, nodes { metrics, vps { metrics } } }` |
| `managedDatabases()->getMetrics()` | `managedDatabase { metrics }` |
| `objectStorage()->getUsage()`, `listEventDeliveries()` | `objectStorageUsage`, `objectStorageEventDeliveries` |

The figures the REST routes worked out from the counters (the cache hit rates, the origin error rate, share and offload, the latency percentiles, the DDoS rates per second) are worked out the same way here and rounded as REST rounded them: on the exact value, an exact half to the even digit (`0.485` is `0.48` and `3.125` is `3.12`, where PHP's `round()` gives `0.49` and `3.13`). The cache metrics count only `HIT` and `MISS`, as REST did: the other statuses of the edge (`''`, `ALWAYS-ONLINE`, `CLUSTER`) are neither. A figure REST gave as a decimal number (the rates, the costs and storage of `getUsage()`, the points of the metric series) is a PHP `float` here too, also when it is whole: `28.0` and `0.0`, not `28` and `0` (REST gave a whole `0` for the rates of `getMetrics('cache')` without traffic and for an offload below zero, and so does the SDK).

The `label` of each row of `securityAnalytics()` is the one the REST route gave, and every ranking is one request. By `rule` and by `reason` the server works it out (`displayLabel` of `cdnSecurityTop`): by `rule` the name of the rule of the zone the key stands for (WAF rules included, also when the rule is disabled) or of the protection of the platform (`bf_js` is `Bot protection: browser signals`, `attack_live` is `Under attack`), by `reason` the sentence of the four reasons that have one (`rep_firehol`, `bot_js_score`, `bot_ja4_mismatch`, `bot_no_score`). A key with no name keeps the key: a rule deleted since, the short matcher two rules share, `allow_methods`, `waf`. A rule name is text the customer wrote. The other seven rankings read `label`, which is the same text (the organization for `asn`). `displayLabel`, and `resolvedRule`, which the ranking by `rule` also asks for, are fields the GraphQL API added in December 2026: an API without them rejects the query of these two rankings, a 400 `APIError`; the other seven do not ask for them.

A GraphQL error is thrown as an `APIError` with the status its `extensions.code` stands for: `UNAUTHENTICATED` 401, `FORBIDDEN` 403, `NOT_FOUND` 404, `RATE_LIMITED` 429, `BAD_USER_INPUT` and `QUERY_TOO_COMPLEX` 400, `METRICS_UNAVAILABLE` 503, `INTERNAL_ERROR` 500, and anything else (or no code, as for a rejected query) 400. With several errors the first one with a known code decides. The server sends `RATE_LIMITED` with HTTP 200 and `extensions.retryAfterMs`: the call waits that long and tries again up to `max_retries` times (not when the wait is over 30 s), and the `APIError` that is finally thrown has the wait, in seconds, in `getRetryAfter()`. A request is never repeated against the REST route.

What GraphQL does not return, and so the methods do not either (or only partly):

- `getMetrics()`: the `domain` and, except for `summary`, the `from` and `to` of the window. The window is still the one you asked for (`period_minutes`).
- `getMetrics('origin-servers')`: `origin_uuid`, `origin_name`, `enabled`, `is_backup`, `priority`, `weight` and the `health_*` fields are always `null` (REST joined them from the origin list; use `cdn()->listOrigins()`).
- `getMetrics('origin-servers')`: the rows are the servers of the origin log, as the edge wrote them, and only those. REST matched them with the origins of the zone: it added the origins that got no attempt in the window (zeros, after the others), made one row of the servers that are the same origin (with and without the base path of a signed zone: counts added, the times of the one with more attempts), and gave `server` as the origin's `protocol://address:port` in lower case, or without user info, query and fragment for a server that is no origin. `share_pct` is of the attempts of the rows in both.
- `getMetrics('origin')`: `edge_requests`, `edge_bytes_sent` and both offload percentages are `null` when the window is longer than 1440 minutes, as before.
- `securityAnalytics()`: `domain`, `retention_days` and `visitor_data_visible`.
- `securityAnalytics()` and `securityTimeline()`: `rule_uuid` is sent as the four matcher names the edge writes for the rule (`r` + the first 8 or all 32 hex digits of the uuid, each with and without `_blk`). An unknown `rule_uuid` is no longer a 404, it matches nothing. `rule_names` (a list of matcher names) is an extra filter; with both, an event of either matches.
- `managedDatabases()->getMetrics()`: the range is one of `1h 3h 6h 12h 24h 3d 7d 30d` (the REST route took any `<n>h` or `<n>d`; another value is a 400 from the server); an unknown metric name is a 400; with the metrics store down it is a 503 where REST answered empty series; the answer now carries `step`.
- `getMetrics()`: filters other than the ones of the CDN analytics are ignored by the origin metrics, which have no visitor dimension.
- `queryTrafficCapture()`: `limit` is at most 20000 (REST allowed 100000). Times are sent as Unix seconds; ISO 8601 text without an offset is read as UTC.
- `getNodeMetrics()`: `cpu_m` is the kubelet CPU ratio times the millicores the node can allocate; if the node reports no allocatable CPU the series is left out. The schema has no way to ask for one node, so the call reads every node of the cluster in one request: with more than 8 nodes, 3h to 30d is a 400 `QUERY_TOO_COMPLEX` and 1h still answers; with more than 22 nodes every range is refused. A failed or suspended server of another node does not fail it.
- `listEventDeliveries()`: the bucket names come from one extra read of `listBuckets()` when the page has rows; a bucket that is gone has `bucket_name` null. When the history cannot be read the call throws a 503 `APIError`.

## Error Handling

```php
use Cubepath\CubepathClient;
use Cubepath\APIError;

$client = new CubepathClient('your-api-key');

try {
    $client->vps()->get(999);
} catch (APIError $e) {
    if ($e->isNotFound()) {
        echo 'VPS not found';
    } elseif ($e->isRateLimited()) {
        echo 'Rate limited, retries exhausted';
    } elseif ($e->isServerError()) {
        echo 'Server error';
    } else {
        echo "API error {$e->getStatusCode()}: {$e->getDetail()}";
    }
}
```

### Tokens limited to projects

An API token can be limited to some projects of the organization (a project collaborator's token always is). With such a token:

- `isNotFound()` also means "outside the projects of the token": a resource of another project gets the same 404 as one that does not exist. `vps()->get()`, `baremetal()->get()` and `projects()->get()` look the resource up in `GET /projects/` and throw an `APIError` with status 404 when it is not there (before, `vps()->get()` and `baremetal()->get()` threw a plain `RuntimeException`; `APIError` now extends `RuntimeException`, so code that caught that still works).
- A route of the organization (floating IPs, alert channels, creating or deleting projects...) answers 403: use `$e->isForbidden()`.
- A call that creates a resource needs an explicit project id. Without one the API does not pick a "default project": it answers 400 `project.id_required`.
- `$client->isLimited()` is true once any answer carried the `X-CubePath-Limited: projects` header (success or error). It stays true for the life of the client, and it is false before the first answer.
- `$client->account()->me()` (token scope `account:read`) returns `project_access`: `mode` (`all` or `selected`), the `projects` the token reaches (`id`, `name`, `role`) and `token_limited`.

```php
try {
    $client->vps()->get($vpsId);
} catch (APIError $e) {
    if ($e->isNotFound() && $client->isLimited()) {
        // not found, or outside the projects of this token: do not treat it as "already deleted"
    }
}
```

## Related Projects

- [cubepath-go-sdk](https://github.com/CubePathInc/cubepath-go-sdk) - Go SDK
- [cubepath-node-sdk](https://github.com/CubePathInc/cubepath-node-sdk) - Node.js SDK
- [cubepath-python-sdk](https://github.com/CubePathInc/cubepath-python-sdk) - Python SDK
- [cubecli](https://github.com/CubePathInc/cubecli) - CLI tool
- [terraform-provider-cubepath](https://github.com/CubePathInc/terraform-provider-cubepath) - Terraform provider

## License

MIT
