<?php

namespace Cubepath;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use Cubepath\Services\VPSService;
use Cubepath\Services\DNSService;
use Cubepath\Services\SSHKeyService;
use Cubepath\Services\FirewallService;
use Cubepath\Services\FloatingIPService;
use Cubepath\Services\NetworkService;
use Cubepath\Services\ProjectService;
use Cubepath\Services\PricingService;
use Cubepath\Services\BaremetalService;
use Cubepath\Services\LoadBalancerService;
use Cubepath\Services\CDNService;
use Cubepath\Services\KubernetesService;
use Cubepath\Services\DDoSService;
use Cubepath\Services\AIGatewayService;
use Cubepath\Services\NatGatewayService;
use Cubepath\Services\ObjectStorageService;
use Cubepath\Services\ManagedDatabaseService;
use Cubepath\Services\DDoSMitigationService;
use Cubepath\Services\CloudAlertService;
use Cubepath\Services\TranscoderService;
use Cubepath\Services\SpotService;
use Cubepath\Services\AccountService;

class CubepathClient
{
    const VERSION = '0.22.0';
    const DEFAULT_BASE_URL = 'https://api.cubepath.com';
    const DEFAULT_AI_GATEWAY_BASE_URL = 'https://ai-gateway.cubepath.com';
    const DEFAULT_TIMEOUT = 30;
    const DEFAULT_MAX_RETRIES = 3;
    const DEFAULT_RETRY_WAIT_MIN = 1.0;
    const DEFAULT_RETRY_WAIT_MAX = 30.0;
    const DEFAULT_RATE_LIMIT_PER_SEC = 10;

    /** Set by the API on every answer to a token limited to projects (any status). */
    const LIMITED_HEADER = 'X-CubePath-Limited';

    /** HTTP status each GraphQL extensions.code is reported as. */
    const STATUS_BY_GRAPHQL_CODE = [
        'UNAUTHENTICATED' => 401,
        'FORBIDDEN' => 403,
        'NOT_FOUND' => 404,
        'RATE_LIMITED' => 429,
        'BAD_USER_INPUT' => 400,
        'QUERY_TOO_COMPLEX' => 400,
        'METRICS_UNAVAILABLE' => 503,
        'INTERNAL_ERROR' => 500,
    ];

    /** Status of a GraphQL error that has no code, or one this client does not know (a rejected query, for example). */
    const GRAPHQL_DEFAULT_STATUS = 400;

    /** A RATE_LIMITED answer that asks to wait longer than this (milliseconds) is not retried. */
    const MAX_RATE_LIMIT_WAIT_MS = 30000;

    private HttpClient $httpClient;
    private string $apiToken;
    private string $baseUrl;
    private string $aiGatewayBaseUrl;
    private string $userAgent;
    private int $maxRetries;
    private float $retryWaitMin;
    private float $retryWaitMax;
    private int $rateLimitPerSec;
    private float $lastRequestTime = 0;
    private float $rateLimitInterval;
    private bool $limited = false;

    private ?AccountService $account = null;
    private ?VPSService $vps = null;
    private ?DNSService $dns = null;
    private ?SSHKeyService $sshKeys = null;
    private ?FirewallService $firewall = null;
    private ?FloatingIPService $floatingIPs = null;
    private ?NetworkService $networks = null;
    private ?ProjectService $projects = null;
    private ?PricingService $pricing = null;
    private ?BaremetalService $baremetal = null;
    private ?LoadBalancerService $loadBalancer = null;
    private ?CDNService $cdn = null;
    private ?KubernetesService $kubernetes = null;
    private ?DDoSService $ddos = null;
    private ?AIGatewayService $aiGateway = null;
    private ?NatGatewayService $natGateway = null;
    private ?ObjectStorageService $objectStorage = null;
    private ?ManagedDatabaseService $managedDatabases = null;
    private ?DDoSMitigationService $ddosMitigation = null;
    private ?CloudAlertService $cloudAlerts = null;
    private ?TranscoderService $transcoder = null;
    private ?SpotService $spot = null;

    public function __construct(string $apiToken, array $options = [])
    {
        if (empty($apiToken)) {
            throw new \InvalidArgumentException('API token is required');
        }

        $this->apiToken = $apiToken;
        $this->baseUrl = rtrim($options['base_url'] ?? self::DEFAULT_BASE_URL, '/');
        $this->aiGatewayBaseUrl = rtrim($options['ai_gateway_base_url'] ?? self::DEFAULT_AI_GATEWAY_BASE_URL, '/');
        $this->userAgent = $options['user_agent'] ?? 'cubepath-sdk-php/' . self::VERSION;
        $this->maxRetries = $options['max_retries'] ?? self::DEFAULT_MAX_RETRIES;
        $this->retryWaitMin = $options['retry_wait_min'] ?? self::DEFAULT_RETRY_WAIT_MIN;
        $this->retryWaitMax = $options['retry_wait_max'] ?? self::DEFAULT_RETRY_WAIT_MAX;
        $this->rateLimitPerSec = $options['rate_limit_per_sec'] ?? self::DEFAULT_RATE_LIMIT_PER_SEC;
        $this->rateLimitInterval = 1.0 / $this->rateLimitPerSec;

        $this->httpClient = $options['http_client'] ?? new HttpClient([
            'timeout' => $options['timeout'] ?? self::DEFAULT_TIMEOUT,
            'http_errors' => false,
        ]);
    }

    public function getApiToken(): string
    {
        return $this->apiToken;
    }

    public function getBaseUrl(): string
    {
        return $this->baseUrl;
    }

    public function getAIGatewayBaseUrl(): string
    {
        return $this->aiGatewayBaseUrl;
    }

    /**
     * True once an answer carried `X-CubePath-Limited`: the token is limited to projects. The API sends the header
     * on every answer to such a token (2xx, 4xx and 5xx). It is false before the first answer, and once true it stays
     * true for the life of the client. With a limited token a 404 also means "outside the projects of the token", and
     * a call that creates a resource needs an explicit project id (without one the API answers 400
     * `project.id_required`).
     */
    public function isLimited(): bool
    {
        return $this->limited;
    }

    /**
     * The 404 of a lookup the SDK does by listing `/projects/` (the API has no route for it).
     *
     * @param string $what What was looked up, for example "VPS 12"
     */
    public function notFound(string $what): APIError
    {
        $detail = "{$what} not found";
        if ($this->limited) {
            $detail .= ' (or it is outside the projects this API token is limited to)';
        }
        return new APIError(404, $detail);
    }

    private function noteLimited(\Psr\Http\Message\ResponseInterface $response): void
    {
        if ($response->getHeaderLine(self::LIMITED_HEADER) !== '') {
            $this->limited = true;
        }
    }

    // --- HTTP Methods ---

    public function get(string $path, array $query = []): array
    {
        $options = [];
        if (!empty($query)) {
            $options['query'] = $query;
        }
        return $this->request('GET', $this->baseUrl . $path, $options);
    }

    /**
     * @param array<string,string> $headers Extra request headers (optional)
     */
    public function post(string $path, ?array $body = null, array $headers = []): array
    {
        $options = [];
        if (!empty($headers)) {
            $options['headers'] = $headers;
        }
        if ($body !== null) {
            $options['json'] = $body;
        }
        return $this->request('POST', $this->baseUrl . $path, $options);
    }

    /**
     * POST sent exactly once: never retried automatically, whatever max_retries is.
     */
    public function postOnce(string $path, ?array $body = null): array
    {
        $options = ['no_retry' => true];
        if ($body !== null) {
            $options['json'] = $body;
        }
        return $this->request('POST', $this->baseUrl . $path, $options);
    }

    public function put(string $path, ?array $body = null): array
    {
        $options = [];
        if ($body !== null) {
            $options['json'] = $body;
        }
        return $this->request('PUT', $this->baseUrl . $path, $options);
    }

    public function patch(string $path, ?array $body = null): array
    {
        $options = [];
        if ($body !== null) {
            $options['json'] = $body;
        }
        return $this->request('PATCH', $this->baseUrl . $path, $options);
    }

    public function delete(string $path): array
    {
        return $this->request('DELETE', $this->baseUrl . $path);
    }

    /**
     * Run a query against POST /graphql and return its "data". It goes through the same HTTP
     * client, token, headers and retries as every other call. A GraphQL error is thrown as an
     * APIError whose status comes from extensions.code: UNAUTHENTICATED 401, FORBIDDEN 403,
     * NOT_FOUND 404, RATE_LIMITED 429, BAD_USER_INPUT and QUERY_TOO_COMPLEX 400,
     * METRICS_UNAVAILABLE 503, INTERNAL_ERROR 500 and anything else, or no code, 400. With several
     * errors the first one that has a known code decides. The server answers RATE_LIMITED with HTTP
     * 200: it is retried after extensions.retryAfterMs, up to max_retries, unless the wait is over
     * 30 s; the APIError that is finally thrown carries the wait in getRetryAfter() (seconds). A
     * request is never sent to a REST route instead. $ignore(error, data) lets a caller drop the
     * errors of fields it did not need; when every error is dropped the partial data is returned.
     *
     * @param string        $query
     * @param array         $variables
     * @param callable|null $ignore function (array $error, array $data): bool
     * @return array
     * @throws APIError
     */
    public function graphql(string $query, array $variables = [], ?callable $ignore = null): array
    {
        $body = ['query' => $query];
        if (!empty($variables)) {
            $body['variables'] = $variables;
        }
        for ($attempt = 0; ; $attempt++) {
            $response = $this->post('/graphql', $body);
            $errors = $response['errors'] ?? [];
            if ($ignore !== null && !empty($errors)) {
                $data = is_array($response['data'] ?? null) ? $response['data'] : [];
                $errors = array_values(array_filter($errors, function ($error) use ($ignore, $data) {
                    return !$ignore($error, $data);
                }));
            }
            if (empty($errors)) {
                return $response['data'] ?? [];
            }

            $first = $errors[0];
            foreach ($errors as $error) {
                if (isset(self::STATUS_BY_GRAPHQL_CODE[$error['extensions']['code'] ?? ''])) {
                    $first = $error;
                    break;
                }
            }
            $status = self::STATUS_BY_GRAPHQL_CODE[$first['extensions']['code'] ?? ''] ?? self::GRAPHQL_DEFAULT_STATUS;
            $waitMs = $status === 429 && isset($first['extensions']['retryAfterMs']) && is_numeric($first['extensions']['retryAfterMs'])
                ? max(0, (int) $first['extensions']['retryAfterMs'])
                : null;
            if ($status === 429 && $attempt < $this->maxRetries && ($waitMs === null || $waitMs <= self::MAX_RATE_LIMIT_WAIT_MS)) {
                usleep((int) (($waitMs !== null ? $waitMs / 1000 : $this->calculateBackoff($attempt + 1)) * 1_000_000));
                continue;
            }

            $messages = [];
            foreach ($errors as $error) {
                $messages[] = $error['message'] ?? 'GraphQL error';
            }
            $retryAfter = $waitMs !== null ? max(1, (int) ceil($waitMs / 1000)) : null;
            throw new APIError($status, implode('; ', $messages), '', $retryAfter);
        }
    }

    public function getRaw(string $path): string
    {
        return $this->requestRaw('GET', $this->baseUrl . $path);
    }

    /**
     * Perform a request against a custom base URL (used by AIGateway).
     */
    public function requestWithUrl(string $method, string $url, ?array $body = null): array
    {
        $options = [];
        if ($body !== null) {
            $options['json'] = $body;
        }
        return $this->request($method, $url, $options);
    }

    public function requestRawWithUrl(string $method, string $url, ?array $body = null): string
    {
        $options = [];
        if ($body !== null) {
            $options['json'] = $body;
        }
        return $this->requestRaw($method, $url, $options);
    }

    /**
     * Refuses request paths that could reach another endpoint: no leading "/", "." or ".."
     * segments (also percent-encoded), or "#", backslash, whitespace and control characters
     * (controls, '#' and backslash also percent-encoded). A query string after the first "?" is not checked.
     *
     * @throws \InvalidArgumentException
     */
    private function guardUrl(string $url): void
    {
        $path = null;
        foreach ([$this->baseUrl, $this->aiGatewayBaseUrl] as $base) {
            if (strncmp($url, $base, strlen($base)) === 0) {
                $path = substr($url, strlen($base));
                break;
            }
        }
        if ($path === null) {
            throw new \InvalidArgumentException("Invalid request URL '{$url}': it does not start with a configured base URL");
        }

        $pathPart = explode('?', $path, 2)[0];
        if ($pathPart === '' || $pathPart[0] !== '/') {
            throw new \InvalidArgumentException("Invalid request path '{$path}': must start with '/'");
        }
        foreach (explode('/', $pathPart) as $segment) {
            $decoded = rawurldecode($segment);
            if ($decoded === '.' || $decoded === '..') {
                throw new \InvalidArgumentException("Invalid request path '{$path}': '.' and '..' segments are not allowed");
            }
        }
        // Whitespace is refused only as typed; an encoded space (%20) is a legitimate id character.
        if (
            preg_match('/[#\\\\\s\x00-\x1f\x7f]/', $pathPart) === 1
            || preg_match('/[#\\\\\x00-\x1f\x7f]/', rawurldecode($pathPart)) === 1
        ) {
            throw new \InvalidArgumentException("Invalid request path '{$path}': contains a forbidden character");
        }
    }

    private function request(string $method, string $url, array $options = []): array
    {
        $this->guardUrl($url);
        $maxRetries = !empty($options['no_retry']) ? 0 : $this->maxRetries;
        unset($options['no_retry']);
        $options = $this->addHeaders($options);
        $lastException = null;

        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            if ($attempt > 0) {
                $wait = $this->calculateBackoff($attempt);
                usleep((int)($wait * 1_000_000));
            }

            $this->rateLimit();

            try {
                $response = $this->httpClient->request($method, $url, $options);
                $this->noteLimited($response);
                $statusCode = $response->getStatusCode();
                $body = (string) $response->getBody();

                if ($statusCode >= 200 && $statusCode < 300) {
                    if (empty($body)) {
                        return [];
                    }
                    $decoded = json_decode($body, true);
                    return $decoded ?? [];
                }

                $error = APIError::fromResponse($statusCode, $body);

                if ($this->shouldRetry($statusCode) && $attempt < $maxRetries) {
                    $lastException = $error;
                    continue;
                }

                throw $error;
            } catch (ConnectException $e) {
                $lastException = new APIError(0, $e->getMessage(), 'Connection error: ' . $e->getMessage());
                if ($attempt < $maxRetries) {
                    continue;
                }
                throw $lastException;
            } catch (APIError $e) {
                throw $e;
            }
        }

        throw $lastException ?? new APIError(0, 'Max retries exceeded');
    }

    private function requestRaw(string $method, string $url, array $options = []): string
    {
        $this->guardUrl($url);
        $options = $this->addHeaders($options);
        $lastException = null;

        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            if ($attempt > 0) {
                $wait = $this->calculateBackoff($attempt);
                usleep((int)($wait * 1_000_000));
            }

            $this->rateLimit();

            try {
                $response = $this->httpClient->request($method, $url, $options);
                $this->noteLimited($response);
                $statusCode = $response->getStatusCode();
                $body = (string) $response->getBody();

                if ($statusCode >= 200 && $statusCode < 300) {
                    return $body;
                }

                $error = APIError::fromResponse($statusCode, $body);

                if ($this->shouldRetry($statusCode) && $attempt < $this->maxRetries) {
                    $lastException = $error;
                    continue;
                }

                throw $error;
            } catch (ConnectException $e) {
                $lastException = new APIError(0, $e->getMessage(), 'Connection error: ' . $e->getMessage());
                if ($attempt < $this->maxRetries) {
                    continue;
                }
                throw $lastException;
            } catch (APIError $e) {
                throw $e;
            }
        }

        throw $lastException ?? new APIError(0, 'Max retries exceeded');
    }

    private function addHeaders(array $options): array
    {
        $options['headers'] = array_merge($options['headers'] ?? [], [
            'Authorization' => "Bearer {$this->apiToken}",
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
            'X-CubePath-Client' => 'cubepath-php-sdk/' . self::VERSION,
        ]);
        $options['http_errors'] = false;
        return $options;
    }

    private function rateLimit(): void
    {
        $now = microtime(true);
        $elapsed = $now - $this->lastRequestTime;
        if ($elapsed < $this->rateLimitInterval) {
            usleep((int)(($this->rateLimitInterval - $elapsed) * 1_000_000));
        }
        $this->lastRequestTime = microtime(true);
    }

    private function shouldRetry(int $statusCode): bool
    {
        return $statusCode === 429 || $statusCode >= 500;
    }

    private function calculateBackoff(int $attempt): float
    {
        $backoff = $this->retryWaitMin * pow(2, $attempt - 1);
        $backoff = min($backoff, $this->retryWaitMax);
        $jitter = $backoff * 0.5 * (mt_rand() / mt_getrandmax());
        return $backoff + $jitter;
    }

    // --- Services ---

    public function account(): AccountService
    {
        if ($this->account === null) {
            $this->account = new AccountService($this);
        }
        return $this->account;
    }

    public function vps(): VPSService
    {
        if ($this->vps === null) {
            $this->vps = new VPSService($this);
        }
        return $this->vps;
    }

    public function dns(): DNSService
    {
        if ($this->dns === null) {
            $this->dns = new DNSService($this);
        }
        return $this->dns;
    }

    public function sshKeys(): SSHKeyService
    {
        if ($this->sshKeys === null) {
            $this->sshKeys = new SSHKeyService($this);
        }
        return $this->sshKeys;
    }

    public function firewall(): FirewallService
    {
        if ($this->firewall === null) {
            $this->firewall = new FirewallService($this);
        }
        return $this->firewall;
    }

    public function floatingIPs(): FloatingIPService
    {
        if ($this->floatingIPs === null) {
            $this->floatingIPs = new FloatingIPService($this);
        }
        return $this->floatingIPs;
    }

    public function networks(): NetworkService
    {
        if ($this->networks === null) {
            $this->networks = new NetworkService($this);
        }
        return $this->networks;
    }

    public function projects(): ProjectService
    {
        if ($this->projects === null) {
            $this->projects = new ProjectService($this);
        }
        return $this->projects;
    }

    public function pricing(): PricingService
    {
        if ($this->pricing === null) {
            $this->pricing = new PricingService($this);
        }
        return $this->pricing;
    }

    public function baremetal(): BaremetalService
    {
        if ($this->baremetal === null) {
            $this->baremetal = new BaremetalService($this);
        }
        return $this->baremetal;
    }

    public function loadBalancer(): LoadBalancerService
    {
        if ($this->loadBalancer === null) {
            $this->loadBalancer = new LoadBalancerService($this);
        }
        return $this->loadBalancer;
    }

    public function cdn(): CDNService
    {
        if ($this->cdn === null) {
            $this->cdn = new CDNService($this);
        }
        return $this->cdn;
    }

    public function kubernetes(): KubernetesService
    {
        if ($this->kubernetes === null) {
            $this->kubernetes = new KubernetesService($this);
        }
        return $this->kubernetes;
    }

    public function ddos(): DDoSService
    {
        if ($this->ddos === null) {
            $this->ddos = new DDoSService($this);
        }
        return $this->ddos;
    }

    public function aiGateway(): AIGatewayService
    {
        if ($this->aiGateway === null) {
            $this->aiGateway = new AIGatewayService($this);
        }
        return $this->aiGateway;
    }

    public function natGateway(): NatGatewayService
    {
        if ($this->natGateway === null) {
            $this->natGateway = new NatGatewayService($this);
        }
        return $this->natGateway;
    }

    public function objectStorage(): ObjectStorageService
    {
        if ($this->objectStorage === null) {
            $this->objectStorage = new ObjectStorageService($this);
        }
        return $this->objectStorage;
    }

    public function managedDatabases(): ManagedDatabaseService
    {
        if ($this->managedDatabases === null) {
            $this->managedDatabases = new ManagedDatabaseService($this);
        }
        return $this->managedDatabases;
    }

    public function ddosMitigation(): DDoSMitigationService
    {
        if ($this->ddosMitigation === null) {
            $this->ddosMitigation = new DDoSMitigationService($this);
        }
        return $this->ddosMitigation;
    }

    public function cloudAlerts(): CloudAlertService
    {
        if ($this->cloudAlerts === null) {
            $this->cloudAlerts = new CloudAlertService($this);
        }
        return $this->cloudAlerts;
    }

    public function transcoder(): TranscoderService
    {
        if ($this->transcoder === null) {
            $this->transcoder = new TranscoderService($this);
        }
        return $this->transcoder;
    }

    public function spot(): SpotService
    {
        if ($this->spot === null) {
            $this->spot = new SpotService($this);
        }
        return $this->spot;
    }
}
