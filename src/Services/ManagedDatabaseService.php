<?php

namespace Cubepath\Services;

use Cubepath\CubepathClient;
use Cubepath\GraphQL\RestShape;

/**
 * Managed Databases: MySQL, PostgreSQL, Valkey, ClickHouse and Apache Kafka run by CubePath.
 *
 * Creating, scaling, reconfiguring, rotating credentials and deleting are asynchronous: the call
 * returns at once and the instance moves through provisioning, scaling or updating before it is
 * "active" again (poll get()). Logical databases and users start as "pending".
 */
class ManagedDatabaseService
{
    private CubepathClient $client;

    public function __construct(CubepathClient $client)
    {
        $this->client = $client;
    }

    // --- Engines and plans ---

    /**
     * List the engines the platform offers with their versions, node counts, endpoints, features
     * and tunable parameters.
     *
     * @return array List of engines (engine, label, versions, default_version, topology, model
     *               "withprimary" or "leaderless", node_counts, default_port, endpoints[],
     *               connection_options, features{databases, topics, acls, user_levels, backups,
     *               point_in_time, point_in_time_precision, restore_topics, read_host, failovers,
     *               switchover, allowed_cidrs, schema_registry}, backup_retention{min, max, default}, config,
     *               object_types, alert_metrics)
     */
    public function listEngines(): array
    {
        return $this->client->get('/managed-databases/engines');
    }

    /**
     * List the plans grouped by location. cpu, memory_gb and storage_gb are per node and
     * price_per_hour is per node per hour.
     *
     * @param string|null $engine Only plans of this engine, one of the names listEngines() returns,
     *                            such as "mysql", "clickhouse" or "kafka" (optional)
     * @return array List of locations (location_name, location_description, plans[] of uuid, name,
     *               description, engine, cpu, memory_gb, storage_gb, max_replicas, price_per_hour,
     *               versions (newest first, the first is the default), limits (max_partitions,
     *               max_partitions_per_topic, producer_byte_rate, consumer_byte_rate,
     *               max_table_num_to_throw; null when the plan sets none))
     */
    public function listPlans(?string $engine = null): array
    {
        $query = $engine !== null && $engine !== '' ? ['engine' => $engine] : [];
        return $this->client->get('/managed-database-plans/', $query);
    }

    // --- Instances ---

    /**
     * List the organization's managed databases.
     *
     * @return array List of instances (uuid, project_id, name, label, engine, version, status,
     *               endpoint_host, endpoint_port, replicas, protected, allowed_cidrs (typed),
     *               allowed_cidr_lists (list UUIDs), allowed_cidrs_effective (what the firewall
     *               applies; null means any address))
     */
    public function list(): array
    {
        return $this->client->get('/managed-databases/');
    }

    /**
     * Get a managed database.
     *
     * @param string $uuid
     * @return array The list fields plus topology, plan, location, backup_enabled,
     *               backup_schedule_cron, backup_hour_utc, backup_retention_days, engine_version
     *               (lowest exact version among the active servers), read_host (null in ClickHouse
     *               and Kafka), billing_type, updated_at, restore_report (null unless the instance
     *               is a finished Kafka restore; then {summary, topics[{name, records,
     *               retention_ms_original, retention_ms_final, retention_extended, gaps[{partition,
     *               from_offset, to_offset}]}], warnings[]}: the gaps of the backup and the final
     *               retention of each restored topic)
     */
    public function get(string $uuid): array
    {
        return $this->client->get("/managed-databases/{$uuid}");
    }

    /**
     * Create a managed database. The plan decides the location. The instance starts as
     * "provisioning" and is billed once it becomes "active".
     *
     * @param array $params {
     *     @type int    $project_id Project ID (required)
     *     @type string $name       Lowercase letters, numbers and hyphens, 2-60 chars (required)
     *     @type string $engine     One of the names listEngines() returns: "mysql", "postgresql",
     *                              "valkey", "clickhouse" or "kafka" (required)
     *     @type string $version    One of the versions of the plan (required)
     *     @type string $plan_uuid  Plan UUID from listPlans() (required)
     *     @type int    $replicas   Number of servers (optional, default 1; 3 for high availability,
     *                              see node_counts of the engine)
     *     @type string $topology   Cluster topology (optional, engine default)
     *     @type array  $backup     {hour_utc 0-23 (chosen for you when omitted), retention_days
     *                              1-30, or 1-25 for ClickHouse and Kafka} (optional; backups are always on)
     *     @type array  $allowed_cidrs Networks that can connect: IPv4 or IPv6 CIDRs, at most 256;
     *                              private, loopback, link-local and carrier-grade NAT ranges are
     *                              refused (optional; omit it, and the lists, to leave the database open)
     *     @type array|null $allowed_cidr_lists UUIDs of your own Managed Lists of kind ip, at most 10;
     *                              their items are allowed as well, and typed networks plus items are
     *                              at most 256 (optional)
     * }
     * @return array Contains detail, uuid, name, engine, version, status
     */
    public function create(array $params): array
    {
        return $this->client->post('/managed-databases/', $params);
    }

    /**
     * Update the name, label, backup policy or allowed networks of a managed database.
     *
     * @param string $uuid
     * @param array  $params {
     *     @type string $name   New name (optional)
     *     @type string $label  New label (optional)
     *     @type array  $backup {hour_utc, retention_days} (optional; backups cannot be turned off)
     *     @type array|null $allowed_cidrs Replaces the typed networks that can connect; it must not
     *                          be empty unless lists are given. Pass null explicitly to clear the typed
     *                          part (optional; left out keeps it)
     *     @type array|null $allowed_cidr_lists Replaces the Managed Lists (UUIDs, at most 10). null or
     *                          [] clears them (optional; left out keeps them). The database opens to
     *                          any address again only when no typed network and no list is left
     * }
     * @return array Contains detail
     */
    public function update(string $uuid, array $params): array
    {
        return $this->client->patch("/managed-databases/{$uuid}", $params);
    }

    /**
     * Delete a managed database and all its data. Not allowed while it is protected or still
     * provisioning (409).
     *
     * @param string $uuid
     * @return array Contains detail
     */
    public function delete(string $uuid): array
    {
        return $this->client->delete("/managed-databases/{$uuid}");
    }

    /**
     * Enable or disable delete protection.
     *
     * @param string $uuid
     * @param bool   $enabled
     * @return array Contains detail
     */
    public function protection(string $uuid, bool $enabled): array
    {
        return $this->client->post("/managed-databases/{$uuid}/protection", [
            'enabled' => $enabled,
        ]);
    }

    /**
     * Start a full backup now, in addition to the daily one. The database stays available while
     * it runs.
     *
     * @param string $uuid
     * @return array Contains detail, uuid
     */
    public function backup(string $uuid): array
    {
        return $this->client->post("/managed-databases/{$uuid}/backups");
    }

    /**
     * Create a new database from the backups of an existing one; the original is never touched.
     * Provisioning continues in the background: poll get() until the new database is "active".
     *
     * @param string $uuid
     * @param array  $params {
     *     @type string $name            Name of the new database (required)
     *     @type string $restore_to_time ISO 8601, UTC without offset. PostgreSQL and MySQL restore to
     *                                   the exact second, Valkey to the last backup at or before it,
     *                                   Kafka to the copy cycle closest to it (about 5 minutes);
     *                                   ClickHouse does not restore to a moment and always uses the
     *                                   latest backup. Omit it for the most recent data (optional)
     *     @type string[] $restore_topics Kafka only: the topics to bring, at most 100 and no repeats;
     *                                   omit it to bring every topic (optional)
     *     @type int    $project_id      Defaults to the original's (optional)
     *     @type string $plan_uuid       Defaults to the original's; it needs the same engine and
     *                                   location, with at least the original's disk (optional)
     * }
     * @return array Contains detail, uuid, name, engine, version, status
     */
    public function restore(string $uuid, array $params): array
    {
        return $this->client->post("/managed-databases/{$uuid}/restore", $params);
    }

    /**
     * Scale a managed database: change the number of nodes or move to another plan of the same
     * engine and location. Pass exactly one of replicas and plan_uuid.
     *
     * @param string $uuid
     * @param array  $params {
     *     @type int    $replicas  New number of nodes (optional)
     *     @type string $plan_uuid New plan UUID (optional)
     *     @type bool   $confirm_data_redundancy_loss Must be true to go from 3 servers to 1 in
     *                             Kafka, because every topic then keeps a single copy of its data
     *                             (optional)
     * }
     * @return array Contains detail, uuid and replicas or plan
     */
    public function scale(string $uuid, array $params): array
    {
        return $this->client->post("/managed-databases/{$uuid}/scale", $params);
    }

    // --- Credentials ---

    /**
     * Get the connection details of the admin user. Available once the instance is active.
     *
     * @param string $uuid
     * @return array Contains host, read_host, port, username, password, uri (the main endpoint; the
     *               Kafka uri is the bootstrap host:port), endpoints (every address: name, role
     *               "primary", "read", "bootstrap", "broker" or "schema_registry" (Kafka: the Schema
     *               Registry, same user and password as Kafka), protocol, host, port, tls),
     *               connection_options (client settings that are not a host or a port; Kafka:
     *               security_protocol and sasl_mechanism) and schema_registry_url (https URL of the
     *               Schema Registry built from its endpoint, null for engines without one)
     */
    public function getCredentials(string $uuid): array
    {
        $credentials = $this->client->get("/managed-databases/{$uuid}/credentials");
        $credentials['schema_registry_url'] = null;
        foreach ($credentials['endpoints'] ?? [] as $endpoint) {
            if (($endpoint['role'] ?? null) === 'schema_registry') {
                $credentials['schema_registry_url'] = "https://{$endpoint['host']}:{$endpoint['port']}";
                break;
            }
        }

        return $credentials;
    }

    /**
     * Generate a new admin password. The new password is not returned: read it with
     * getCredentials() once the instance is active again.
     *
     * @param string $uuid
     * @return array Contains detail, uuid
     */
    public function rotateCredentials(string $uuid): array
    {
        return $this->client->post("/managed-databases/{$uuid}/credentials/rotate");
    }

    // --- Configuration ---

    /**
     * Get the tunable parameters of the engine with their type, range and default.
     *
     * @param string $uuid
     * @return array Contains engine, params (name => {type, default, requires_restart, description,
     *               value, value_source, min, max, allowed}), note
     */
    public function getConfig(string $uuid): array
    {
        return $this->client->get("/managed-databases/{$uuid}/config");
    }

    /**
     * Change engine parameters. Some parameters need a rolling restart, listed in
     * requires_restart.
     *
     * @param string $uuid
     * @param array  $params Parameter name => new value, e.g. ['max_connections' => 500]
     * @return array Contains detail, uuid, requires_restart
     */
    public function updateConfig(string $uuid, array $params): array
    {
        return $this->client->patch("/managed-databases/{$uuid}/config", [
            'params' => $params,
        ]);
    }

    // --- Metrics ---

    /**
     * Get time series of the instance (read over GraphQL, ManagedDatabase.metrics).
     *
     * @param string   $uuid
     * @param string[] $metrics   Series names of the engine (connections, cpu, memory, replication_lag_seconds...;
     *                            optional, default the list of the engine; an unknown name is a 400)
     * @param string   $timeRange 1h (default), 3h, 6h, 12h, 24h, 3d, 7d or 30d
     * @return array Contains start, end, step, metrics (name => list of [timestamp, value])
     */
    public function getMetrics(string $uuid, array $metrics = [], string $timeRange = '1h'): array
    {
        return RestShape::managedDatabaseMetrics($this->client, $uuid, $metrics, $timeRange);
    }

    // --- Logical databases ---

    /**
     * List the logical databases of an instance.
     *
     * @param string $uuid
     * @return array List of databases (uuid, name, status, created_at)
     */
    public function listDatabases(string $uuid): array
    {
        return $this->client->get("/managed-databases/{$uuid}/databases");
    }

    /**
     * Create a logical database. Not available on Valkey or Kafka.
     *
     * @param string $uuid
     * @param string $name Lowercase letters, digits and underscores, starting with a letter
     * @return array Contains detail, uuid, name, status ("pending")
     */
    public function createDatabase(string $uuid, string $name): array
    {
        return $this->client->post("/managed-databases/{$uuid}/databases", [
            'name' => $name,
        ]);
    }

    /**
     * Delete a logical database and its data.
     *
     * @param string $uuid
     * @param string $databaseUUID
     * @return array Contains detail
     */
    public function deleteDatabase(string $uuid, string $databaseUUID): array
    {
        return $this->client->delete("/managed-databases/{$uuid}/databases/{$databaseUUID}");
    }

    // --- Users ---

    /**
     * List the database users of an instance. Passwords are never returned.
     *
     * @param string $uuid
     * @return array List of users (uuid, username, status, access_level, database_scope (ClickHouse
     *               only; null: every database), password_managed, created_at)
     */
    public function listUsers(string $uuid): array
    {
        return $this->client->get("/managed-databases/{$uuid}/users");
    }

    /**
     * Create a database user. The password is only returned by this call.
     *
     * @param string      $uuid
     * @param string      $username Lowercase letters, digits and underscores, starting with a letter
     * @param string|null $password 12-64 chars (optional, generated when omitted)
     * @param string|null $accessLevel "read", "write" (default) or "admin". ClickHouse only: the
     *                    other engines refuse it
     * @param string[]|null $databaseScope Logical databases the user can reach; null for every
     *                    database. ClickHouse only: MySQL, PostgreSQL, Valkey and Kafka refuse it
     * @return array Contains detail, uuid, username, password, status ("pending")
     */
    public function createUser(
        string $uuid,
        string $username,
        ?string $password = null,
        ?string $accessLevel = null,
        ?array $databaseScope = null
    ): array {
        $body = ['username' => $username];
        if ($password !== null) {
            $body['password'] = $password;
        }
        if ($accessLevel !== null) {
            $body['access_level'] = $accessLevel;
        }
        if ($databaseScope !== null) {
            $body['database_scope'] = $databaseScope;
        }
        return $this->client->post("/managed-databases/{$uuid}/users", $body);
    }

    /**
     * Change the access level and the logical databases of a user (ClickHouse). The change is
     * applied in the background. Set at least one key.
     *
     * @param string $uuid
     * @param string $userUUID
     * @param array  $params {
     *     @type string     $access_level   "read", "write" or "admin" (optional)
     *     @type array|null $database_scope ClickHouse only: replaces the logical databases the user can reach; pass
     *                                      null explicitly to give the user every database again
     *                                      (optional)
     * }
     * @return array Contains detail, uuid, username, status, notice (Kafka: a new user has access to
     *               nothing until it gets ACL rules)
     */
    public function updateUser(string $uuid, string $userUUID, array $params): array
    {
        return $this->client->patch("/managed-databases/{$uuid}/users/{$userUUID}", $params);
    }

    /**
     * Delete a database user.
     *
     * @param string $uuid
     * @param string $userUUID
     * @return array Contains detail
     */
    public function deleteUser(string $uuid, string $userUUID): array
    {
        return $this->client->delete("/managed-databases/{$uuid}/users/{$userUUID}");
    }

    // --- Apache Kafka topics ---

    /**
     * List the topics of a Kafka instance, including those created with your own Kafka client.
     *
     * @param string $uuid
     * @return array List of topics (uuid, name, partitions, replication_factor, retention_ms,
     *               retention_bytes, cleanup_policy, max_message_bytes, source "managed" or
     *               "external", status "pending", "active", "error" or "deleting", created_at,
     *               updated_at)
     */
    public function listTopics(string $uuid): array
    {
        return $this->client->get("/managed-databases/{$uuid}/topics");
    }

    /**
     * Create a topic, applied in the background: follow its status with listTopics().
     *
     * @param string $uuid
     * @param array  $params {
     *     @type string $name              1 to 249 letters, digits, ".", "_" or "-" (required)
     *     @type int    $partitions        From 1 to the cap of the plan (required)
     *     @type int    $retention_ms      From 3600000 (1 hour) to 31536000000 (365 days) (optional)
     *     @type int    $retention_bytes   Per partition and replica, at least 1048576 (optional)
     *     @type string $cleanup_policy    "delete" (default), "compact" or "compact,delete" (optional)
     *     @type int    $max_message_bytes From 1024 to 16777216 (optional)
     * }
     * @return array Contains detail, uuid, name, status
     */
    public function createTopic(string $uuid, array $params): array
    {
        return $this->client->post("/managed-databases/{$uuid}/topics", $params);
    }

    /**
     * Change a topic, applied in the background. Set at least one key. Partitions can only grow.
     * Passing null explicitly for retention_ms, retention_bytes or max_message_bytes puts the
     * default of the cluster back.
     *
     * @param string $uuid
     * @param string $topicUUID
     * @param array  $params partitions, retention_ms, retention_bytes, cleanup_policy, max_message_bytes
     * @return array Contains detail, uuid, name, status
     */
    public function updateTopic(string $uuid, string $topicUUID, array $params): array
    {
        return $this->client->patch("/managed-databases/{$uuid}/topics/{$topicUUID}", $params);
    }

    /**
     * Delete a topic and its data, in the background.
     *
     * @param string $uuid
     * @param string $topicUUID
     * @return array Contains detail, uuid, name, status
     */
    public function deleteTopic(string $uuid, string $topicUUID): array
    {
        return $this->client->delete("/managed-databases/{$uuid}/topics/{$topicUUID}");
    }

    // --- Apache Kafka ACL rules ---

    /**
     * List the ACL rules: what each user can do on which topics and consumer groups. A new user
     * has access to nothing until it gets a rule.
     *
     * @param string $uuid
     * @return array List of rules (uuid, user_uuid, role, topic_pattern_type, topic_pattern,
     *               group_pattern_type, group_pattern (null: the same as the topic's), status,
     *               created_at, updated_at)
     */
    public function listACLs(string $uuid): array
    {
        return $this->client->get("/managed-databases/{$uuid}/acls");
    }

    /**
     * Create an access rule, applied in the background.
     *
     * The "admin" role is producer_consumer plus reading the configuration of the matching topics and
     * deleting their consumer groups; it does not create, change or delete topics (use createTopic,
     * updateTopic and deleteTopic). With a "prefixed" pattern every role but consumer can also create
     * topics under the prefix with its own Kafka client.
     *
     * @param string $uuid
     * @param array  $params {
     *     @type string $user_uuid          (required)
     *     @type string $role               "producer", "consumer", "producer_consumer" or "admin" (required)
     *     @type string $topic_pattern_type "literal" or "prefixed" (required)
     *     @type string $topic_pattern      A topic name (literal) or its start (prefixed), 1 to 249
     *                                      letters, digits, ".", "_" and "-"; a single "*" with
     *                                      "literal" means every topic (required)
     *     @type string $group_pattern_type "literal" or "prefixed"; only for consumer,
     *                                      producer_consumer and admin (optional)
     *     @type string $group_pattern      Consumer group name or start (optional; omit both group
     *                                      keys to use the topic pattern)
     * }
     * @return array Contains detail, uuid, status
     */
    public function createACL(string $uuid, array $params): array
    {
        return $this->client->post("/managed-databases/{$uuid}/acls", $params);
    }

    /**
     * Delete an ACL rule.
     *
     * @param string $uuid
     * @param string $aclUUID
     * @return array Contains detail
     */
    public function deleteACL(string $uuid, string $aclUUID): array
    {
        return $this->client->delete("/managed-databases/{$uuid}/acls/{$aclUUID}");
    }
}
