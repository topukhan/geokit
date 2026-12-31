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
    protected function send(ProviderRequest $request): Response
    {
        try {
            return Http::timeout($request->timeout)
                ->withHeaders($request->headers)
                ->get($request->url, $request->query);
        } catch (ConnectionException $exception) {
            throw new ProviderTimeoutException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] request timed out or failed to connect.', $this->getName()),
                previous: $exception,
            );
        } catch (Throwable $exception) {
            throw new ProviderException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] HTTP transport failure.', $this->getName()),
                previous: $exception,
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
        $retryAfterHeader = $response->header('Retry-After');
        $retryAfter = is_numeric($retryAfterHeader) ? max(1, (int) $retryAfterHeader) : null;

        if ($status === 429 || $status === 508 || str_contains($bodyLower, 'rate limit') || str_contains($bodyLower, 'quota')) {
            throw new RateLimitExceededException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] rate limit or quota exceeded (HTTP %d).', $this->getName(), $status),
                statusCode: $status,
                retryAfterSeconds: $retryAfter,
            );
        }

        if ($status === 401 || $status === 403 || (str_contains($bodyLower, 'invalid') && str_contains($bodyLower, 'key'))) {
            throw new InvalidCredentialsException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] authentication failed (HTTP %d).', $this->getName(), $status),
                statusCode: $status,
            );
        }

        if ($status === 400 || $status === 422) {
            throw new ProviderException(
                providerName: $this->getName(),
                message: sprintf('Provider [%s] rejected the request parameters (HTTP %d).', $this->getName(), $status),
                statusCode: $status,
                shouldTripCircuit: false,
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
