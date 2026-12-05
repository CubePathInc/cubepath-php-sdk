<?php

namespace Cubepath\Services;

use Cubepath\CubepathClient;

class KubernetesService
{
    private CubepathClient $client;

    public function __construct(CubepathClient $client)
    {
        $this->client = $client;
    }

    // --- Cluster management ---

    public function listVersions(): array
    {
        return $this->client->get('/kubernetes/versions');
    }

    public function listPlans(string $version = ''): array
    {
        $path = '/kubernetes/plans';
        if ($version !== '') {
            $path .= "?version={$version}";
        }
        return $this->client->get($path);
    }

    public function list(): array
    {
        return $this->client->get('/kubernetes/');
    }

    public function get(string $clusterUUID): array
    {
        return $this->client->get("/kubernetes/{$clusterUUID}");
    }

    /**
     * Create a Kubernetes cluster.
     *
     * @param array $params {
     *     @type int    $project_id         Project ID
     *     @type string $name               Cluster name
     *     @type string $location_name      Location
     *     @type string $version            K8s version (optional)
     *     @type bool   $ha_control_plane   HA control plane
     *     @type array  $node_pools         Array of {name, plan, count}
     *     @type array  $network            Network config (optional)
     *     @type bool   $allocate_ipv4      Allocate a public IPv4 address (optional, default true)
     *     @type bool   $allocate_ipv6      Allocate a public IPv6 address (optional, default true)
     * }
     * @return array Contains detail, uuid
     */
    public function create(array $params): array
    {
        return $this->client->post('/kubernetes/', $params);
    }

    public function update(string $clusterUUID, array $params): array
    {
        return $this->client->patch("/kubernetes/{$clusterUUID}", $params);
    }

    public function delete(string $clusterUUID): array
    {
        return $this->client->delete("/kubernetes/{$clusterUUID}");
    }

    /**
     * Get kubeconfig for a cluster.
     *
     * @param string $clusterUUID
     * @return string Kubeconfig YAML content
     */
    public function getKubeconfig(string $clusterUUID): string
    {
        $raw = $this->client->getRaw("/kubernetes/{$clusterUUID}/kubeconfig");
        $data = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && isset($data['kubeconfig'])) {
            return $data['kubeconfig'];
        }
        return $raw;
    }

    /**
     * Regenerate the cluster kubeconfig: issues a new client certificate
     * (generation N+1) and revokes the previous one within seconds. Every tool
     * using the old kubeconfig stops working.
     *
     * Returns once the task is queued (202). Poll get($uuid)['credential'] until
     * 'regenerating' is false: 'generation' > 'base_generation' means done, equal
     * means it failed.
     *
     * Sent exactly once: never retried automatically (a 429 here is a 10-minute
     * cooldown, not a transient limit).
     *
     * @param string $clusterUUID
     * @return array{detail: string, mode: string, base_generation: int}
     */
    public function regenerateKubeconfig(string $clusterUUID): array
    {
        return $this->client->postOnce("/kubernetes/{$clusterUUID}/kubeconfig/regenerate");
    }

    public function move(string $clusterUUID, int $projectId): array
    {
        return $this->client->post("/kubernetes/{$clusterUUID}/move", [
            'project_id' => $projectId,
        ]);
    }

    /**
     * Enable or disable delete protection.
     */
    public function protection(string $clusterUUID, bool $enabled): array
    {
        return $this->client->post("/kubernetes/{$clusterUUID}/protection", [
            'enabled' => $enabled,
        ]);
    }

    /**
     * Cluster time series (nodes_ready, nodes_total, pods_pending, pods_failed, ...).
     *
     * @param string $clusterUUID
     * @param string $timeRange 1h (default), 3h, 6h, 12h, 24h, 3d, 7d or 30d
     * @return array Contains start, end, step, metrics (name => list of [timestamp, value])
     */
    public function getMetrics(string $clusterUUID, string $timeRange = '1h'): array
    {
        return $this->client->get("/kubernetes/{$clusterUUID}/metrics", ['time_range' => $timeRange]);
    }

    /**
     * Time series of one node of the cluster.
     *
     * @param string $clusterUUID
     * @param string $nodeName
     * @param string $timeRange 1h (default), 3h, 6h, 12h, 24h, 3d, 7d or 30d
     * @return array Contains start, end, step, metrics
     */
    public function getNodeMetrics(string $clusterUUID, string $nodeName, string $timeRange = '1h'): array
    {
        return $this->client->get(
            "/kubernetes/{$clusterUUID}/nodes/" . rawurlencode($nodeName) . '/metrics',
            ['time_range' => $timeRange]
        );
    }

    public function listLoadBalancers(string $clusterUUID): array
    {
        return $this->client->get("/kubernetes/{$clusterUUID}/loadbalancers");
    }

    // --- Node Pools ---

    public function listNodePools(string $clusterUUID): array
    {
        return $this->client->get("/kubernetes/{$clusterUUID}/node-pools/");
    }

    public function createNodePool(string $clusterUUID, array $params): array
    {
        return $this->client->post("/kubernetes/{$clusterUUID}/node-pools/", $params);
    }

    public function updateNodePool(string $clusterUUID, string $poolUUID, array $params): array
    {
        return $this->client->patch("/kubernetes/{$clusterUUID}/node-pools/{$poolUUID}", $params);
    }

    public function deleteNodePool(string $clusterUUID, string $poolUUID): array
    {
        return $this->client->delete("/kubernetes/{$clusterUUID}/node-pools/{$poolUUID}");
    }

    public function addNodes(string $clusterUUID, string $poolUUID, int $count): array
    {
        return $this->client->post("/kubernetes/{$clusterUUID}/node-pools/{$poolUUID}/nodes", [
            'count' => $count,
        ]);
    }

    public function removeNode(string $clusterUUID, string $poolUUID, string $vpsId): array
    {
        return $this->client->delete("/kubernetes/{$clusterUUID}/node-pools/{$poolUUID}/nodes/{$vpsId}");
    }

    // --- Addons ---

    public function listAvailableAddons(): array
    {
        return $this->client->get('/kubernetes/addons');
    }

    public function getAddon(string $slug): array
    {
        return $this->client->get("/kubernetes/addons/{$slug}");
    }

    public function listInstalledAddons(string $clusterUUID): array
    {
        return $this->client->get("/kubernetes/{$clusterUUID}/addons");
    }

    public function installAddon(string $clusterUUID, string $slug, ?array $customValues = null): array
    {
        $body = [];
        if ($customValues !== null && !empty($customValues)) {
            $body['custom_values'] = $customValues;
        }
        return $this->client->post("/kubernetes/{$clusterUUID}/addons/{$slug}/install", $body);
    }

    public function uninstallAddon(string $clusterUUID, string $addonUUID): array
    {
        return $this->client->delete("/kubernetes/{$clusterUUID}/addons/{$addonUUID}");
    }
}
