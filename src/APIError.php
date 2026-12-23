<?php

namespace Cubepath;

use RuntimeException;

/**
 * Extends RuntimeException (not Exception directly) because VPSService::get() and BaremetalService::get() used to
 * throw a RuntimeException for a missing server: code that catches that keeps working.
 */
class APIError extends RuntimeException
{
    private int $statusCode;
    private string $detail;
    private ?int $retryAfter;

    /**
     * @param int|null $retryAfter Seconds to wait before trying again, when the server said so
     */
    public function __construct(int $statusCode, string $detail, string $message = '', ?int $retryAfter = null)
    {
        $this->statusCode = $statusCode;
        $this->detail = $detail;
        $this->retryAfter = $retryAfter;

        $msg = $message ?: "API Error {$statusCode}: {$detail}";
        parent::__construct($msg, $statusCode);
    }

    public static function fromResponse(int $statusCode, string $body): self
    {
        $detail = '';

        $data = json_decode($body, true);
        if (json_last_error() === JSON_ERROR_NONE && isset($data['detail'])) {
            $detail = is_string($data['detail']) ? $data['detail'] : json_encode($data['detail']);
        } elseif (json_last_error() === JSON_ERROR_NONE && isset($data['errors'][0]['message'])) {
            // A GraphQL error answered with an HTTP error status (for example a rejected token).
            $detail = (string) $data['errors'][0]['message'];
        } else {
            $detail = $body ?: "HTTP {$statusCode}";
        }

        return new self($statusCode, $detail);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** Seconds the server asked to wait, null when it did not say (a rate limited GraphQL answer carries it). */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function getDetail(): string
    {
        return $this->detail;
    }

    public function isNotFound(): bool
    {
        return $this->statusCode === 404;
    }

    public function isConflict(): bool
    {
        return $this->statusCode === 409;
    }

    public function isRateLimited(): bool
    {
        return $this->statusCode === 429;
    }

    public function isBadRequest(): bool
    {
        return $this->statusCode === 400;
    }

    public function isServerError(): bool
    {
        return $this->statusCode >= 500 && $this->statusCode < 600;
    }

    public function isForbidden(): bool
    {
        return $this->statusCode === 403;
    }

    public function isUnauthorized(): bool
    {
        return $this->statusCode === 401;
    }
}
