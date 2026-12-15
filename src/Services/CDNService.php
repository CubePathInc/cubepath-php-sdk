<?php

namespace Cubepath\Services;

use Cubepath\CubepathClient;
use Cubepath\GraphQL\RestShape;

class CDNService
{
    /** Actions of a firewall rule (action_config.action of firewall_ip, firewall_country, firewall_asn; firewall_ua takes block and challenge). A rule without action blocks. */
    public const FIREWALL_ACTIONS = ['block', 'challenge', 'allow'];

    /** Protections a bypass rule can skip, added to action_config.skip. */
    public const BYPASS_SKIPS = ['bot_protection', 'reputation'];

    /** Values of the "by" parameter of securityAnalytics(). ip, user_agent and ja4 need the cdn_visitors:view permission. */
    public const SECURITY_ANALYTICS_BY = ['reason', 'rule', 'ip', 'asn', 'country', 'path', 'user_agent', 'pop', 'ja4'];

    /** Values of the "action" filter of the security analytics. */
    public const SECURITY_ANALYTICS_ACTIONS = ['blocked', 'challenged', 'rate_limited', 'monitored'];

    /** Values of action_config.by of a rate_limit rule (header, cookie and query need by_name). */
    public const RATE_LIMIT_BY = ['ip', 'ip_path', 'net', 'asn', 'country', 'ja4', 'header', 'cookie', 'query'];

    /** Values of action_config.action of a rate_limit rule. */
    public const RATE_LIMIT_ACTIONS = ['block', 'challenge'];

    private CubepathClient $client;

    public function __construct(CubepathClient $client)
    {
        $this->client = $client;
    }

    // --- Zones ---

    public function listZones(): array
    {
        return $this->client->get('/cdn/zones');
    }

    /**
     * Get a zone. Besides the usual fields the detail carries:
     * - cache_limits: the cache limits (see getCacheLimits()); read only, set by the CubePath team.
     * - bot_protection: {mode, ai_crawlers, available, log_available}; mode is off, log, challenge or block.
     * - security: {level, level_effective, available, lists}; level is off, low, medium or high and
     *   level_effective is "under_attack" while the Under Attack mode is on.
     */
    public function getZone(string $zoneUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}");
    }

    public function createZone(array $params): array
    {
        return $this->client->post('/cdn/zones', $params);
    }

    /**
     * Update a zone. Besides the usual fields it takes bot_protection ({mode?, ai_crawlers?}, mode
     * off, log, challenge or block, ai_crawlers allow or block) and security ({level?}, off, low,
     * medium or high; under_attack is not a level, use the Under Attack settings). Only the keys
     * you send change.
     */
    public function updateZone(string $zoneUUID, array $params): array
    {
        return $this->client->patch("/cdn/zones/{$zoneUUID}", $params);
    }

    public function deleteZone(string $zoneUUID): array
    {
        return $this->client->delete("/cdn/zones/{$zoneUUID}");
    }

    /**
     * Get zone pricing (returns raw JSON).
     */
    public function getZonePricing(string $zoneUUID): string
    {
        return $this->client->getRaw("/cdn/zones/{$zoneUUID}/pricing");
    }

    public function listPlans(): array
    {
        return $this->client->get('/cdn/plans');
    }

    // --- Origins ---

    public function listOrigins(string $zoneUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}/origins");
    }

    /**
     * Create an origin. To serve a CubePath Object Storage bucket, pass object_storage_bucket_uuid
     * with only name, weight, priority and is_backup (see createBucketOrigin()).
     *
     * Health check fields (all optional, the server defaults apply when they are left out):
     * health_check_enabled (bool), health_check_type ("tcp" default or "http"; "http" needs
     * health_check_enabled true), health_check_path (only used with "http", default "/"),
     * health_check_method ("GET" default or "HEAD"), health_check_expected_status (default "2xx 3xx",
     * 1 to 8 statuses like "200" or classes like "2xx" separated by spaces), health_check_interval
     * (seconds, 5-300, default 10) and health_check_threshold (1-10, default 3).
     *
     * The returned origin also carries the read only health_status (healthy, unhealthy or unknown,
     * unknown also, meaning not checked, when no origin of the zone has health_check_enabled), health_detail (why it
     * is down, or null) and health_changed_at (ISO 8601 UTC, or null).
     */
    public function createOrigin(string $zoneUUID, array $params): array
    {
        return $this->client->post("/cdn/zones/{$zoneUUID}/origins", $params);
    }

    /**
     * Serve a CubePath Object Storage bucket through this zone. The API fills the address, TLS,
     * health check and read only credentials of the bucket. Deleting the origin stops serving it.
     *
     * @param string $zoneUUID
     * @param string $bucketUUID
     * @param string $name
     * @param array  $options {
     *     @type int  $weight    (optional)
     *     @type int  $priority  (optional)
     *     @type bool $is_backup (optional)
     * }
     * @return array Contains uuid, name, address, object_storage_bucket_uuid, detail
     */
    public function createBucketOrigin(string $zoneUUID, string $bucketUUID, string $name, array $options = []): array
    {
        $allowed = array_intersect_key($options, array_flip(['weight', 'priority', 'is_backup']));
        return $this->createOrigin($zoneUUID, array_merge($allowed, [
            'name' => $name,
            'object_storage_bucket_uuid' => $bucketUUID,
        ]));
    }

    /**
     * Update an origin. Fields left out stay unchanged, including the health check fields
     * described in createOrigin().
     */
    public function updateOrigin(string $zoneUUID, string $originUUID, array $params): array
    {
        return $this->client->patch("/cdn/zones/{$zoneUUID}/origins/{$originUUID}", $params);
    }

    public function deleteOrigin(string $zoneUUID, string $originUUID): array
    {
        return $this->client->delete("/cdn/zones/{$zoneUUID}/origins/{$originUUID}");
    }

    // --- Rules ---

    public function listRules(string $zoneUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}/rules");
    }

    public function getRule(string $zoneUUID, string $ruleUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}/rules/{$ruleUUID}");
    }

    public function createRule(string $zoneUUID, array $params): array
    {
        return $this->client->post("/cdn/zones/{$zoneUUID}/rules", $params);
    }

    public function updateRule(string $zoneUUID, string $ruleUUID, array $params): array
    {
        return $this->client->patch("/cdn/zones/{$zoneUUID}/rules/{$ruleUUID}", $params);
    }

    public function deleteRule(string $zoneUUID, string $ruleUUID): array
    {
        return $this->client->delete("/cdn/zones/{$zoneUUID}/rules/{$ruleUUID}");
    }

    // --- WAF Rules ---

    public function listWAFRules(string $zoneUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}/waf-rules");
    }

    public function getWAFRule(string $zoneUUID, string $ruleUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}/waf-rules/{$ruleUUID}");
    }

    public function createWAFRule(string $zoneUUID, array $params): array
    {
        return $this->client->post("/cdn/zones/{$zoneUUID}/waf-rules", $params);
    }

    public function updateWAFRule(string $zoneUUID, string $ruleUUID, array $params): array
    {
        return $this->client->patch("/cdn/zones/{$zoneUUID}/waf-rules/{$ruleUUID}", $params);
    }

    public function deleteWAFRule(string $zoneUUID, string $ruleUUID): array
    {
        return $this->client->delete("/cdn/zones/{$zoneUUID}/waf-rules/{$ruleUUID}");
    }

    // --- Metrics ---

    /**
     * Get CDN metrics (returns raw JSON). Read through the public GraphQL API; the JSON has the shape
     * the metrics routes of the REST API had, except zone domain and the from/to of the window (the
     * routes that carried them) which GraphQL does not return. See the README, "GraphQL transport".
     *
     * @param string     $zoneUUID
     * @param string     $metricType One of summary, requests, bandwidth, cache, status-codes, top-urls,
     *                               top-countries, top-asn, top-user-agents, blocked, pops, file-extensions, top-ja4
     * @param array|null $params {
     *     @type int    $minutes          Window in minutes (default 60)
     *     @type int    $interval_seconds Bucket size of time series (requests, bandwidth, cache)
     *     @type string $group_by         "time" or "region" (bandwidth)
     *     @type int    $limit            Rows of the top-* and file-extensions lists
     *     @type string $country          Filter by country code, or a comma separated list (optional)
     *     @type string $asn              Filter by ASN, or a comma separated list of integers (optional)
     *     @type string $status_range     Filter by status class, e.g. "5xx" (optional)
     *     @type string $status           Filter by status code, or a comma separated list of integers; wins over status_range (optional)
     *     @type string $cache_status     Filter by cache status, e.g. "HIT" (optional)
     *     @type string $device_type      Filter by device type (optional)
     *     @type string $path_prefix      Filter by path prefix (optional)
     *     (A route that is itself the breakdown by a filter ignores that filter: top-countries ignores country, top-asn asn,
     *     top-cached-urls and top-uncached-urls cache_status, status-codes and status-series status and status_range,
     *     blocked status, status_range and cache_status.)
     *     @type string $compare          "previous_period" adds previous and delta to summary (optional)
     * }
     * @return string Raw JSON response
     */
    public function getMetrics(string $zoneUUID, string $metricType, ?array $params = null): string
    {
        return RestShape::cdnMetrics($this->client, $zoneUUID, $metricType, $params);
    }

    /**
     * Most frequent JA4 TLS fingerprints of the zone (needs the cdn_visitors:view permission).
     *
     * @param string     $zoneUUID
     * @param array|null $params Same keys as getMetrics()
     * @return array {zone_uuid, domain, period_minutes, data: [{ja4, requests, user_agent_sample}]}
     */
    public function topJa4(string $zoneUUID, ?array $params = null): array
    {
        return json_decode($this->getMetrics($zoneUUID, 'top-ja4', $params), true) ?? [];
    }

    // --- Cache limits ---

    /**
     * Limits of the cache of the zone and how much of them is used. They are set by the CubePath
     * team and are read only for you; null is no limit.
     *
     * @return array {max_object_bytes, min_rule_ttl_seconds, cache_rules: {max, used},
     *               cache_key: {level, max_query_params, max_vary_headers},
     *               stale: {max_grace_seconds, max_stale_if_error_seconds},
     *               purge: {per_hour, heavy_per_hour, used_last_hour, heavy_used_last_hour},
     *               quota_bytes, quota_bytes_used, analytics_days}
     */
    public function getCacheLimits(string $zoneUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}/cache-limits");
    }

    // --- Security analytics ---

    /**
     * Security events of the zone ranked by one dimension.
     *
     * @param string     $zoneUUID
     * @param string     $by     One of SECURITY_ANALYTICS_BY
     * @param array|null $params {
     *     @type int    $minutes   1 to 43200 (default 60)
     *     @type string $action    One of SECURITY_ANALYTICS_ACTIONS
     *     @type string $reason    Only this block reason
     *     @type string $rule_uuid Only the events of this rule (sent as the four matcher names the edge writes for it)
     *     @type string[] $rule_names Only the events of these matcher names of the edge (r + 8 or 32 hex digits, maybe _blk); with rule_uuid, either one
     *     @type int    $limit     1 to 100 (default 20)
     * }
     * @return array {zone_uuid, period_minutes, by,
     *               data: [{key, label, events, blocked, challenged, monitored, rate_limited}]}
     *               label is the readable name the server resolved: by rule the name of the rule
     *               of the zone or of the protection of the platform, by reason the sentence of
     *               the reason, the key when it has none (the organization for asn)
     *               (read through GraphQL: no domain, retention_days or visitor_data_visible;
     *               by rule and by reason the API must serve displayLabel, see the README)
     */
    public function securityAnalytics(string $zoneUUID, string $by, ?array $params = null): array
    {
        return RestShape::securityAnalytics($this->client, $zoneUUID, $by, $params);
    }

    /**
     * Security events of the zone over time.
     *
     * @param array|null $params {
     *     @type int    $minutes   1 to 43200 (default 60)
     *     @type int    $bucket    Width of each point in seconds, 60 to 86400 (default 300, or the smallest width that keeps the window within 1500 points)
     *     @type string $action    One of SECURITY_ANALYTICS_ACTIONS
     *     @type string $reason    Only this block reason
     *     @type string $rule_uuid Only the events of this rule (sent as the four matcher names the edge writes for it)
     *     @type string[] $rule_names Only the events of these matcher names of the edge (r + 8 or 32 hex digits, maybe _blk); with rule_uuid, either one
     * }
     * @return array List of {ts, blocked, challenged, monitored, rate_limited}
     */
    public function securityTimeline(string $zoneUUID, ?array $params = null): array
    {
        return RestShape::securityTimeline($this->client, $zoneUUID, $params);
    }

    /**
     * Re-trigger automatic SSL issuance for the zone's current custom_domain.
     * Use after fixing a missing/incorrect CNAME — the PATCH zone flow only
     * queues a cert task when custom_domain changes, so this is the way to
     * retry without resetting the field.
     */
    public function requestSsl(string $zoneUUID): array
    {
        return $this->client->post("/cdn/zones/{$zoneUUID}/request-ssl");
    }

    /**
     * Reassign a CDN zone to a different project in the same organization.
     */
    public function moveZoneToProject(string $zoneUUID, int $projectId): array
    {
        return $this->client->post("/cdn/zones/{$zoneUUID}/move-project", [
            'project_id' => $projectId,
        ]);
    }

    // --- Cache purge ---

    /**
     * Purge cached files of the zone, on the system hostname and the custom domain.
     *
     * @param string $zoneUUID
     * @param array  $params {
     *     @type string[] $paths      Up to 100 paths starting with "/" (optional)
     *     @type bool     $everything Purge every cached file instead (optional)
     * }
     * @return array Contains detail, purge_uuid, status
     */
    public function purgeCache(string $zoneUUID, array $params): array
    {
        return $this->client->post("/cdn/zones/{$zoneUUID}/purge-cache", $params);
    }

    /**
     * List the recent cache purges of the zone with their progress per PoP.
     *
     * @param string $zoneUUID
     * @return array List of purges (purge_uuid, scope, paths, status, requested_at, completed_at,
     *               nodes, pops)
     */
    public function listPurges(string $zoneUUID): array
    {
        return $this->client->get("/cdn/zones/{$zoneUUID}/purge-cache");
    }

    // --- Token authentication ---

    /**
     * Generate a new token authentication secret. URLs signed with the old one stop working.
     *
     * @param string $zoneUUID
     * @return array Contains detail, token_auth_secret
     */
    public function rotateTokenSecret(string $zoneUUID): array
    {
        return $this->client->post("/cdn/zones/{$zoneUUID}/token-auth/rotate-secret");
    }

    /**
     * Sign a URL of a zone with token authentication enabled.
     *
     * @param string      $zoneUUID
     * @param string      $path      Path starting with "/"
     * @param int         $expiresIn Validity in seconds, 60 to 604800 (default 3600)
     * @param string|null $clientIp  Required when the zone binds tokens to the client IP
     * @return array Contains detail, signed_url, token, expires
     */
    public function signURL(string $zoneUUID, string $path, int $expiresIn = 3600, ?string $clientIp = null): array
    {
        $body = ['path' => $path, 'expires_in' => $expiresIn];
        if ($clientIp !== null) {
            $body['client_ip'] = $clientIp;
        }
        return $this->client->post("/cdn/zones/{$zoneUUID}/token-auth/sign-url", $body);
    }
}
