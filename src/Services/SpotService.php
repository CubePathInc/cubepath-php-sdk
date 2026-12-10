<?php

namespace Cubepath\Services;

use Cubepath\CubepathClient;

/**
 * Spot instances: interruption history, platform capacity and the webhook rules that send
 * spot events (vps.spot.interruption_notice, vps.spot.interrupted, vps.spot.interruption_risk,
 * vps.spot.interruption_cancelled) to an event destination.
 *
 * Destinations are the ones of Object Storage (ObjectStorageService::createEventDestination()).
 * Verify every delivery with Webhooks::verifyStorageEventSignature(): the signature is the same.
 */
class SpotService
{
    public const EVENT_INTERRUPTION_NOTICE = 'vps.spot.interruption_notice';
    public const EVENT_INTERRUPTED = 'vps.spot.interrupted';
    public const EVENT_INTERRUPTION_RISK = 'vps.spot.interruption_risk';
    public const EVENT_INTERRUPTION_CANCELLED = 'vps.spot.interruption_cancelled';

    private CubepathClient $client;

    public function __construct(CubepathClient $client)
    {
        $this->client = $client;
    }

    /**
     * Spot interruptions of the organization, newest notice first.
     *
     * @param array $opts {
     *     @type string $state      "notified", "completed", "completed_by_customer" or "cancelled" (optional)
     *     @type int    $project_id Only this project (optional)
     *     @type int    $vps_id     Only this VPS (optional)
     *     @type string $since      ISO 8601: notice_at >= (optional)
     *     @type int    $limit      1 to 200, default 50 (optional)
     *     @type string $before     ISO 8601: pass next_before of the previous page (optional)
     * }
     * @return array Contains interruptions (id, vps_id, vps_name, plan_name, location, project_id,
     *               kubernetes, action, state, notice_at, action_at, hard_stop_at, completed_at)
     *               and next_before (null on the last page)
     */
    public function listInterruptions(array $opts = []): array
    {
        return $this->client->get('/spot/interruptions', $opts);
    }

    /**
     * Interruption rate of the spot plans over the last 30 days. Platform information, the same
     * for every organization.
     *
     * @param array $opts {
     *     @type string $location  Location name (optional)
     *     @type string $plan_name Plan name (optional)
     * }
     * @return array Contains generated_at, window_days and plans (plan_name, location, available,
     *               interruptions_30d, instance_months_30d, interruption_rate_30d, interruption_band)
     */
    public function capacity(array $opts = []): array
    {
        return $this->client->get('/spot/capacity', $opts);
    }

    /**
     * @return array List of rules (uuid, name, destination_uuid, destination_name, events,
     *               project_id, enabled, created_at, updated_at)
     */
    public function listEventRules(): array
    {
        return $this->client->get('/spot/event-rules');
    }

    /**
     * @param array $params {
     *     @type string   $name             Rule name, 1 to 64 characters (required)
     *     @type string   $destination_uuid Active event destination (required)
     *     @type string[] $events           One or more of the EVENT_* constants (required)
     *     @type int|null $project_id       Only the spot instances of this project (optional)
     *     @type bool     $enabled          Default true (optional)
     * }
     * @return array The rule
     */
    public function createEventRule(array $params): array
    {
        return $this->client->post('/spot/event-rules', $params);
    }

    /**
     * Change name, events or enabled. The destination and the project cannot change: delete the
     * rule and create another.
     *
     * @return array The rule
     */
    public function updateEventRule(string $uuid, array $params): array
    {
        return $this->client->put('/spot/event-rules/' . rawurlencode($uuid), $params);
    }

    public function deleteEventRule(string $uuid): array
    {
        return $this->client->delete('/spot/event-rules/' . rawurlencode($uuid));
    }
}
