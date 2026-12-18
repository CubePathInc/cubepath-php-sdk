<?php

namespace Cubepath\Services;

use Cubepath\BaremetalRef;
use Cubepath\CubepathClient;

/**
 * Cloud Alerts: watch a signal of a resource (a VPS, a baremetal server, a Kubernetes cluster, a
 * load balancer, an Object Storage bucket...) and notify a channel (Slack, Discord or email) when
 * it crosses a threshold or, for the signals that are a state of the resource, when the resource
 * gets into a bad state. catalog() lists what can be watched; the API checks the target, the
 * signal and the condition when the alert is created. An organization can have up to 50 alerts.
 *
 * Monthly metrics (storage_cost_month and storage_egress_gb_month) notify once per month as soon
 * as the threshold is crossed and reset on the 1st (UTC). They only accept the "gt" and "gte"
 * operators and ignore duration_seconds and cooldown_seconds.
 */
class CloudAlertService
{
    private CubepathClient $client;

    public function __construct(CubepathClient $client)
    {
        $this->client = $client;
    }

    // --- Alerts ---

    /**
     * What can be watched, the same for every account.
     *
     * @return array {
     *     @type int   $version
     *     @type array $targets Each {type, id_kind, signals}: type is the value of target_type,
     *                          id_kind says which id target_id takes (for example "vps_id" or
     *                          "kubernetes_cluster_uuid") and each signal has key (the value of
     *                          metric_type), kind ("threshold" or "state"), unit, range,
     *                          range_min_exclusive, operators, defaults (threshold is null when
     *                          the customer has to choose one), hysteresis, monthly, suggested,
     *                          suggest_order, and fixed (state signals) or engines (some managed
     *                          database signals) when they apply.
     *     @type array $limits  Lowest and highest duration_seconds, cooldown_seconds and
     *                          renotify_seconds
     * }
     */
    public function catalog(): array
    {
        return $this->client->get('/triggers/catalog');
    }

    /**
     * List alerts.
     *
     * @param array $filters {
     *     @type int    $project_id (optional)
     *     @type string $status     "enabled", "disabled", "triggered" or "resolved" (optional)
     * }
     * @return array List of alerts (id, project_id, name, target_type, target_id, target_name,
     *               metric_type, rule_kind, operator, threshold, status, actions_count, ...).
     *               target_name is the name of the watched resource, when it has one, and null
     *               otherwise. rule_kind is "threshold" or "state".
     */
    public function list(array $filters = []): array
    {
        return $this->client->get('/triggers/', $filters);
    }

    /**
     * Get an alert with its actions.
     *
     * @param string $alertId
     * @return array
     */
    public function get(string $alertId): array
    {
        return $this->client->get("/triggers/{$alertId}");
    }

    /**
     * Create an alert.
     *
     * @param array $params {
     *     @type int    $project_id       Project ID (required)
     *     @type string $name             Alert name (required)
     *     @type string $description      (optional)
     *     @type string $target_type      Kind of resource to watch, as listed by catalog() (for
     *                                    example "vps", "baremetal", "availability_group",
     *                                    "kubernetes_cluster", "load_balancer", "nat_gateway",
     *                                    "cdn_zone", "managed_database", "object_storage_bucket"
     *                                    or "organization") (required)
     *     @type string $target_id        VPS ID, or the uuid of the other resources (baremetal
     *                                    server uuid included); the catalog says which id each
     *                                    target takes. For the organization, its ID as a string
     *                                    (required). A bucket alert must be created in the bucket's
     *                                    project; an organization alert is listed under project_id
     *                                    and deleted with it.
     *     @type string $metric_type      Signal to watch, a key of catalog() for the target type
     *                                    (required)
     *     @type string $operator         "gt", "lt", "gte", "lte" or "eq", as the signal allows
     *                                    (monthly signals only "gt" or "gte"). Required for a
     *                                    threshold signal; leave it out for a state signal.
     *     @type float  $threshold        Required for a threshold signal, in the unit and within the
     *                                    range of the signal in the catalog; leave it out for a state
     *                                    signal, whose condition is fixed.
     *     @type int    $duration_seconds How long the condition must hold (optional, default 300,
     *                                    ignored by monthly metrics)
     *     @type int    $cooldown_seconds Minimum time between notifications (optional, default 600,
     *                                    ignored by monthly metrics)
     *     @type array  $actions          List of {action_type: "notify", notificator_id} (required)
     * }
     * @return array The created alert
     */
    public function create(array $params): array
    {
        if (array_key_exists('target_id', $params)) {
            $params['target_id'] = BaremetalRef::target($params['target_type'] ?? null, $params['target_id']);
        }
        return $this->client->post('/triggers/', $params);
    }

    /**
     * Update an alert; omitted keys are left unchanged. Passing actions replaces them all.
     * Set status to "disabled" or "enabled" to pause or resume it.
     *
     * @param string $alertId
     * @param array  $params Same keys as create() plus status
     * @return array The updated alert
     */
    public function update(string $alertId, array $params): array
    {
        if (array_key_exists('target_id', $params)) {
            $params['target_id'] = BaremetalRef::target($params['target_type'] ?? null, $params['target_id']);
        }
        return $this->client->put("/triggers/{$alertId}", $params);
    }

    /**
     * Delete an alert.
     *
     * @param string $alertId
     * @return array Empty
     */
    public function delete(string $alertId): array
    {
        return $this->client->delete("/triggers/{$alertId}");
    }

    /**
     * Fired and resolved events of an alert, newest first.
     *
     * @param string $alertId
     * @param int    $limit
     * @return array
     */
    public function history(string $alertId, int $limit = 50): array
    {
        return $this->client->get("/triggers/{$alertId}/history", ['limit' => $limit]);
    }

    // --- Notification channels ---

    /**
     * List notification channels.
     *
     * @return array List of channels (id, name, type, config, enabled, ...). The secret settings in
     *               config (webhook URLs, routing keys, bot tokens) are masked.
     */
    public function listNotificators(): array
    {
        return $this->client->get('/triggers/notificators/');
    }

    /**
     * Get a notification channel.
     *
     * @param string $notificatorId
     * @return array
     */
    public function getNotificator(string $notificatorId): array
    {
        return $this->client->get("/triggers/notificators/{$notificatorId}");
    }

    /**
     * Create a notification channel.
     *
     * @param array $params {
     *     @type string $name    (required)
     *     @type string $type    "email", "slack", "discord", "pagerduty", "squadcast", "betterstack",
     *                           "signed_webhook", "teams" or "telegram" (required); the API may add more,
     *                           see listNotificatorTypes()
     *     @type array  $config  One flat array of text settings; the API stores the secret ones encrypted.
     *                           slack, discord, squadcast, betterstack, teams: webhook_url.
     *                           pagerduty: routing_key (32 characters) and region ("us" or "eu").
     *                           signed_webhook: webhook_url and optionally auth_token; the signing secret
     *                           is created by the API and returned once in the signing_secret key of the
     *                           response.
     *                           telegram: bot_token and chat_id.
     *                           pagerduty, squadcast, betterstack and signed_webhook also take severity
     *                           ("auto", "critical", "error", "warning", "info"); all but email, slack and
     *                           discord take lang ("en" or "es"). Email needs nothing.
     *     @type bool   $enabled (optional, default true)
     * }
     * @return array The created channel (id, name, type, config with the secrets masked, enabled,
     *               signing_secret on a new signed_webhook, warnings)
     */
    public function createNotificator(array $params): array
    {
        return $this->client->post('/triggers/notificators/', $params);
    }

    /**
     * Update a notification channel.
     *
     * @param string $notificatorId
     * @param array  $params {
     *     @type string $name    (optional)
     *     @type array  $config  (optional) Only what you send changes: a secret you leave out, or send
     *                           masked, keeps its value
     *     @type bool   $enabled (optional)
     * }
     * @return array The updated channel
     */
    public function updateNotificator(string $notificatorId, array $params): array
    {
        return $this->client->put("/triggers/notificators/{$notificatorId}", $params);
    }

    /**
     * Delete a notification channel. Fails while an alert still uses it, or while a channel of an
     * on-call tool has an open incident.
     *
     * @param string $notificatorId
     * @return array Empty
     */
    public function deleteNotificator(string $notificatorId): array
    {
        return $this->client->delete("/triggers/notificators/{$notificatorId}");
    }

    /**
     * List the channel types and the settings of each one.
     *
     * @return array {version, types: [{id, label, group, fields, supports_resolve, supports_events,
     *               test: {steps, may_notify_oncall}}]}. A field has name, secret, required,
     *               kind, enum, default, min_len, max_len, pattern, help and generated.
     */
    public function listNotificatorTypes(): array
    {
        return $this->client->get('/triggers/notificators/types');
    }

    /**
     * Create a new signing secret for a signed_webhook channel. The new secret is returned once; the
     * previous one keeps working for 24 hours.
     *
     * @param string $notificatorId
     * @return array The channel as in createNotificator() (id, name, type, config with secrets masked, enabled,
     *               health, warnings) plus signing_secret
     */
    public function rotateNotificatorSecret(string $notificatorId): array
    {
        return $this->client->post("/triggers/notificators/{$notificatorId}/rotate-secret");
    }
}
