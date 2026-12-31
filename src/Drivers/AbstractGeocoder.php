<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Drivers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;
use Topukhan\Geokit\Contracts\GeocodingDriverInterface;
use Topukhan\Geokit\Data\ProviderRequest;
use Topukhan\Geokit\Exceptions\InvalidCredentialsException;
use Topukhan\Geokit\Exceptions\InvalidResponseException;
use Topukhan\Geokit\Exceptions\ProviderException;
use Topukhan\Geokit\Exceptions\ProviderTimeoutException;
use Topukhan\Geokit\Exceptions\RateLimitExceededException;

abstract class AbstractGeocoder implements GeocodingDriverInterface
{
    private const MAX_RETRY_AFTER_SECONDS = 3600;

    protected function send(ProviderRequest $request): Response
    {
        try {
            $method = strtoupper(trim($request->method));
            $pending = Http::timeout($request->timeout)
                ->withoutRedirecting()
                ->withHeaders($request->headers);

            return $method === 'GET'
                ? $pending->get($request->url, $request->query)
                : $pending->send($method, $request->url, ['query' => $request->query]);
        } catch (ConnectionException) {
            // Do not attach raw transport exception as $previous to avoid leaking URL API keys in logs/traces.
            throw new ProviderTimeoutException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] request timed out or failed to connect.', $this->getName()),
            );
        } catch (Throwable) {
            throw new ProviderException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] HTTP transport failure.', $this->getName()),
            );
        }
    }

    /**
     * Classify HTTP error responses into typed Geokit exceptions without leaking secrets.
     *
     * @throws ProviderException
     */
    protected function assertSuccessfulResponse(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        $status = $response->status();
        $bodyLower = strtolower($response->body());

        // Client parameter validation errors should not be misclassified as auth/quota or trip the circuit.
        if ($status === 400 || $status === 422) {
            throw new ProviderException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] rejected the request parameters (HTTP %d).', $this->getName(), $status),
                statusCode: $status,
                shouldTripCircuit: false,
            );
        }

        $retryAfter = $this->parseRetryAfterSeconds($response->header('Retry-After'));

        if (
            $status === 429
            || $status === 508
            || ($status === 403 && (str_contains($bodyLower, 'rate limit') || str_contains($bodyLower, 'quota')))
        ) {
            throw new RateLimitExceededException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] rate limit or quota exceeded (HTTP %d).', $this->getName(), $status),
                statusCode: $status,
                retryAfterSeconds: $retryAfter,
            );
        }

        if ($status === 401 || $status === 403) {
            throw new InvalidCredentialsException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] authentication failed (HTTP %d).', $this->getName(), $status),
                statusCode: $status,
            );
        }

        throw new ProviderException(
            providerName: $this->getName(),
            message: sprintf('Provider [%s] returned unexpected HTTP %d.', $this->getName(), $status),
            statusCode: $status,
            shouldTripCircuit: $status >= 500 || $status === 404,
        );
    }

    /**
     * Parse RFC 9110 Retry-After (seconds or HTTP-date) with a safe upper bound.
     */
    protected function parseRetryAfterSeconds(string $header): ?int
    {
        $trimmed = trim($header);

        if ($trimmed === '') {
            return null;
        }

        if (is_numeric($trimmed)) {
            return max(1, min((int) $trimmed, self::MAX_RETRY_AFTER_SECONDS));
        }

        $timestamp = strtotime($trimmed);
        if ($timestamp === false) {
            return null;
        }

        $delta = $timestamp - time();

        return $delta > 0 ? min($delta, self::MAX_RETRY_AFTER_SECONDS) : 1;
    }

    /**
     * Safely decode a JSON array payload.
     *
     * @return array<mixed>
     *
     * @throws InvalidResponseException
     */
    protected function decodeJsonArray(Response $response): array
    {
        $decoded = $response->json();

        if (! is_array($decoded)) {
            throw new InvalidResponseException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] returned non-JSON or malformed response payload.', $this->getName()),
                statusCode: $response->status(),
            );
        }

        return $decoded;
    }

    /**
     * Handle JSON {"error": "..."} payloads returned on HTTP 200/404 responses.
     * Returns true when the error simply means "no match found" (e.g., "Unable to geocode"),
     * throws a typed ProviderException for real errors, and returns false when no error key exists.
     *
     * @param  array<mixed>  $data
     *
     * @throws ProviderException
     */
    protected function handleJsonErrorPayload(array $data, int $statusCode = 200): bool
    {
        if (! isset($data['error']) || ! is_string($data['error'])) {
            return false;
        }

        $lower = strtolower(trim($data['error']));

        if (str_contains($lower, 'unable to geocode')) {
            return true;
        }

        if (str_contains($lower, 'rate limit') || str_contains($lower, 'quota') || str_contains($lower, 'too many')) {
            throw new RateLimitExceededException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] reported rate limit or quota error.', $this->getName()),
                statusCode: $statusCode,
            );
        }

        if (str_contains($lower, 'invalid key') || str_contains($lower, 'unauthorized') || str_contains($lower, 'access denied')) {
            throw new InvalidCredentialsException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] reported authentication error.', $this->getName()),
                statusCode: $statusCode,
            );
        }

        throw new ProviderException(
            providerName: $this->getName(),
            message: sprintf('Provider [%s] returned an error payload.', $this->getName()),
            statusCode: $statusCode,
        );
    }

    protected function nowIsoUtc(): string
    {
        return gmdate(DATE_ATOM);
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, string>  $fieldMap
     * @return array<string, string>
     */
    protected function mapComponents(array $source, array $fieldMap): array
    {
        $components = [];

        foreach ($fieldMap as $sourceKey => $targetKey) {
            if (isset($components[$targetKey])) {
                continue;
            }

            $value = $source[$sourceKey] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $components[$targetKey] = trim($value);
            } elseif (is_int($value) || is_float($value)) {
                $components[$targetKey] = (string) $value;
            }
        }

        if (isset($components['country_code'])) {
            $components['country_code'] = strtoupper($components['country_code']);
        }

        return $components;
    }
}
