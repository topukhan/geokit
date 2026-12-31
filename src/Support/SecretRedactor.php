<?php

declare(strict_types=1);

namespace Topukhan\Geokit\Support;

final class SecretRedactor
{
    private const MAX_LENGTH = 255;

    /**
     * Redact API keys, tokens, and authorization headers from arbitrary error strings.
     */
    public static function redact(string $message, int $maxLength = self::MAX_LENGTH): string
    {
        $patterns = [
            // Raw query parameters: ?apiKey=..., &key=..., &token=..., etc.
            '/([?&](?:apiKey|api_key|key|token|access_token|secret|password|client_secret)=)[^&\s"\']+/i' => '$1[REDACTED]',
            // Percent-encoded query parameters: %3FapiKey%3D..., %26key%3D...
            '/((?:%3f|%26)(?:apiKey|api_key|key|token|access_token|secret|password|client_secret)%3d)[^%&\s"\']+/i' => '$1[REDACTED]',
            // Authorization / API key headers
            '/(Authorization\s*:\s*(?:Bearer|Basic|Token)\s+)[^\s,"\']+/i' => '$1[REDACTED]',
            '/(X-Api-Key\s*:\s*)[^\s,"\']+/i' => '$1[REDACTED]',
            // JSON / structured key-value pairs
            '/("(?:apiKey|api_key|key|token|access_token|secret|password|client_secret)"\s*:\s*")[^"]+"/i' => '$1[REDACTED]"',
        ];

        $sanitized = $message;

        foreach ($patterns as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $sanitized);
            if (is_string($result)) {
                $sanitized = $result;
            }
        }

        $trimmed = trim($sanitized);

        return $maxLength > 0 ? mb_substr($trimmed, 0, $maxLength) : $trimmed;
    }
}
